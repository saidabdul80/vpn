// Command ashlab-labcp is a minimal, file-backed implementation of the agent
// API plus lab helpers. It exists to test the agent and proxy end-to-end (see
// tests/e2e/netns-lab.sh) and as an executable reference for the Laravel
// control plane. It is NOT a production control plane.
//
//	ashlab-labcp serve      --dir D --listen 127.0.0.1:9443 --enroll-token-file F
//	ashlab-labcp issue-cert --dir D --ip 192.0.2.1 --cert out.pem --key out.key
//	ashlab-labcp mint       --dir D --sub dev-1 --aud lab-node-01 [--jti j] [--ttl 1h]
//	ashlab-labcp genkey                         (prints "private public")
//	ashlab-labcp client-up  --iface wgc --private K --address 10.8.0.2/32 --peer PUB --endpoint 192.0.2.1:51820 --route 198.51.100.0/24
//	ashlab-labcp echo       --listen 198.51.100.2:8080   (replies with the caller's IP)
//	ashlab-labcp verify     --pub HEX --aud gb-lon-01 TOKEN  (prints claims as JSON; exit 1 if invalid)
package main

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/subtle"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"errors"
	"flag"
	"fmt"
	"log"
	"math/big"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/vishvananda/netlink"
	"golang.zx2c4.com/wireguard/wgctrl"
	"golang.zx2c4.com/wireguard/wgctrl/wgtypes"

	"github.com/ashlabtech/ashlab-vpn/node/internal/fsutil"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
	"github.com/ashlabtech/ashlab-vpn/node/internal/token"
)

const labServerID = "lab-node-01"

func main() {
	if len(os.Args) < 2 {
		log.Fatal("usage: ashlab-labcp serve|issue-cert|mint|genkey|client-up|echo ...")
	}
	var err error
	args := os.Args[2:]
	switch os.Args[1] {
	case "serve":
		err = serve(args)
	case "issue-cert":
		err = issueCertCmd(args)
	case "mint":
		err = mint(args)
	case "genkey":
		k, e := wgtypes.GeneratePrivateKey()
		if e == nil {
			fmt.Println(k.String(), k.PublicKey().String())
		}
		err = e
	case "client-up":
		err = clientUp(args)
	case "echo":
		err = echo(args)
	case "verify":
		err = verifyCmd(args)
	default:
		err = fmt.Errorf("unknown command %q", os.Args[1])
	}
	if err != nil {
		log.Fatal(err)
	}
}

// ---------- CA ----------

type ca struct {
	cert *x509.Certificate
	key  *ecdsa.PrivateKey
}

func loadOrCreateCA(dir string) (*ca, error) {
	cp, kp := filepath.Join(dir, "ca.pem"), filepath.Join(dir, "ca.key")
	if cb, err := os.ReadFile(cp); err == nil {
		kb, err := os.ReadFile(kp)
		if err != nil {
			return nil, err
		}
		cb2, _ := pem.Decode(cb)
		kb2, _ := pem.Decode(kb)
		c, err := x509.ParseCertificate(cb2.Bytes)
		if err != nil {
			return nil, err
		}
		k, err := x509.ParseECPrivateKey(kb2.Bytes)
		if err != nil {
			return nil, err
		}
		return &ca{c, k}, nil
	}
	k, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tpl := &x509.Certificate{
		SerialNumber: serial(), Subject: pkix.Name{CommonName: "Ashlab Lab CA"},
		NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(365 * 24 * time.Hour),
		IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign | x509.KeyUsageCRLSign,
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &k.PublicKey, k)
	if err != nil {
		return nil, err
	}
	kd, _ := x509.MarshalECPrivateKey(k)
	if err := os.WriteFile(cp, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), 0o644); err != nil {
		return nil, err
	}
	if err := os.WriteFile(kp, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: kd}), 0o600); err != nil {
		return nil, err
	}
	c, _ := x509.ParseCertificate(der)
	return &ca{c, k}, nil
}

func serial() *big.Int {
	n, _ := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 120))
	return n
}

