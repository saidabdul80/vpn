package blocklist

import (
	"strings"
	"testing"
)

func TestBlocked(t *testing.T) {
	b := NewBuilder()
	if err := b.Add("malware", strings.NewReader("# comment\nevil.example\n*.Bad.Test.\nnot a domain\ncom\n")); err != nil {
		t.Fatal(err)
	}
	if err := b.Add("ads", strings.NewReader("ads.example.net\nevil.example\n")); err != nil {
		t.Fatal(err)
	}
	s := b.Build()
	if s.Len() != 3 {
		t.Fatalf("len = %d, want 3 (single-label and malformed lines skipped)", s.Len())
	}
	mal, ads, both := s.Mask([]string{"malware"}), s.Mask([]string{"ads"}), s.Mask([]string{"malware", "ads", "unknown"})
	cases := []struct {
		host string
		mask uint16
		want bool
	}{
		{"evil.example", mal, true},
		{"WWW.Evil.Example.", mal, true},
		{"notevil.example", mal, false},
		{"bad.test", mal, true},
		{"x.y.bad.test", mal, true},
		{"ads.example.net", mal, false},
		{"ads.example.net", ads, true},
		{"cdn.ads.example.net", both, true},
		{"example.net", both, false},
		{"evil.example", 0, false},
		{"1.2.3.4", both, false},
		{"", both, false},
	}
	for _, c := range cases {
		if got := s.Blocked(c.host, c.mask); got != c.want {
			t.Errorf("Blocked(%q, %b) = %v, want %v", c.host, c.mask, got, c.want)
		}
	}
	if Empty().Blocked("evil.example", 0xffff) {
		t.Fatal("empty set blocked something")
	}
}
