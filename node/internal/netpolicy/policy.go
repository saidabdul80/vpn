// Package netpolicy decides which destinations VPN/proxy users may reach.
// It blocks internal, cloud-metadata and non-routable ranges (SSRF protection)
// and abuse-prone ports such as SMTP/25.
package netpolicy

import (
	"errors"
	"fmt"
	"net"
	"net/netip"
	"strconv"
	"syscall"
)

// ErrForbidden is returned when a destination is not allowed.
var ErrForbidden = errors.New("destination not allowed")

var blockedPrefixes = mustPrefixes(
	"0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16",
	"172.16.0.0/12", "192.0.0.0/24", "192.168.0.0/16", "198.18.0.0/15",
	"224.0.0.0/4", "240.0.0.0/4",
	"::/128", "::1/128", "::ffff:0:0/96", "64:ff9b::/96", "100::/64", "fc00::/7",
	"fe80::/10", "ff00::/8", "2001:db8::/32",
)

// Policy is a destination filter.
type Policy struct {
	BlockedPorts map[int]bool
	extra        []netip.Prefix
	allow        []netip.Prefix
}

// Default returns the production policy.
func Default() *Policy {
	return &Policy{BlockedPorts: map[int]bool{25: true}}
}

// AlsoBlock adds prefixes (e.g. the node's own public/tunnel ranges).
func (p *Policy) AlsoBlock(cidrs ...string) error {
	for _, c := range cidrs {
		pr, err := netip.ParsePrefix(c)
		if err != nil {
			return err
		}
		p.extra = append(p.extra, pr)
	}
	return nil
}

// AllowException exempts prefixes from the built-in block list. It exists for
// tests only (e.g. to reach a loopback test server); production config never sets it.
func (p *Policy) AllowException(cidrs ...string) error {
	for _, c := range cidrs {
		pr, err := netip.ParsePrefix(c)
		if err != nil {
			return err
		}
		p.allow = append(p.allow, pr)
	}
	return nil
}

// AllowAddr reports whether ip:port may be dialled.
func (p *Policy) AllowAddr(ip netip.Addr, port int) error {
	ip = ip.Unmap()
	if !ip.IsValid() || p.BlockedPorts[port] || port <= 0 || port > 65535 {
		return ErrForbidden
	}
	for _, pr := range p.allow {
		if pr.Contains(ip) {
			return nil
		}
	}
	for _, pr := range blockedPrefixes {
		if pr.Contains(ip) {
			return ErrForbidden
		}
	}
	for _, pr := range p.extra {
		if pr.Contains(ip) {
			return ErrForbidden
		}
	}
	return nil
}

// Control is a net.Dialer Control hook enforcing the policy on the resolved
// address actually being connected to (immune to DNS rebinding).
func (p *Policy) Control(network, address string, _ syscall.RawConn) error {
	host, portStr, err := net.SplitHostPort(address)
	if err != nil {
		return ErrForbidden
	}
	ip, err := netip.ParseAddr(host)
	if err != nil {
		return ErrForbidden
	}
	port, err := strconv.Atoi(portStr)
	if err != nil {
		return ErrForbidden
	}
	if err := p.AllowAddr(ip, port); err != nil {
		return fmt.Errorf("%w: %s", ErrForbidden, network)
	}
	return nil
}

func mustPrefixes(cidrs ...string) []netip.Prefix {
	out := make([]netip.Prefix, 0, len(cidrs))
	for _, c := range cidrs {
		out = append(out, netip.MustParsePrefix(c))
	}
	return out
}
