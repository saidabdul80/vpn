// Package agent implements the Ashlab node agent: it enrolls the node, keeps
// the WireGuard peer table and proxy gateway state in sync with the control
// plane, and reports health. It keeps serving its last known state while the
// control plane is unreachable.
package agent

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync/atomic"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/cpclient"
	"github.com/ashlabtech/ashlab-vpn/node/internal/fsutil"
	"github.com/ashlabtech/ashlab-vpn/node/internal/identity"
	"github.com/ashlabtech/ashlab-vpn/node/internal/metrics"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
	"github.com/ashlabtech/ashlab-vpn/node/internal/wg"
)

// Config is /etc/ashlab/agent.json.
type Config struct {
	ControlPlaneURL  string   `json:"control_plane_url"`
	ServerCAFile     string   `json:"server_ca_file,omitempty"`
	DataDir          string   `json:"data_dir"`
	Interface        string   `json:"interface"`
	ProxyStateFile   string   `json:"proxy_state_file"`
	ProxyUsageURL    string   `json:"proxy_usage_url,omitempty"`
	Services         []string `json:"services"`
	HeartbeatSeconds int      `json:"heartbeat_seconds"`
	PollWaitSeconds  int      `json:"poll_wait_seconds"`
}

// LoadConfig reads and validates the config file, filling defaults.
func LoadConfig(path string) (*Config, error) {
	c := &Config{DataDir: "/var/lib/ashlab", Interface: "wg0", HeartbeatSeconds: 30, PollWaitSeconds: 25,
		ProxyStateFile: "/var/lib/ashlab/proxy-state.json"}
	if err := fsutil.ReadJSON(path, c); err != nil {
		return nil, fmt.Errorf("config %s: %w", path, err)
	}
	if !strings.HasPrefix(c.ControlPlaneURL, "https://") {
		return nil, errors.New("control_plane_url must be https")
	}
	if c.HeartbeatSeconds < 5 || c.PollWaitSeconds < 1 || c.PollWaitSeconds > 60 {
		return nil, errors.New("heartbeat_seconds must be >= 5 and poll_wait_seconds in 1..60")
	}
	return c, nil
}

func (c *Config) path(name string) string { return filepath.Join(c.DataDir, name) }

// Paths of files in the data dir.
const (
	FileWGKey      = "wg.key"
	FileAgentKey   = "agent.key"
	FileAgentCert  = "agent.crt"
	FileEnrollment = "enrollment.json"
	FileState      = "state.json"
)

// Enrollment is persisted after a successful enroll.
type Enrollment struct {
	ServerID   string                   `json:"server_id"`
	WireGuard  protocol.WireGuardConfig `json:"wireguard"`
	EnrolledAt time.Time                `json:"enrolled_at"`
}

// Enroll performs first-time registration with a one-time token.
func Enroll(ctx context.Context, c *Config, version, enrollToken string, force bool, log *slog.Logger) (*Enrollment, error) {
	if _, err := os.Stat(c.path(FileEnrollment)); err == nil && !force {
		return nil, errors.New("node is already enrolled (use --force to re-enroll)")
	}
	if err := os.MkdirAll(c.DataDir, 0o700); err != nil {
		return nil, err
	}
	wgKey, err := wg.LoadOrCreateKey(c.path(FileWGKey))
	if err != nil {
		return nil, fmt.Errorf("wireguard key: %w", err)
	}
	ak, err := identity.LoadOrCreateKey(c.path(FileAgentKey))
	if err != nil {
		return nil, fmt.Errorf("agent key: %w", err)
	}
	host, _ := os.Hostname()
	csr, err := identity.CSR(ak, host)
	if err != nil {
		return nil, err
	}
	tlsCfg, err := cpclient.TLSConfig(c.ServerCAFile, nil)
	if err != nil {
		return nil, err
	}
	cl, err := cpclient.New(c.ControlPlaneURL, version, tlsCfg)
	if err != nil {
		return nil, err
	}
	resp, err := cl.Enroll(ctx, enrollToken, protocol.EnrollRequest{
		CSRPEM: csr, WGPublicKey: wgKey.PublicKey().String(), AgentVersion: version, Hostname: host,
	})
	if err != nil {
		return nil, err
	}
	if err := identity.CheckCertMatchesKey([]byte(resp.CertificatePEM), ak); err != nil {
		return nil, err
	}
	if _, err := wg.NewManager(c.Interface, resp.WireGuard.Address, nil); err != nil {
		return nil, err
	}
	if err := fsutil.WriteAtomic(c.path(FileAgentCert), []byte(resp.CertificatePEM), 0o600); err != nil {
		return nil, err
	}
	e := &Enrollment{ServerID: resp.ServerID, WireGuard: resp.WireGuard, EnrolledAt: time.Now().UTC()}
	if err := fsutil.WriteJSON(c.path(FileEnrollment), e, 0o600); err != nil {
		return nil, err
	}
	log.Info("enrolled", "server_id", e.ServerID, "wg_public_key", wgKey.PublicKey().String())
	return e, nil
}

