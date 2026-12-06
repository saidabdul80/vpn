package proxy

import (
	"crypto/tls"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/blocklist"
	"github.com/ashlabtech/ashlab-vpn/node/internal/netpolicy"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
	"github.com/ashlabtech/ashlab-vpn/node/internal/token"
)

func (f *fixture) tokWith(t *testing.T, jti, sub, aud string, o token.Options) string {
	t.Helper()
	tk, err := token.IssueWith(f.sk, jti, sub, aud, time.Now(), time.Hour, o)
	if err != nil {
		t.Fatal(err)
	}
	return tk
}

func blocklistFor(t *testing.T, category string, domains ...string) *blocklist.Set {
	t.Helper()
	b := blocklist.NewBuilder()
	if err := b.Add(category, strings.NewReader(strings.Join(domains, "\n"))); err != nil {
		t.Fatal(err)
	}
	return b.Build()
}

func TestThreatProtectionBlocksConnectAndHTTP(t *testing.T) {
	f := setup(t)
	f.srv.SetBlocklists(blocklistFor(t, "malware", "evil.test"))
	on := f.tokWith(t, "tp1", "dev-1", "gb-lon-01", token.Options{ThreatProtection: []string{"malware"}})
	off := f.tok(t, "tp2", "dev-1", "gb-lon-01")

	code, c := f.rawConnect(t, "www.evil.test:443", on)
	c.Close()
	if code != http.StatusForbidden {
		t.Fatalf("blocked CONNECT: status %d", code)
	}
	// Without the claim the same host is dialled (and fails to resolve → 502, not 403).
	code, c = f.rawConnect(t, "www.evil.test:443", off)
	c.Close()
	if code == http.StatusForbidden {
		t.Fatal("token without threat protection was blocked")
	}

	resp, err := f.client(on).Get("http://evil.test/x")
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusForbidden || resp.Header.Get(BlockedHeader) != "threat-protection" {
		t.Fatalf("blocked HTTP: %d %v", resp.StatusCode, resp.Header)
	}
	// Unlisted hosts still work with protection on.
	resp, err = f.client(on).Get(f.upstream.URL)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != 200 {
		t.Fatalf("allowed host: %d", resp.StatusCode)
	}
	if f.srv.BlockedTotal() != 2 {
		t.Fatalf("blocked total = %d", f.srv.BlockedTotal())
	}
}

func TestRelayTokenOnlyFromEntryNodes(t *testing.T) {
	f := setup(t)
	relay := f.tokWith(t, "r1", "dev-1", "gb-lon-01", token.Options{Relay: true})
	target := strings.TrimPrefix(f.upstream.URL, "http://")
	code, c := f.rawConnect(t, target, relay)
	c.Close()
	if code != http.StatusProxyAuthRequired {
		t.Fatalf("relay token from unknown source: status %d", code)
	}
	if err := f.srv.UpdateState(protocol.ProxyState{Enabled: true, VerifyKeys: []string{f.pk}, RelaySources: []string{"127.0.0.1"}}); err != nil {
		t.Fatal(err)
	}
	code, c = f.rawConnect(t, target, relay)
	c.Close()
	if code != 200 {
		t.Fatalf("relay token from entry node: status %d", code)
	}
	if len(f.srv.Usage().Counters) != 0 {
		t.Fatal("relay traffic must not be counted twice")
	}
}

