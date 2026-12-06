package proxy

import (
	"bufio"
	"crypto/tls"
	"encoding/base64"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/netpolicy"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
	"github.com/ashlabtech/ashlab-vpn/node/internal/token"
)

type fixture struct {
	srv      *Server
	proxyURL *url.URL
	sk, pk   string
	upstream *httptest.Server
}

func setup(t *testing.T) *fixture {
	t.Helper()
	sk, pk := token.NewKeyPair()
	pol := netpolicy.Default()
	if err := pol.AllowException("127.0.0.1/32"); err != nil {
		t.Fatal(err)
	}
	s := New("gb-lon-01", pol, slog.New(slog.NewTextHandler(io.Discard, nil)))
	if err := s.UpdateState(protocol.ProxyState{Enabled: true, VerifyKeys: []string{pk}, MaxConnsPerToken: 4}); err != nil {
		t.Fatal(err)
	}
	ps := httptest.NewUnstartedServer(s)
	ps.EnableHTTP2 = false
	ps.StartTLS()
	t.Cleanup(ps.Close)

	up := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Proxy-Authorization") != "" || r.Header.Get("X-Forwarded-For") != "" {
			http.Error(w, "leaked proxy headers", 500)
			return
		}
		fmt.Fprint(w, "hello from upstream")
	}))
	t.Cleanup(up.Close)
	u, _ := url.Parse(ps.URL)
	return &fixture{srv: s, proxyURL: u, sk: sk, pk: pk, upstream: up}
}

func (f *fixture) tok(t *testing.T, jti, sub, aud string) string {
	t.Helper()
	tk, err := token.Issue(f.sk, jti, sub, aud, time.Now(), time.Hour)
	if err != nil {
		t.Fatal(err)
	}
	return tk
}

func (f *fixture) client(tok string) *http.Client {
	pu := *f.proxyURL
	if tok != "" {
		pu.User = url.UserPassword("token", tok)
	}
	return &http.Client{
		Timeout: 5 * time.Second,
		Transport: &http.Transport{
			Proxy:           http.ProxyURL(&pu),
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true}, // test-only self-signed proxy cert
		},
	}
}

func TestHTTPForwardRequiresValidToken(t *testing.T) {
	f := setup(t)
	resp, err := f.client("").Get(f.upstream.URL)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusProxyAuthRequired || resp.Header.Get("Proxy-Authenticate") == "" {
		t.Fatalf("no token: status %d", resp.StatusCode)
	}

	resp, err = f.client(f.tok(t, "j-wrong", "dev-1", "de-fra-01")).Get(f.upstream.URL)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusProxyAuthRequired {
		t.Fatalf("wrong audience: status %d", resp.StatusCode)
	}

	resp, err = f.client(f.tok(t, "j1", "dev-1", "gb-lon-01")).Get(f.upstream.URL)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || string(body) != "hello from upstream" {
		t.Fatalf("valid token: %d %q", resp.StatusCode, body)
	}
	u := f.srv.Usage()
	if len(u.Counters) != 1 || u.Counters[0].Subject != "dev-1" || u.Counters[0].RxBytes == 0 {
		t.Fatalf("usage not counted: %+v", u)
	}
}

// rawConnect performs a CONNECT over TLS and returns the status code and the conn.
func (f *fixture) rawConnect(t *testing.T, target, tok string) (int, net.Conn) {
	t.Helper()
	c, err := tls.Dial("tcp", f.proxyURL.Host, &tls.Config{InsecureSkipVerify: true})
	if err != nil {
		t.Fatal(err)
	}
	auth := ""
	if tok != "" {
		auth = "Proxy-Authorization: Basic " + base64.StdEncoding.EncodeToString([]byte("token:"+tok)) + "\r\n"
	}
	fmt.Fprintf(c, "CONNECT %s HTTP/1.1\r\nHost: %s\r\n%s\r\n", target, target, auth)
	br := bufio.NewReader(c)
	resp, err := http.ReadResponse(br, &http.Request{Method: http.MethodConnect})
	if err != nil {
		t.Fatal(err)
	}
	return resp.StatusCode, &bufConn{Conn: c, r: br}
}

