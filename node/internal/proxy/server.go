// Package proxy implements the authenticated HTTPS forward proxy used by the
// Ashlab Chrome extension. Browsers connect over TLS, authenticate with a
// short-lived PASETO token in Proxy-Authorization (Basic, password = token),
// and the gateway resolves and dials destinations on the node, so DNS for
// proxied requests never leaves the node.
//
// Phase 7: tokens may carry Threat Protection categories (blocked hostnames
// get 403), and Double VPN entry tokens name a next hop: the gateway then
// relays the request through that node's proxy instead of dialling the
// destination, so the destination sees the exit node's address.
//
// Privacy: the gateway never logs destinations, hostnames or client IPs.
package proxy

import (
	"bufio"
	"context"
	"crypto/rand"
	"crypto/tls"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httputil"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/blocklist"
	"github.com/ashlabtech/ashlab-vpn/node/internal/netpolicy"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
	"github.com/ashlabtech/ashlab-vpn/node/internal/token"
)

const defaultMaxConns = 256

// Server is the proxy handler. It is safe for concurrent use.
type Server struct {
	ServerID    string
	Policy      *netpolicy.Policy
	DialTimeout time.Duration
	IdleTimeout time.Duration
	Logger      *slog.Logger
	// NextHopTLS is the client TLS config for Double VPN hops (nil = system roots).
	NextHopTLS *tls.Config

	auth       atomic.Pointer[authState]
	blocklists atomic.Pointer[blocklist.Set]
	blocked    atomic.Int64

	mu    sync.Mutex
	conns map[string]int
	usage map[string]*counter

	bootID    string
	dialer    *net.Dialer
	transport *http.Transport
	rp        *httputil.ReverseProxy
	hopRP     *httputil.ReverseProxy
}

type hopKey struct{}

type authState struct {
	enabled     bool
	verifier    *token.Verifier
	revokedJTI  map[string]bool
	revokedSubj map[string]int64
	relaySrc    map[string]bool
	maxConns    int
}

// BlockedHeader marks responses refused by Threat Protection so clients can explain them.
const BlockedHeader = "X-Ashlab-Blocked"

type counter struct{ rx, tx atomic.Int64 }

// New returns a Server with production defaults.
func New(serverID string, policy *netpolicy.Policy, logger *slog.Logger) *Server {
	s := &Server{
		ServerID:    serverID,
		Policy:      policy,
		DialTimeout: 10 * time.Second,
		IdleTimeout: 5 * time.Minute,
		Logger:      logger,
		conns:       map[string]int{},
		usage:       map[string]*counter{},
	}
	b := make([]byte, 8)
	_, _ = rand.Read(b)
	s.bootID = hex.EncodeToString(b)
	s.dialer = &net.Dialer{Timeout: s.DialTimeout, Control: policy.Control, KeepAlive: 30 * time.Second}
	s.transport = &http.Transport{
		Proxy:                 nil,
		DialContext:           s.dialer.DialContext,
		ForceAttemptHTTP2:     false,
		MaxIdleConns:          512,
		IdleConnTimeout:       90 * time.Second,
		ResponseHeaderTimeout: 60 * time.Second,
	}
	s.rp = &httputil.ReverseProxy{
		Rewrite: func(r *httputil.ProxyRequest) {
			r.Out.Host = r.In.URL.Host
			// No X-Forwarded-* headers: the client IP must not reach the destination.
		},
		Transport: s.transport,
		ErrorHandler: func(w http.ResponseWriter, _ *http.Request, err error) {
			if errors.Is(err, errHopBlocked) {
				w.Header().Set(BlockedHeader, "threat-protection")
				http.Error(w, "blocked by Ashlab Threat Protection", http.StatusForbidden)
				return
			}
			if errors.Is(err, netpolicy.ErrForbidden) {
				http.Error(w, "destination not allowed", http.StatusForbidden)
				return
			}
			http.Error(w, "bad gateway", http.StatusBadGateway)
		},
	}
	// Plain-HTTP requests of Double VPN tokens are tunnelled through the next hop.
	// Keep-alives are off so a connection is never reused across hops or users.
	hopTransport := &http.Transport{
		Proxy: nil,
		DialContext: func(ctx context.Context, _, addr string) (net.Conn, error) {
			hop, _ := ctx.Value(hopKey{}).(*token.Hop)
			if hop == nil {
				return nil, errors.New("no hop")
			}
			return s.dialHop(ctx, hop, addr)
		},
		DisableKeepAlives:     true,
		ResponseHeaderTimeout: 60 * time.Second,
	}
	s.hopRP = &httputil.ReverseProxy{Rewrite: s.rp.Rewrite, Transport: hopTransport, ErrorHandler: s.rp.ErrorHandler}
	s.auth.Store(&authState{})
	s.blocklists.Store(blocklist.Empty())
	return s
}

