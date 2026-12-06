package token

import (
	"strings"
	"testing"
	"time"
)

func TestVerify(t *testing.T) {
	sk, pk := NewKeyPair()
	otherSK, _ := NewKeyPair()
	_, rotatedPK := NewKeyPair()
	now := time.Now()

	good, err := Issue(sk, "j1", "dev-1", "gb-lon-01", now, time.Hour)
	if err != nil {
		t.Fatal(err)
	}
	expired, _ := Issue(sk, "j2", "dev-1", "gb-lon-01", now.Add(-2*time.Hour), time.Hour)
	wrongAud, _ := Issue(sk, "j3", "dev-1", "de-fra-01", now, time.Hour)
	wrongKey, _ := Issue(otherSK, "j4", "dev-1", "gb-lon-01", now, time.Hour)
	tooLong, _ := Issue(sk, "j5", "dev-1", "gb-lon-01", now, 24*time.Hour)
	future, _ := Issue(sk, "j6", "dev-1", "gb-lon-01", now.Add(10*time.Minute), time.Hour)

	v, err := NewVerifier("gb-lon-01", []string{rotatedPK, pk})
	if err != nil {
		t.Fatal(err)
	}
	c, err := v.Verify(good)
	if err != nil {
		t.Fatalf("good token rejected: %v", err)
	}
	if c.JTI != "j1" || c.Subject != "dev-1" || c.Audience != "gb-lon-01" {
		t.Fatalf("claims = %+v", c)
	}

	for name, tok := range map[string]string{
		"expired": expired, "wrong audience": wrongAud, "wrong key": wrongKey,
		"lifetime too long": tooLong, "not yet valid": future,
		"garbage": "v4.public.abc", "empty": "", "huge": strings.Repeat("a", 5000),
	} {
		if _, err := v.Verify(tok); err != ErrInvalid {
			t.Errorf("%s: want ErrInvalid, got %v", name, err)
		}
	}
}

func TestNewVerifierRejectsBadKey(t *testing.T) {
	if _, err := NewVerifier("s", []string{"zz"}); err == nil {
		t.Fatal("expected error")
	}
	if _, err := NewVerifier("", nil); err == nil {
		t.Fatal("expected error for empty server id")
	}
}

func TestOptionalClaims(t *testing.T) {
	sk, pk := NewKeyPair()
	v, _ := NewVerifier("gb-lon-01", []string{pk})
	now := time.Now()
	tok, err := IssueWith(sk, "j", "dev", "gb-lon-01", now, time.Hour, Options{
		ThreatProtection: []string{"malware", "ads"},
		Next:             &Hop{Host: "us-nyc-01.vpn.example.com", Port: 443, Token: "inner"},
	})
	if err != nil {
		t.Fatal(err)
	}
	c, err := v.Verify(tok)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Join(c.ThreatProtection, ",") != "malware,ads" || c.Next == nil || c.Next.Host != "us-nyc-01.vpn.example.com" || c.Relay {
		t.Fatalf("claims = %+v", c)
	}
	for name, o := range map[string]Options{
		"bad category":   {ThreatProtection: []string{"Mal ware"}},
		"bad hop host":   {Next: &Hop{Host: "evil host", Port: 443, Token: "x"}},
		"bad hop port":   {Next: &Hop{Host: "a.example", Port: 0, Token: "x"}},
		"relay with hop": {Relay: true, Next: &Hop{Host: "a.example", Port: 443, Token: "x"}},
	} {
		tok, _ := IssueWith(sk, "j", "dev", "gb-lon-01", now, time.Hour, o)
		if _, err := v.Verify(tok); err != ErrInvalid {
			t.Errorf("%s: want ErrInvalid, got %v", name, err)
		}
	}
}