// TestDoubleVPN chains entry → exit → destination for CONNECT and plain HTTP.
func TestDoubleVPN(t *testing.T) {
	entry := setup(t)
	exitTrusted := setup(t)
	exit := exitTrusted.srv
	exit.ServerID = "us-nyc-01"
	if err := exit.UpdateState(protocol.ProxyState{Enabled: true, VerifyKeys: []string{entry.pk}, RelaySources: []string{"127.0.0.1"}}); err != nil {
		t.Fatal(err)
	}
	exit.SetBlocklists(blocklistFor(t, "ads", "ads.test"))
	entry.srv.NextHopTLS = &tls.Config{InsecureSkipVerify: true} // test-only self-signed exit cert

	// The destination records which address connected to it.
	var seen string
	dest := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		seen = r.RemoteAddr
		fmt.Fprint(w, "via exit")
	}))
	t.Cleanup(dest.Close)

	exitPort, _ := strconv.Atoi(exitTrusted.proxyURL.Port())
	inner := entry.tokWith(t, "x1", "dev-9", "us-nyc-01", token.Options{Relay: true, ThreatProtection: []string{"ads"}})
	outer := entry.tokWith(t, "e1", "dev-9", "gb-lon-01", token.Options{
		ThreatProtection: []string{"ads"},
		Next:             &token.Hop{Host: exitTrusted.proxyURL.Hostname(), Port: exitPort, Token: inner},
	})

	code, c := entry.rawConnect(t, strings.TrimPrefix(dest.URL, "http://"), outer)
	if code != 200 {
		t.Fatalf("double CONNECT: status %d", code)
	}
	fmt.Fprintf(c, "GET / HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n")
	b, _ := io.ReadAll(c)
	c.Close()
	if !strings.Contains(string(b), "via exit") {
		t.Fatalf("double CONNECT response: %q", b)
	}

	resp, err := entry.client(outer).Get(dest.URL + "/plain")
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	if resp.StatusCode != 200 || string(body) != "via exit" {
		t.Fatalf("double HTTP: %d %q", resp.StatusCode, body)
	}
	if seen == "" {
		t.Fatal("destination never reached")
	}

	// The exit node enforces the relay token's categories even if the entry has no lists.
	resp, err = entry.client(outer).Get("http://ads.test/")
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusForbidden || resp.Header.Get(BlockedHeader) == "" {
		t.Fatalf("exit-side block: %d", resp.StatusCode)
	}

	// Usage is counted once, on the entry node.
	if u := exit.Usage(); len(u.Counters) != 0 {
		t.Fatalf("exit counted relay usage: %+v", u)
	}
	if u := entry.srv.Usage(); len(u.Counters) != 1 || u.Counters[0].Subject != "dev-9" {
		t.Fatalf("entry usage: %+v", u)
	}
}

func TestDoubleVPNExitRejectsWrongRelay(t *testing.T) {
	entry := setup(t)
	exitF := setup(t)
	exitF.srv.ServerID = "us-nyc-01"
	// Exit does not list the entry as a relay source.
	if err := exitF.srv.UpdateState(protocol.ProxyState{Enabled: true, VerifyKeys: []string{entry.pk}}); err != nil {
		t.Fatal(err)
	}
	entry.srv.NextHopTLS = &tls.Config{InsecureSkipVerify: true}
	port, _ := strconv.Atoi(exitF.proxyURL.Port())
	inner := entry.tokWith(t, "x2", "dev-9", "us-nyc-01", token.Options{Relay: true})
	outer := entry.tokWith(t, "e2", "dev-9", "gb-lon-01", token.Options{Next: &token.Hop{Host: "127.0.0.1", Port: port, Token: inner}})
	code, c := entry.rawConnect(t, strings.TrimPrefix(entry.upstream.URL, "http://"), outer)
	c.Close()
	if code != http.StatusBadGateway {
		t.Fatalf("status %d, want 502", code)
	}
}

func TestMalformedClaimsRejected(t *testing.T) {
	f := setup(t)
	// A relay token that also names a next hop is invalid.
	bad := f.tokWith(t, "m1", "dev-1", "gb-lon-01", token.Options{Relay: true, Next: &token.Hop{Host: "a.example", Port: 443, Token: "t"}})
	if _, err := token.NewVerifier("gb-lon-01", []string{f.pk}); err != nil {
		t.Fatal(err)
	}
	resp, err := f.client(bad).Get(f.upstream.URL)
	if err != nil {
		t.Fatal(err)
	}
	resp.Body.Close()
	if resp.StatusCode != http.StatusProxyAuthRequired {
		t.Fatalf("status %d", resp.StatusCode)
	}
}

var _ = url.URL{}
var _ = slog.Default
var _ = netpolicy.Default