// Agent is a running agent.
type Agent struct {
	cfg        *Config
	version    string
	log        *slog.Logger
	enrollment *Enrollment
	client     *cpclient.Client
	certs      *identity.Store
	wg         *wg.Manager
	wgClient   wg.Client
	sampler    metrics.Sampler
	applied    atomic.Int64
	proxyHTTP  *http.Client
}

// New prepares an agent from an enrolled data dir.
func New(cfg *Config, version string, log *slog.Logger, wgClient wg.Client) (*Agent, error) {
	var e Enrollment
	if err := fsutil.ReadJSON(cfg.path(FileEnrollment), &e); err != nil {
		return nil, fmt.Errorf("not enrolled (%w); run `ashlab-agent enroll` first", err)
	}
	certs := &identity.Store{CertPath: cfg.path(FileAgentCert), KeyPath: cfg.path(FileAgentKey)}
	if _, err := certs.Get(); err != nil {
		return nil, err
	}
	tlsCfg, err := cpclient.TLSConfig(cfg.ServerCAFile, certs)
	if err != nil {
		return nil, err
	}
	cl, err := cpclient.New(cfg.ControlPlaneURL, version, tlsCfg)
	if err != nil {
		return nil, err
	}
	m, err := wg.NewManager(cfg.Interface, e.WireGuard.Address, wgClient)
	if err != nil {
		return nil, err
	}
	return &Agent{cfg: cfg, version: version, log: log, enrollment: &e, client: cl, certs: certs, wg: m,
		wgClient: wgClient, proxyHTTP: &http.Client{Timeout: 2 * time.Second}}, nil
}

// Run blocks until ctx is cancelled.
func (a *Agent) Run(ctx context.Context) error {
	key, err := wg.LoadOrCreateKey(a.cfg.path(FileWGKey))
	if err != nil {
		return err
	}
	w := a.enrollment.WireGuard
	if err := a.wg.EnsureInterface(key, w.ListenPort, w.MTU, w.Address); err != nil {
		return fmt.Errorf("wireguard interface: %w", err)
	}
	a.log.Info("interface ready", "iface", a.cfg.Interface, "port", w.ListenPort, "server_id", a.enrollment.ServerID)

	var cached protocol.DesiredState
	if err := fsutil.ReadJSON(a.cfg.path(FileState), &cached); err == nil {
		if err := a.apply(&cached, false); err != nil {
			a.log.Error("applying cached state failed", "err", err)
		} else {
			a.log.Info("applied cached state", "revision", cached.Revision, "peers", len(cached.Peers))
		}
	}

	go a.heartbeatLoop(ctx)
	go a.renewLoop(ctx)
	go a.resyncLoop(ctx)
	a.pollLoop(ctx)
	return nil
}

func (a *Agent) apply(st *protocol.DesiredState, persist bool) error {
	res, err := a.wg.Reconcile(st.Peers)
	if err != nil {
		return err
	}
	if len(res.Rejected) > 0 {
		a.log.Warn("rejected peers from control plane", "count", len(res.Rejected), "reasons", res.Rejected)
	}
	if err := fsutil.WriteJSON(a.cfg.ProxyStateFile, proxyFile{ServerID: a.enrollment.ServerID, ProxyState: st.Proxy}, 0o644); err != nil {
		return fmt.Errorf("proxy state: %w", err)
	}
	if persist {
		if err := fsutil.WriteJSON(a.cfg.path(FileState), st, 0o600); err != nil {
			return err
		}
	}
	a.applied.Store(st.Revision)
	if res.Added+res.Removed+res.Updated > 0 {
		a.log.Info("reconciled", "revision", st.Revision, "added", res.Added, "removed", res.Removed, "updated", res.Updated)
	}
	return nil
}

// proxyFile is what the proxy gateway reads.
type proxyFile struct {
	ServerID string `json:"server_id"`
	protocol.ProxyState
}

func (a *Agent) pollLoop(ctx context.Context) {
	backoff := time.Second
	wait := time.Duration(a.cfg.PollWaitSeconds) * time.Second
	for ctx.Err() == nil {
		st, err := a.client.FetchState(ctx, a.applied.Load(), wait)
		if err == nil && st != nil {
			if st.Revision < a.applied.Load() {
				a.log.Warn("ignoring older revision", "got", st.Revision, "have", a.applied.Load())
			} else {
				err = a.apply(st, true)
			}
		}
		if err != nil {
			if ctx.Err() != nil {
				return
			}
			a.log.Warn("state sync failed; keeping last known state", "err", err, "retry_in", backoff.String())
			sleep(ctx, backoff)
			backoff = min(backoff*2, 30*time.Second)
			continue
		}
		backoff = time.Second
	}
}