func (c *ca) sign(pub any, cn string, ips []net.IP, dns []string, usage x509.ExtKeyUsage, ttl time.Duration) ([]byte, error) {
	tpl := &x509.Certificate{
		SerialNumber: serial(), Subject: pkix.Name{CommonName: cn},
		NotBefore: time.Now().Add(-time.Minute), NotAfter: time.Now().Add(ttl),
		KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{usage},
		IPAddresses: ips, DNSNames: dns,
	}
	der, err := x509.CreateCertificate(rand.Reader, tpl, c.cert, pub, c.key)
	if err != nil {
		return nil, err
	}
	return pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}), nil
}

func (c *ca) signCSR(csrPEM, cn string, ttl time.Duration) ([]byte, error) {
	b, _ := pem.Decode([]byte(csrPEM))
	if b == nil {
		return nil, errors.New("bad CSR")
	}
	csr, err := x509.ParseCertificateRequest(b.Bytes)
	if err != nil {
		return nil, err
	}
	if err := csr.CheckSignature(); err != nil {
		return nil, err
	}
	return c.sign(csr.PublicKey, cn, nil, nil, x509.ExtKeyUsageClientAuth, ttl)
}

// ---------- serve ----------

type labDesired struct {
	Revision int64           `json:"revision"`
	Peers    []protocol.Peer `json:"peers"`
	Proxy    struct {
		Enabled         bool                      `json:"enabled"`
		RevokedJTIs     []string                  `json:"revoked_jtis"`
		RevokedSubjects []protocol.RevokedSubject `json:"revoked_subjects"`
	} `json:"proxy"`
}

