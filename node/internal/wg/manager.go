// Package wg owns the node's WireGuard interface: it creates it, sets the
// node key/port/address, and reconciles the peer list with the desired state
// using the kernel API (wgctrl/netlink) — no shelling out to wg(8).
package wg

import (
	"errors"
	"fmt"
	"net"
	"net/netip"
	"os"
	"strings"

	"github.com/vishvananda/netlink"
	"golang.zx2c4.com/wireguard/wgctrl"
	"golang.zx2c4.com/wireguard/wgctrl/wgtypes"

	"github.com/ashlabtech/ashlab-vpn/node/internal/fsutil"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
)

// Client is the subset of wgctrl used here (allows tests with a fake).
type Client interface {
	Device(name string) (*wgtypes.Device, error)
	ConfigureDevice(name string, cfg wgtypes.Config) error
}

// Manager reconciles one interface.
type Manager struct {
	Iface  string
	Client Client
	// Subnet is the tunnel network (e.g. 10.8.0.0/16). Peer addresses outside it are rejected.
	Subnet netip.Prefix
	// Gateway is the node's own tunnel address; it can never be assigned to a peer.
	Gateway netip.Addr
}

// NewManager parses addressCIDR ("10.8.0.1/16").
func NewManager(iface, addressCIDR string, c Client) (*Manager, error) {
	pr, err := netip.ParsePrefix(addressCIDR)
	if err != nil {
		return nil, fmt.Errorf("wireguard address: %w", err)
	}
	if !pr.Addr().Is4() {
		return nil, errors.New("wireguard address must be IPv4 in v1")
	}
	return &Manager{Iface: iface, Client: c, Subnet: pr.Masked(), Gateway: pr.Addr()}, nil
}

// LoadOrCreateKey reads a base64 private key from path or generates one (0600).
func LoadOrCreateKey(path string) (wgtypes.Key, error) {
	b, err := os.ReadFile(path)
	if err == nil {
		return wgtypes.ParseKey(strings.TrimSpace(string(b)))
	}
	if !errors.Is(err, os.ErrNotExist) {
		return wgtypes.Key{}, err
	}
	k, err := wgtypes.GeneratePrivateKey()
	if err != nil {
		return wgtypes.Key{}, err
	}
	if err := fsutil.WriteAtomic(path, []byte(k.String()+"\n"), 0o600); err != nil {
		return wgtypes.Key{}, err
	}
	return k, nil
}

// EnsureInterface creates/configures the link (kernel WireGuard) without touching peers.
func (m *Manager) EnsureInterface(key wgtypes.Key, listenPort, mtu int, addressCIDR string) error {
	if mtu == 0 {
		mtu = 1420
	}
	link, err := netlink.LinkByName(m.Iface)
	if err != nil {
		var nf netlink.LinkNotFoundError
		if !errors.As(err, &nf) {
			return fmt.Errorf("lookup %s: %w", m.Iface, err)
		}
		la := netlink.NewLinkAttrs()
		la.Name = m.Iface
		la.MTU = mtu
		if err := netlink.LinkAdd(&netlink.Wireguard{LinkAttrs: la}); err != nil {
			return fmt.Errorf("create %s: %w", m.Iface, err)
		}
		if link, err = netlink.LinkByName(m.Iface); err != nil {
			return err
		}
	}
	if link.Type() != "wireguard" {
		return fmt.Errorf("%s exists but is %q, not wireguard", m.Iface, link.Type())
	}
	if link.Attrs().MTU != mtu {
		if err := netlink.LinkSetMTU(link, mtu); err != nil {
			return err
		}
	}
	addr, err := netlink.ParseAddr(addressCIDR)
	if err != nil {
		return err
	}
	if err := netlink.AddrReplace(link, addr); err != nil {
		return fmt.Errorf("address: %w", err)
	}
	if err := m.Client.ConfigureDevice(m.Iface, wgtypes.Config{PrivateKey: &key, ListenPort: &listenPort}); err != nil {
		return fmt.Errorf("configure: %w", err)
	}
	return netlink.LinkSetUp(link)
}

// Result summarises one reconciliation.
type Result struct {
	Added, Updated, Removed int
	Rejected                []string
}

// Reconcile makes the interface's peers equal to desired.
// Existing peers whose allowed IPs are unchanged are left untouched so that
// sessions and counters survive.
func (m *Manager) Reconcile(desired []protocol.Peer) (Result, error) {
	var res Result
	dev, err := m.Client.Device(m.Iface)
	if err != nil {
		return res, err
	}
	current := map[wgtypes.Key][]net.IPNet{}
	for _, p := range dev.Peers {
		current[p.PublicKey] = p.AllowedIPs
	}

	want := map[wgtypes.Key][]net.IPNet{}
	usedIPs := map[netip.Prefix]bool{}
	for _, p := range desired {
		k, err := wgtypes.ParseKey(p.PublicKey)
		if err != nil {
			res.Rejected = append(res.Rejected, "invalid public key")
			continue
		}
		ips, ok := m.validAllowedIPs(p.AllowedIPs, usedIPs)
		if !ok {
			res.Rejected = append(res.Rejected, "invalid allowed ips for "+shortKey(k))
			continue
		}
		if _, dup := want[k]; dup {
			res.Rejected = append(res.Rejected, "duplicate peer "+shortKey(k))
			continue
		}
		want[k] = ips
	}

	var cfgs []wgtypes.PeerConfig
	for k := range current {
		if _, ok := want[k]; !ok {
			cfgs = append(cfgs, wgtypes.PeerConfig{PublicKey: k, Remove: true})
			res.Removed++
		}
	}
	for k, ips := range want {
		cur, exists := current[k]
		if exists && sameIPs(cur, ips) {
			continue
		}
		cfgs = append(cfgs, wgtypes.PeerConfig{PublicKey: k, ReplaceAllowedIPs: true, AllowedIPs: ips})
		if exists {
			res.Updated++
		} else {
			res.Added++
		}
	}
	if len(cfgs) == 0 {
		return res, nil
	}
	return res, m.Client.ConfigureDevice(m.Iface, wgtypes.Config{Peers: cfgs})
}

// validAllowedIPs accepts only host routes (/32) inside the tunnel subnet,
// never the gateway and never an address already given to another peer.
// A compromised or buggy control plane therefore cannot route arbitrary
// networks through this node.
func (m *Manager) validAllowedIPs(in []string, used map[netip.Prefix]bool) ([]net.IPNet, bool) {
	if len(in) == 0 || len(in) > 4 {
		return nil, false
	}
	var out []net.IPNet
	for _, s := range in {
		pr, err := netip.ParsePrefix(s)
		if err != nil || !pr.Addr().Is4() || pr.Bits() != 32 || !m.Subnet.Contains(pr.Addr()) ||
			pr.Addr() == m.Gateway || pr.Addr() == m.Subnet.Addr() || used[pr] {
			return nil, false
		}
		used[pr] = true
		out = append(out, net.IPNet{IP: pr.Addr().AsSlice(), Mask: net.CIDRMask(32, 32)})
	}
	return out, true
}

func sameIPs(a, b []net.IPNet) bool {
	if len(a) != len(b) {
		return false
	}
	set := map[string]bool{}
	for _, n := range a {
		set[n.String()] = true
	}
	for _, n := range b {
		if !set[n.String()] {
			return false
		}
	}
	return true
}

func shortKey(k wgtypes.Key) string { return k.String()[:8] }

// OpenClient returns the real kernel client.
func OpenClient() (*wgctrl.Client, error) { return wgctrl.New() }