// SetBlocklists replaces the Threat Protection lists.
func (s *Server) SetBlocklists(b *blocklist.Set) {
	if b == nil {
		b = blocklist.Empty()
	}
	s.blocklists.Store(b)
}

// BlockedTotal is the number of requests refused by Threat Protection since start
// (an aggregate only: no hostnames or subjects are kept).
func (s *Server) BlockedTotal() int64 { return s.blocked.Load() }

// UpdateState applies proxy settings received from the control plane.
func (s *Server) UpdateState(st protocol.ProxyState) error {
	a := &authState{enabled: st.Enabled, revokedJTI: map[string]bool{}, revokedSubj: map[string]int64{}, relaySrc: map[string]bool{},
		maxConns: st.MaxConnsPerToken}
	for _, ip := range st.RelaySources {
		if p := net.ParseIP(strings.TrimSpace(ip)); p != nil {
			a.relaySrc[p.String()] = true
		}
	}
	if a.maxConns <= 0 {
		a.maxConns = defaultMaxConns
	}
	if st.Enabled {
		v, err := token.NewVerifier(s.ServerID, st.VerifyKeys)
		if err != nil {
			return err
		}
		a.verifier = v
	}
	for _, j := range st.RevokedJTIs {
		a.revokedJTI[j] = true
	}
	for _, r := range st.RevokedSubjects {
		a.revokedSubj[r.Subject] = r.Before
	}
	s.auth.Store(a)
	return nil
}

// Usage returns cumulative per-subject counters since process start.
func (s *Server) Usage() protocol.ProxyUsage {
	s.mu.Lock()
	defer s.mu.Unlock()
	u := protocol.ProxyUsage{BootID: s.bootID, Counters: []protocol.ProxySubjectUsage{}, Blocked: s.blocked.Load()}
	for sub, c := range s.usage {
		u.Counters = append(u.Counters, protocol.ProxySubjectUsage{Subject: sub, RxBytes: c.rx.Load(), TxBytes: c.tx.Load()})
	}
	return u
}

func (s *Server) authenticate(r *http.Request) (token.Claims, bool) {
	a := s.auth.Load()
	if !a.enabled || a.verifier == nil {
		return token.Claims{}, false
	}
	h := r.Header.Get("Proxy-Authorization")
	const prefix = "Basic "
	if len(h) < len(prefix) || !strings.EqualFold(h[:len(prefix)], prefix) {
		return token.Claims{}, false
	}
	dec, err := base64.StdEncoding.DecodeString(strings.TrimSpace(h[len(prefix):]))
	if err != nil {
		return token.Claims{}, false
	}
	_, pass, ok := strings.Cut(string(dec), ":")
	if !ok {
		return token.Claims{}, false
	}
	c, err := a.verifier.Verify(pass)
	if err != nil || a.revokedJTI[c.JTI] {
		return token.Claims{}, false
	}
	if before, ok := a.revokedSubj[c.Subject]; ok && c.IssuedAt.Unix() < before {
		return token.Claims{}, false
	}
	// Relay tokens are only honoured from Double VPN entry nodes.
	if c.Relay {
		host, _, err := net.SplitHostPort(r.RemoteAddr)
		ip := net.ParseIP(host)
		if err != nil || ip == nil || !a.relaySrc[ip.String()] {
			return token.Claims{}, false
		}
	}
	return c, true
}

// acquire reserves a connection slot. Relay traffic is not added to usage:
// the entry node already counted it for the same subject.
func (s *Server) acquire(sub string, relay bool) (*counter, bool) {
	max := s.auth.Load().maxConns
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.conns[sub] >= max {
		return nil, false
	}
	s.conns[sub]++
	if relay {
		return &counter{}, true
	}
	c := s.usage[sub]
	if c == nil {
		c = &counter{}
		s.usage[sub] = c
	}
	return c, true
}

func (s *Server) release(sub string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.conns[sub]--; s.conns[sub] <= 0 {
		delete(s.conns, sub)
	}
}

