package wg

import (
	"net"
	"testing"
	"time"

	"golang.zx2c4.com/wireguard/wgctrl/wgtypes"

	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
)

// fakeClient models the kernel's peer table for unit tests.
type fakeClient struct {
	peers   map[wgtypes.Key]wgtypes.Peer
	applies int
}

func (f *fakeClient) Device(string) (*wgtypes.Device, error) {
	d := &wgtypes.Device{}
	for _, p := range f.peers {
		d.Peers = append(d.Peers, p)
	}
	return d, nil
}

func (f *fakeClient) ConfigureDevice(_ string, cfg wgtypes.Config) error {
	f.applies++
	for _, pc := range cfg.Peers {
		if pc.Remove {
			delete(f.peers, pc.PublicKey)
			continue
		}
		p := f.peers[pc.PublicKey]
		p.PublicKey = pc.PublicKey
		if pc.ReplaceAllowedIPs {
			p.AllowedIPs = pc.AllowedIPs
		}
		f.peers[pc.PublicKey] = p
	}
	return nil
}

func key(t *testing.T) wgtypes.Key {
	k, err := wgtypes.GeneratePrivateKey()
	if err != nil {
		t.Fatal(err)
	}
	return k.PublicKey()
}

func TestReconcile(t *testing.T) {
	fc := &fakeClient{peers: map[wgtypes.Key]wgtypes.Peer{}}
	m, err := NewManager("wg0", "10.8.0.1/16", fc)
	if err != nil {
		t.Fatal(err)
	}
	a, b, c := key(t), key(t), key(t)

	res, err := m.Reconcile([]protocol.Peer{
		{PublicKey: a.String(), AllowedIPs: []string{"10.8.0.2/32"}},
		{PublicKey: b.String(), AllowedIPs: []string{"10.8.0.3/32"}},
	})
	if err != nil || res.Added != 2 || len(fc.peers) != 2 {
		t.Fatalf("initial: %+v %v peers=%d", res, err, len(fc.peers))
	}

	// Keep a with a recorded handshake; it must not be touched.
	pa := fc.peers[a]
	pa.LastHandshakeTime = time.Unix(1700000000, 0)
	fc.peers[a] = pa
	applies := fc.applies

	res, err = m.Reconcile([]protocol.Peer{
		{PublicKey: a.String(), AllowedIPs: []string{"10.8.0.2/32"}},
		{PublicKey: c.String(), AllowedIPs: []string{"10.8.0.4/32"}},
	})
	if err != nil || res.Added != 1 || res.Removed != 1 || res.Updated != 0 {
		t.Fatalf("second: %+v %v", res, err)
	}
	if _, ok := fc.peers[b]; ok {
		t.Fatal("b not removed")
	}
	if !fc.peers[a].LastHandshakeTime.Equal(time.Unix(1700000000, 0)) {
		t.Fatal("unchanged peer was reconfigured")
	}
	if fc.applies != applies+1 {
		t.Fatalf("expected one batched apply, got %d", fc.applies-applies)
	}

	// No-op reconcile performs no kernel call.
	applies = fc.applies
	if _, err := m.Reconcile([]protocol.Peer{
		{PublicKey: a.String(), AllowedIPs: []string{"10.8.0.2/32"}},
		{PublicKey: c.String(), AllowedIPs: []string{"10.8.0.4/32"}},
	}); err != nil || fc.applies != applies {
		t.Fatalf("no-op caused apply: %v", err)
	}

	// Address change is an update.
	res, _ = m.Reconcile([]protocol.Peer{
		{PublicKey: a.String(), AllowedIPs: []string{"10.8.0.9/32"}},
		{PublicKey: c.String(), AllowedIPs: []string{"10.8.0.4/32"}},
	})
	if res.Updated != 1 || !fc.peers[a].AllowedIPs[0].IP.Equal(net.ParseIP("10.8.0.9").To4()) {
		t.Fatalf("update: %+v %v", res, fc.peers[a].AllowedIPs)
	}
}

func TestReconcileRejectsUnsafePeers(t *testing.T) {
	fc := &fakeClient{peers: map[wgtypes.Key]wgtypes.Peer{}}
	m, _ := NewManager("wg0", "10.8.0.1/16", fc)
	good := key(t)
	bad := []protocol.Peer{
		{PublicKey: "not-a-key", AllowedIPs: []string{"10.8.0.5/32"}},
		{PublicKey: key(t).String(), AllowedIPs: []string{"0.0.0.0/0"}},
		{PublicKey: key(t).String(), AllowedIPs: []string{"192.168.1.5/32"}},
		{PublicKey: key(t).String(), AllowedIPs: []string{"10.8.0.1/32"}},  // gateway
		{PublicKey: key(t).String(), AllowedIPs: []string{"10.8.0.0/32"}},  // network address
		{PublicKey: key(t).String(), AllowedIPs: []string{"10.8.0.0/24"}},  // not a host route
		{PublicKey: key(t).String(), AllowedIPs: []string{"10.8.0.10/32"}}, // duplicate of good
		{PublicKey: key(t).String(), AllowedIPs: nil},
	}
	desired := append([]protocol.Peer{{PublicKey: good.String(), AllowedIPs: []string{"10.8.0.10/32"}}}, bad...)
	res, err := m.Reconcile(desired)
	if err != nil {
		t.Fatal(err)
	}
	if res.Added != 1 || len(res.Rejected) != len(bad) || len(fc.peers) != 1 {
		t.Fatalf("res=%+v peers=%d", res, len(fc.peers))
	}
}