func serve(args []string) error {
	fs := flag.NewFlagSet("serve", flag.ExitOnError)
	dir := fs.String("dir", "", "lab state dir")
	listen := fs.String("listen", "127.0.0.1:9443", "listen address")
	tokFile := fs.String("enroll-token-file", "", "one-time enrollment token file")
	certTTL := fs.Duration("client-cert-ttl", 30*24*time.Hour, "client certificate lifetime")
	_ = fs.Parse(args)
	if *dir == "" || *tokFile == "" {
		return errors.New("--dir and --enroll-token-file required")
	}
	c, err := loadOrCreateCA(*dir)
	if err != nil {
		return err
	}
	skPath := filepath.Join(*dir, "proxy-signing.key")
	if _, err := os.Stat(skPath); err != nil {
		sk, pk := token.NewKeyPair()
		_ = os.WriteFile(skPath, []byte(sk), 0o600)
		_ = os.WriteFile(filepath.Join(*dir, "proxy-verify.pub"), []byte(pk), 0o644)
	}
	pkb, _ := os.ReadFile(filepath.Join(*dir, "proxy-verify.pub"))

	host, _, _ := net.SplitHostPort(*listen)
	srvKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	srvCertPEM, err := c.sign(&srvKey.PublicKey, "lab-control-plane", []net.IP{net.ParseIP(host)}, []string{"localhost"}, x509.ExtKeyUsageServerAuth, 24*time.Hour)
	if err != nil {
		return err
	}
	kd, _ := x509.MarshalECPrivateKey(srvKey)
	srvCert, err := tls.X509KeyPair(srvCertPEM, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: kd}))
	if err != nil {
		return err
	}
	pool := x509.NewCertPool()
	pool.AddCert(c.cert)

	var mu sync.Mutex
	readDesired := func() (protocol.DesiredState, error) {
		var d labDesired
		if err := fsutil.ReadJSON(filepath.Join(*dir, "desired.json"), &d); err != nil {
			return protocol.DesiredState{}, err
		}
		return protocol.DesiredState{Revision: d.Revision, Peers: d.Peers, Proxy: protocol.ProxyState{
			Enabled: d.Proxy.Enabled, VerifyKeys: []string{strings.TrimSpace(string(pkb))},
			RevokedJTIs: d.Proxy.RevokedJTIs, RevokedSubjects: d.Proxy.RevokedSubjects, MaxConnsPerToken: 64,
		}}, nil
	}
	nodeOnly := func(h http.HandlerFunc) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			if r.TLS == nil || len(r.TLS.VerifiedChains) == 0 || r.TLS.VerifiedChains[0][0].Subject.CommonName != labServerID {
				http.Error(w, "client certificate required", http.StatusUnauthorized)
				return
			}
			h(w, r)
		}
	}
	writeJSON := func(w http.ResponseWriter, v any) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(v)
	}

	mux := http.NewServeMux()
	mux.HandleFunc("POST /agent/v1/enroll", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		want, err := os.ReadFile(*tokFile)
		got := strings.TrimPrefix(r.Header.Get("Authorization"), "Bearer ")
		if err != nil || len(want) == 0 || subtle.ConstantTimeCompare([]byte(strings.TrimSpace(string(want))), []byte(got)) != 1 {
			http.Error(w, "invalid enrollment token", http.StatusUnauthorized)
			return
		}
		var req protocol.EnrollRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			http.Error(w, "bad request", 400)
			return
		}
		if _, err := wgtypes.ParseKey(req.WGPublicKey); err != nil {
			http.Error(w, "bad wg key", 400)
			return
		}
		cert, err := c.signCSR(req.CSRPEM, labServerID, *certTTL)
		if err != nil {
			http.Error(w, err.Error(), 400)
			return
		}
		_ = os.Remove(*tokFile) // one-time
		_ = os.WriteFile(filepath.Join(*dir, "node-wg.pub"), []byte(req.WGPublicKey), 0o644)
		writeJSON(w, protocol.EnrollResponse{ServerID: labServerID, CertificatePEM: string(cert),
			ClientCAPEM: string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: c.cert.Raw})),
			WireGuard:   protocol.WireGuardConfig{Address: "10.8.0.1/16", ListenPort: 51820}})
	})
	mux.HandleFunc("GET /agent/v1/state", nodeOnly(func(w http.ResponseWriter, r *http.Request) {
		since, _ := strconv.ParseInt(r.URL.Query().Get("since"), 10, 64)
		wait, _ := strconv.Atoi(r.URL.Query().Get("wait"))
		deadline := time.Now().Add(time.Duration(min(max(wait, 0), 60)) * time.Second)
		for {
			st, err := readDesired()
			if err == nil && st.Revision > since {
				writeJSON(w, st)
				return
			}
			if time.Now().After(deadline) {
				w.WriteHeader(http.StatusNoContent)
				return
			}
			select {
			case <-r.Context().Done():
				return
			case <-time.After(200 * time.Millisecond):
			}
		}
	}))
	mux.HandleFunc("POST /agent/v1/heartbeat", nodeOnly(func(w http.ResponseWriter, r *http.Request) {
		var hb protocol.Heartbeat
		if err := json.NewDecoder(r.Body).Decode(&hb); err != nil {
			http.Error(w, "bad request", 400)
			return
		}
		_ = fsutil.WriteJSON(filepath.Join(*dir, "heartbeat.json"), hb, 0o644)
		w.WriteHeader(http.StatusNoContent)
	}))
	mux.HandleFunc("POST /agent/v1/certificate/renew", nodeOnly(func(w http.ResponseWriter, r *http.Request) {
		var req protocol.RenewRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			http.Error(w, "bad request", 400)
			return
		}
		cert, err := c.signCSR(req.CSRPEM, labServerID, *certTTL)
		if err != nil {
			http.Error(w, err.Error(), 400)
			return
		}
		writeJSON(w, protocol.RenewResponse{CertificatePEM: string(cert)})
	}))

	hs := &http.Server{Addr: *listen, Handler: mux, ReadHeaderTimeout: 10 * time.Second,
		TLSConfig: &tls.Config{Certificates: []tls.Certificate{srvCert}, ClientCAs: pool, ClientAuth: tls.VerifyClientCertIfGiven}}
	log.Printf("labcp listening on %s", *listen)
	return hs.ListenAndServeTLS("", "")
}

// ---------- helpers ----------

func issueCertCmd(args []string) error {
	fs := flag.NewFlagSet("issue-cert", flag.ExitOnError)
	dir := fs.String("dir", "", "lab dir")
	ip := fs.String("ip", "", "IP SAN")
	certOut := fs.String("cert", "", "cert output")
	keyOut := fs.String("key", "", "key output")
	_ = fs.Parse(args)
	c, err := loadOrCreateCA(*dir)
	if err != nil {
		return err
	}
	k, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	cert, err := c.sign(&k.PublicKey, *ip, []net.IP{net.ParseIP(*ip)}, nil, x509.ExtKeyUsageServerAuth, 24*time.Hour)
	if err != nil {
		return err
	}
	kd, _ := x509.MarshalECPrivateKey(k)
	if err := os.WriteFile(*certOut, cert, 0o644); err != nil {
		return err
	}
	return os.WriteFile(*keyOut, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: kd}), 0o600)
}