// ServeHTTP handles CONNECT tunnels and absolute-form HTTP proxy requests.
func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	isProxyReq := r.Method == http.MethodConnect || r.URL.IsAbs()
	if !isProxyReq {
		http.NotFound(w, r)
		return
	}
	claims, ok := s.authenticate(r)
	if !ok {
		w.Header().Set("Proxy-Authenticate", `Basic realm="Ashlab VPN"`)
		http.Error(w, "proxy authentication required", http.StatusProxyAuthRequired)
		return
	}
	connKey := claims.Subject
	if claims.Relay {
		connKey = "relay:" + claims.Subject
	}
	ctr, ok := s.acquire(connKey, claims.Relay)
	if !ok {
		http.Error(w, "too many connections", http.StatusTooManyRequests)
		return
	}
	defer s.release(connKey)

	target := r.URL.Hostname()
	if r.Method == http.MethodConnect {
		target, _, _ = net.SplitHostPort(r.Host)
	}
	if len(claims.ThreatProtection) > 0 {
		bl := s.blocklists.Load()
		if bl.Blocked(target, bl.Mask(claims.ThreatProtection)) {
			s.blocked.Add(1)
			w.Header().Set(BlockedHeader, "threat-protection")
			http.Error(w, "blocked by Ashlab Threat Protection", http.StatusForbidden)
			return
		}
	}

	if r.Method == http.MethodConnect {
		s.handleConnect(w, r, ctr, claims.Next)
		return
	}
	if r.URL.Scheme != "http" {
		http.Error(w, "unsupported scheme", http.StatusBadRequest)
		return
	}
	r.Header.Del("Proxy-Authorization")
	r.Body = &countingReader{r: r.Body, n: &ctr.tx}
	if claims.Next != nil {
		r = r.WithContext(context.WithValue(r.Context(), hopKey{}, claims.Next))
		s.hopRP.ServeHTTP(&countingWriter{ResponseWriter: w, n: &ctr.rx}, r)
		return
	}
	s.rp.ServeHTTP(&countingWriter{ResponseWriter: w, n: &ctr.rx}, r)
}

// errHopRefused is returned when the next hop answered CONNECT with a non-200 status.
type errHopRefused struct{ status int }

func (e errHopRefused) Error() string { return "next hop refused: " + strconv.Itoa(e.status) }

