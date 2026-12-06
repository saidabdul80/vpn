package netpolicy

import (
	"errors"
	"net/netip"
	"testing"
)

func TestAllowAddr(t *testing.T) {
	p := Default()
	if err := p.AlsoBlock("203.0.113.7/32"); err != nil {
		t.Fatal(err)
	}
	cases := []struct {
		ip   string
		port int
		ok   bool
	}{
		{"1.1.1.1", 443, true},
		{"2606:4700:4700::1111", 443, true},
		{"1.1.1.1", 25, false},
		{"127.0.0.1", 80, false},
		{"10.8.0.1", 53, false},
		{"169.254.169.254", 80, false},
		{"172.26.3.154", 22, false},
		{"192.168.1.1", 80, false},
		{"100.100.1.1", 80, false},
		{"::1", 80, false},
		{"::ffff:127.0.0.1", 80, false},
		{"fd00::1", 80, false},
		{"fe80::1", 80, false},
		{"203.0.113.7", 443, false},
		{"8.8.8.8", 0, false},
	}
	for _, c := range cases {
		err := p.AllowAddr(netip.MustParseAddr(c.ip), c.port)
		if (err == nil) != c.ok {
			t.Errorf("%s:%d allowed=%v, want %v", c.ip, c.port, err == nil, c.ok)
		}
	}
}

func TestControl(t *testing.T) {
	p := Default()
	if err := p.Control("tcp4", "93.184.216.34:443", nil); err != nil {
		t.Fatalf("public addr blocked: %v", err)
	}
	if err := p.Control("tcp4", "169.254.169.254:80", nil); !errors.Is(err, ErrForbidden) {
		t.Fatalf("metadata addr allowed: %v", err)
	}
	if err := p.Control("tcp4", "not-an-ip:80", nil); !errors.Is(err, ErrForbidden) {
		t.Fatalf("hostname should be rejected at dial: %v", err)
	}
}