// resyncLoop periodically re-applies the cached state so out-of-band changes
// to the interface (e.g. manual edits, interface recreation) are corrected.
func (a *Agent) resyncLoop(ctx context.Context) {
	t := time.NewTicker(5 * time.Minute)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			var st protocol.DesiredState
			if err := fsutil.ReadJSON(a.cfg.path(FileState), &st); err == nil {
				if _, err := a.wg.Reconcile(st.Peers); err != nil {
					a.log.Warn("resync failed", "err", err)
				}
			}
		}
	}
}

func (a *Agent) heartbeatLoop(ctx context.Context) {
	_, _ = a.sampler.Read() // prime CPU delta
	t := time.NewTicker(time.Duration(a.cfg.HeartbeatSeconds) * time.Second)
	defer t.Stop()
	send := func() {
		hb := a.buildHeartbeat()
		if err := a.client.Heartbeat(ctx, hb); err != nil && ctx.Err() == nil {
			a.log.Warn("heartbeat failed", "err", err)
		}
	}
	send()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			send()
		}
	}
}

func (a *Agent) buildHeartbeat() protocol.Heartbeat {
	hb := protocol.Heartbeat{
		AgentVersion:    a.version,
		RevisionApplied: a.applied.Load(),
		Services:        metrics.ServiceStates(a.cfg.Services),
		PeerCounters:    []protocol.PeerCounter{},
		CertNotAfter:    a.certs.NotAfter().Unix(),
	}
	if s, err := a.sampler.Read(); err == nil {
		hb.CPUPercent, hb.MemoryPercent, hb.Load1, hb.UptimeSeconds = s.CPUPercent, s.MemoryPercent, s.Load1, s.UptimeSeconds
	}
	if dev, err := a.wgClient.Device(a.cfg.Interface); err == nil {
		hb.PeersTotal = len(dev.Peers)
		for _, p := range dev.Peers {
			if !p.LastHandshakeTime.IsZero() && time.Since(p.LastHandshakeTime) < 3*time.Minute {
				hb.PeersActive++
			}
			var hs int64
			if !p.LastHandshakeTime.IsZero() {
				hs = p.LastHandshakeTime.Unix()
			}
			hb.PeerCounters = append(hb.PeerCounters, protocol.PeerCounter{
				PublicKey: p.PublicKey.String(), RxBytes: p.ReceiveBytes, TxBytes: p.TransmitBytes, LastHandshakeUnix: hs,
			})
		}
	}
	hb.RxBytes = readUint(fmt.Sprintf("/sys/class/net/%s/statistics/rx_bytes", a.cfg.Interface))
	hb.TxBytes = readUint(fmt.Sprintf("/sys/class/net/%s/statistics/tx_bytes", a.cfg.Interface))
	if a.cfg.ProxyUsageURL != "" {
		if resp, err := a.proxyHTTP.Get(a.cfg.ProxyUsageURL); err == nil {
			var u protocol.ProxyUsage
			if resp.StatusCode == 200 && json.NewDecoder(io.LimitReader(resp.Body, 8<<20)).Decode(&u) == nil {
				hb.ProxyUsage = &u
			}
			resp.Body.Close()
		}
	}
	return hb
}

// renewLoop renews the mTLS certificate when fewer than 10 days remain.
func (a *Agent) renewLoop(ctx context.Context) {
	for {
		if na := a.certs.NotAfter(); !na.IsZero() && time.Until(na) < 10*24*time.Hour {
			if err := a.renew(ctx); err != nil {
				a.log.Error("certificate renewal failed", "err", err, "not_after", na)
			} else {
				a.log.Info("certificate renewed", "not_after", a.certs.NotAfter())
			}
		}
		if !sleep(ctx, 6*time.Hour) {
			return
		}
	}
}

func (a *Agent) renew(ctx context.Context) error {
	k, err := identity.LoadOrCreateKey(a.cfg.path(FileAgentKey))
	if err != nil {
		return err
	}
	csr, err := identity.CSR(k, a.enrollment.ServerID)
	if err != nil {
		return err
	}
	certPEM, err := a.client.Renew(ctx, csr)
	if err != nil {
		return err
	}
	if err := identity.CheckCertMatchesKey([]byte(certPEM), k); err != nil {
		return err
	}
	return fsutil.WriteAtomic(a.cfg.path(FileAgentCert), []byte(certPEM), 0o600)
}

func readUint(path string) uint64 {
	b, err := os.ReadFile(path)
	if err != nil {
		return 0
	}
	n, _ := strconv.ParseUint(strings.TrimSpace(string(b)), 10, 64)
	return n
}

func sleep(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-t.C:
		return true
	}
}