// dialHop opens a TLS connection to the next proxy and asks it to CONNECT to addr.
func (s *Server) dialHop(ctx context.Context, hop *token.Hop, addr string) (net.Conn, error) {
	raw, err := s.dialer.DialContext(ctx, "tcp", net.JoinHostPort(hop.Host, strconv.Itoa(hop.Port)))
	if err != nil {
		return nil, err
	}
	cfg := &tls.Config{MinVersion: tls.VersionTLS12}
	if s.NextHopTLS != nil {
		cfg = s.NextHopTLS.Clone()
	}
	cfg.ServerName = hop.Host
	cfg.NextProtos = []string{"http/1.1"}
	tc := tls.Client(raw, cfg)
	if dl, ok := ctx.Deadline(); ok {
		_ = tc.SetDeadline(dl)
	}
	fail := func(err error) (net.Conn, error) { _ = tc.Close(); return nil, err }
	if err := tc.HandshakeContext(ctx); err != nil {
		return fail(err)
	}
	auth := base64.StdEncoding.EncodeToString([]byte("relay:" + hop.Token))
	if _, err := io.WriteString(tc, "CONNECT "+addr+" HTTP/1.1\r\nHost: "+addr+"\r\nProxy-Authorization: Basic "+auth+"\r\n\r\n"); err != nil {
		return fail(err)
	}
	br := bufio.NewReader(tc)
	resp, err := http.ReadResponse(br, &http.Request{Method: http.MethodConnect})
	if err != nil {
		return fail(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		if resp.StatusCode == http.StatusForbidden {
			if resp.Header.Get(BlockedHeader) != "" {
				return fail(errHopBlocked)
			}
			return fail(netpolicy.ErrForbidden)
		}
		return fail(errHopRefused{resp.StatusCode})
	}
	_ = tc.SetDeadline(time.Time{})
	return &bufferedConn{Conn: tc, r: br}, nil
}

var errHopBlocked = errors.New("blocked by threat protection at next hop")

type bufferedConn struct {
	net.Conn
	r *bufio.Reader
}

func (b *bufferedConn) Read(p []byte) (int, error) { return b.r.Read(p) }

// CloseWrite half-closes the TLS stream so the far side sees EOF.
func (b *bufferedConn) CloseWrite() error {
	if tc, ok := b.Conn.(*tls.Conn); ok {
		return tc.CloseWrite()
	}
	return b.Conn.Close()
}

func (s *Server) handleConnect(w http.ResponseWriter, r *http.Request, ctr *counter, hop *token.Hop) {
	host, port, err := net.SplitHostPort(r.Host)
	if err != nil || host == "" {
		http.Error(w, "bad CONNECT target", http.StatusBadRequest)
		return
	}
	if p, err := strconv.Atoi(port); err != nil || s.Policy.BlockedPorts[p] {
		http.Error(w, "destination not allowed", http.StatusForbidden)
		return
	}
	ctx, cancel := context.WithTimeout(r.Context(), s.DialTimeout)
	defer cancel()
	var upstream net.Conn
	if hop != nil {
		upstream, err = s.dialHop(ctx, hop, net.JoinHostPort(host, port))
	} else {
		upstream, err = s.dialer.DialContext(ctx, "tcp", net.JoinHostPort(host, port))
	}
	if err != nil {
		if errors.Is(err, errHopBlocked) {
			s.blocked.Add(1)
			w.Header().Set(BlockedHeader, "threat-protection")
			http.Error(w, "blocked by Ashlab Threat Protection", http.StatusForbidden)
		} else if errors.Is(err, netpolicy.ErrForbidden) {
			http.Error(w, "destination not allowed", http.StatusForbidden)
		} else {
			http.Error(w, "bad gateway", http.StatusBadGateway)
		}
		return
	}
	defer upstream.Close()

	hj, ok := w.(http.Hijacker)
	if !ok {
		http.Error(w, "hijacking unsupported", http.StatusInternalServerError)
		return
	}
	client, buf, err := hj.Hijack()
	if err != nil {
		return
	}
	defer client.Close()
	if _, err := client.Write([]byte("HTTP/1.1 200 Connection Established\r\n\r\n")); err != nil {
		return
	}
	// Forward any bytes the client already sent after the CONNECT header.
	if n := buf.Reader.Buffered(); n > 0 {
		pending, _ := buf.Reader.Peek(n)
		if _, err := upstream.Write(pending); err != nil {
			return
		}
		ctr.tx.Add(int64(n))
	}
	s.pipe(client, upstream, ctr)
}

func (s *Server) pipe(client, upstream net.Conn, ctr *counter) {
	done := make(chan struct{}, 2)
	cp := func(dst, src net.Conn, n *atomic.Int64) {
		_, _ = io.Copy(&countingWriterConn{Conn: dst, n: n}, &idleReader{Conn: src, idle: s.IdleTimeout})
		if tc, ok := dst.(interface{ CloseWrite() error }); ok {
			_ = tc.CloseWrite()
		} else {
			_ = dst.Close()
		}
		done <- struct{}{}
	}
	go cp(upstream, client, &ctr.tx)
	go cp(client, upstream, &ctr.rx)
	<-done
	// Give the other direction a moment to drain, then tear down.
	t := time.NewTimer(s.IdleTimeout)
	select {
	case <-done:
	case <-t.C:
	}
	t.Stop()
}

type idleReader struct {
	net.Conn
	idle time.Duration
}

func (r *idleReader) Read(p []byte) (int, error) {
	_ = r.Conn.SetReadDeadline(time.Now().Add(r.idle))
	return r.Conn.Read(p)
}

type countingWriterConn struct {
	net.Conn
	n *atomic.Int64
}

func (c *countingWriterConn) Write(p []byte) (int, error) {
	n, err := c.Conn.Write(p)
	c.n.Add(int64(n))
	return n, err
}

type countingReader struct {
	r io.ReadCloser
	n *atomic.Int64
}

func (c *countingReader) Read(p []byte) (int, error) {
	n, err := c.r.Read(p)
	c.n.Add(int64(n))
	return n, err
}

func (c *countingReader) Close() error { return c.r.Close() }

type countingWriter struct {
	http.ResponseWriter
	n *atomic.Int64
}

func (c *countingWriter) Write(p []byte) (int, error) {
	n, err := c.ResponseWriter.Write(p)
	c.n.Add(int64(n))
	return n, err
}

func (c *countingWriter) Flush() {
	if f, ok := c.ResponseWriter.(http.Flusher); ok {
		f.Flush()
	}
}