func mint(args []string) error {
	fs := flag.NewFlagSet("mint", flag.ExitOnError)
	dir := fs.String("dir", "", "lab dir")
	sub := fs.String("sub", "", "subject (device id)")
	aud := fs.String("aud", labServerID, "audience (server id)")
	jti := fs.String("jti", "", "token id")
	ttl := fs.Duration("ttl", time.Hour, "lifetime")
	_ = fs.Parse(args)
	sk, err := os.ReadFile(filepath.Join(*dir, "proxy-signing.key"))
	if err != nil {
		return err
	}
	if *jti == "" {
		*jti = fmt.Sprintf("jti-%d", time.Now().UnixNano())
	}
	t, err := token.Issue(strings.TrimSpace(string(sk)), *jti, *sub, *aud, time.Now(), *ttl)
	if err != nil {
		return err
	}
	fmt.Println(t)
	return nil
}

func clientUp(args []string) error {
	fs := flag.NewFlagSet("client-up", flag.ExitOnError)
	iface := fs.String("iface", "wgc", "interface")
	priv := fs.String("private", "", "client private key")
	addr := fs.String("address", "", "client tunnel address/32")
	peer := fs.String("peer", "", "server public key")
	endpoint := fs.String("endpoint", "", "server endpoint ip:port")
	route := fs.String("route", "", "network to route through the tunnel")
	_ = fs.Parse(args)
	pk, err := wgtypes.ParseKey(*priv)
	if err != nil {
		return err
	}
	spk, err := wgtypes.ParseKey(*peer)
	if err != nil {
		return err
	}
	ep, err := net.ResolveUDPAddr("udp", *endpoint)
	if err != nil {
		return err
	}
	la := netlink.NewLinkAttrs()
	la.Name, la.MTU = *iface, 1420
	if err := netlink.LinkAdd(&netlink.Wireguard{LinkAttrs: la}); err != nil {
		return err
	}
	link, _ := netlink.LinkByName(*iface)
	a, err := netlink.ParseAddr(*addr)
	if err != nil {
		return err
	}
	if err := netlink.AddrAdd(link, a); err != nil {
		return err
	}
	wc, err := wgctrl.New()
	if err != nil {
		return err
	}
	defer wc.Close()
	_, all, _ := net.ParseCIDR("0.0.0.0/0")
	ka := 5 * time.Second
	if err := wc.ConfigureDevice(*iface, wgtypes.Config{PrivateKey: &pk, Peers: []wgtypes.PeerConfig{{
		PublicKey: spk, Endpoint: ep, AllowedIPs: []net.IPNet{*all}, PersistentKeepaliveInterval: &ka,
	}}}); err != nil {
		return err
	}
	if err := netlink.LinkSetUp(link); err != nil {
		return err
	}
	_, dst, err := net.ParseCIDR(*route)
	if err != nil {
		return err
	}
	return netlink.RouteAdd(&netlink.Route{LinkIndex: link.Attrs().Index, Dst: dst})
}

func echo(args []string) error {
	fs := flag.NewFlagSet("echo", flag.ExitOnError)
	listen := fs.String("listen", "", "address")
	_ = fs.Parse(args)
	srv := &http.Server{Addr: *listen, ReadHeaderTimeout: 5 * time.Second, Handler: http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h, _, _ := net.SplitHostPort(r.RemoteAddr)
		fmt.Fprintln(w, h)
	})}
	return srv.ListenAndServe()
}

func verifyCmd(args []string) error {
	fs := flag.NewFlagSet("verify", flag.ExitOnError)
	pub := fs.String("pub", "", "hex public key")
	aud := fs.String("aud", "", "expected audience (server id)")
	_ = fs.Parse(args)
	v, err := token.NewVerifier(*aud, []string{*pub})
	if err != nil {
		return err
	}
	c, err := v.Verify(fs.Arg(0))
	if err != nil {
		return err
	}
	return json.NewEncoder(os.Stdout).Encode(map[string]any{"jti": c.JTI, "sub": c.Subject, "aud": c.Audience,
		"iat": c.IssuedAt.Unix(), "exp": c.ExpiresAt.Unix(), "tp": c.ThreatProtection, "nx": c.Next, "rl": c.Relay})
}