type bufConn struct {
	net.Conn
	r *bufio.Reader
}

func (b *bufConn) Read(p []byte) (int, error) { return b.r.Read(p) }

func TestConnectTunnel(t *testing.T) {
	f := setup(t)
	target := strings.TrimPrefix(f.upstream.URL, "http://")
	code, c := f.rawConnect(t, target, f.tok(t, "j2", "dev-2", "gb-lon-01"))
	defer c.Close()
	if code != 200 {
		t.Fatalf("CONNECT status %d", code)
	}
	fmt.Fprintf(c, "GET / HTTP/1.1\r\nHost: %s\r\nConnection: close\r\n\r\n", target)
	b, _ := io.ReadAll(c)
	if !strings.Contains(string(b), "hello from upstream") {
		t.Fatalf("tunnel response: %q", b)
	}
}

func TestConnectPolicy(t *testing.T) {
	f := setup(t)
	tok := f.tok(t, "j3", "dev-3", "gb-lon-01")
	for _, target := range []string{"169.254.169.254:80", "10.0.0.1:22", "127.0.0.2:80", "1.2.3.4:25"} {
		code, c := f.rawConnect(t, target, tok)
		c.Close()
		if code != http.StatusForbidden {
			t.Errorf("%s: status %d, want 403", target, code)
		}
	}
}

func TestRevocation(t *testing.T) {
	f := setup(t)
	tokA := f.tok(t, "jA", "dev-A", "gb-lon-01")
	tokB := f.tok(t, "jB", "dev-B", "gb-lon-01")
	st := protocol.ProxyState{Enabled: true, VerifyKeys: []string{f.pk}, RevokedJTIs: []string{"jA"},
		RevokedSubjects: []protocol.RevokedSubject{{Subject: "dev-B", Before: time.Now().Add(time.Minute).Unix()}}}
	if err := f.srv.UpdateState(st); err != nil {
		t.Fatal(err)
	}
	for name, tok := range map[string]string{"revoked jti": tokA, "revoked subject": tokB} {
		resp, err := f.client(tok).Get(f.upstream.URL)
		if err != nil {
			t.Fatal(err)
		}
		resp.Body.Close()
		if resp.StatusCode != http.StatusProxyAuthRequired {
			t.Errorf("%s: status %d", name, resp.StatusCode)
		}
	}
}

func TestDisabledProxyRejectsEverything(t *testing.T) {
	f := setup(t)
	tok := f.tok(t, "j5", "dev-5", "gb-lon-01")
	if err := f.srv.UpdateState(protocol.ProxyState{Enabled: false}); err != nil {
		t.Fatal(err)
	}
	resp, err := f.client(tok).Get(f.upstream.URL)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusProxyAuthRequired {
		t.Fatalf("status %d", resp.StatusCode)
	}
}

func TestConnectionLimit(t *testing.T) {
	f := setup(t)
	tok := f.tok(t, "j6", "dev-6", "gb-lon-01")
	target := strings.TrimPrefix(f.upstream.URL, "http://")
	var open []net.Conn
	for i := 0; i < 4; i++ {
		code, c := f.rawConnect(t, target, tok)
		if code != 200 {
			t.Fatalf("conn %d: %d", i, code)
		}
		open = append(open, c)
	}
	code, c := f.rawConnect(t, target, tok)
	c.Close()
	if code != http.StatusTooManyRequests {
		t.Fatalf("5th conn status %d, want 429", code)
	}
	for _, c := range open {
		c.Close()
	}
}

func TestOriginFormRequestIsNotProxied(t *testing.T) {
	f := setup(t)
	c := &http.Client{Transport: &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}}}
	resp, err := c.Get("https://" + f.proxyURL.Host + "/")
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusNotFound {
		t.Fatalf("status %d", resp.StatusCode)
	}
}
