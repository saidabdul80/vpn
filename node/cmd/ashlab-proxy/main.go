// Command ashlab-proxy is the authenticated HTTPS proxy gateway used by the
// Ashlab Chrome extension. It reads its auth state from the file the node
// agent maintains and reloads its TLS certificate when it changes.
package main

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"flag"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"sort"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/blocklist"
	"github.com/ashlabtech/ashlab-vpn/node/internal/fsutil"
	"github.com/ashlabtech/ashlab-vpn/node/internal/netpolicy"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
	"github.com/ashlabtech/ashlab-vpn/node/internal/proxy"
)

var version = "dev"

type config struct {
	Listen      string   `json:"listen"`
	CertFile    string   `json:"cert_file"`
	KeyFile     string   `json:"key_file"`
	StateFile   string   `json:"state_file"`
	AdminListen string   `json:"admin_listen"`
	BlockCIDRs  []string `json:"block_cidrs"`
}

type stateFile struct {
	ServerID string `json:"server_id"`
	protocol.ProxyState
	BlocklistFiles map[string]string `json:"blocklist_files,omitempty"`
}

func main() {
	log := slog.New(slog.NewJSONHandler(os.Stdout, nil))
	cfgPath := flag.String("config", "/etc/ashlab/proxy.json", "config file")
	flag.Parse()
	if err := run(*cfgPath, log); err != nil {
		log.Error("ashlab-proxy failed", "err", err)
		os.Exit(1)
	}
}

func run(cfgPath string, log *slog.Logger) error {
	cfg := config{Listen: ":8443", AdminListen: "127.0.0.1:9101", StateFile: "/var/lib/ashlab/proxy-state.json"}
	if err := fsutil.ReadJSON(cfgPath, &cfg); err != nil {
		return err
	}
	pol := netpolicy.Default()
	if err := pol.AlsoBlock(cfg.BlockCIDRs...); err != nil {
		return err
	}
	srv := proxy.New("", pol, log)

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()
	go watchState(ctx, cfg.StateFile, srv, log)

	certs := &certReloader{cert: cfg.CertFile, key: cfg.KeyFile}
	if _, err := certs.get(nil); err != nil {
		return err
	}
	hs := &http.Server{
		Addr:    cfg.Listen,
		Handler: srv,
		TLSConfig: &tls.Config{
			MinVersion:     tls.VersionTLS12,
			GetCertificate: certs.get,
			NextProtos:     []string{"http/1.1"}, // CONNECT hijacking requires HTTP/1.1
		},
		TLSNextProto:      map[string]func(*http.Server, *tls.Conn, http.Handler){},
		ReadHeaderTimeout: 15 * time.Second,
		IdleTimeout:       120 * time.Second,
		ErrorLog:          nil,
	}
	admin := &http.Server{Addr: cfg.AdminListen, ReadHeaderTimeout: 5 * time.Second, Handler: adminMux(srv)}

	errc := make(chan error, 2)
	go func() { errc <- hs.ListenAndServeTLS("", "") }()
	go func() { errc <- admin.ListenAndServe() }()
	log.Info("ashlab-proxy listening", "addr", cfg.Listen, "admin", cfg.AdminListen, "version", version)

	select {
	case <-ctx.Done():
	case err := <-errc:
		if !errors.Is(err, http.ErrServerClosed) {
			return err
		}
	}
	sctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	_ = admin.Shutdown(sctx)
	return hs.Shutdown(sctx)
}

func adminMux(srv *proxy.Server) http.Handler {
	m := http.NewServeMux()
	m.HandleFunc("GET /usage", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(srv.Usage())
	})
	m.HandleFunc("GET /healthz", func(w http.ResponseWriter, _ *http.Request) { _, _ = w.Write([]byte("ok\n")) })
	return m
}

// watchState reloads the agent-written state file whenever it changes.
func watchState(ctx context.Context, path string, srv *proxy.Server, log *slog.Logger) {
	var last time.Time
	var lastLists string
	t := time.NewTicker(time.Second)
	defer t.Stop()
	for {
		if st, err := os.Stat(path); err == nil && !st.ModTime().Equal(last) {
			var f stateFile
			if err := fsutil.ReadJSON(path, &f); err != nil {
				log.Warn("proxy state unreadable", "err", err)
			} else if f.ServerID == "" {
				log.Warn("proxy state has no server_id")
			} else {
				srv.ServerID = f.ServerID
				if err := srv.UpdateState(f.ProxyState); err != nil {
					log.Error("proxy state rejected", "err", err)
				} else {
					last = st.ModTime()
					if key := listsKey(f.BlocklistFiles); key != lastLists {
						if set, err := loadBlocklists(f.BlocklistFiles); err != nil {
							log.Error("blocklists not loaded; keeping previous", "err", err)
						} else {
							srv.SetBlocklists(set)
							lastLists = key
							log.Info("blocklists loaded", "categories", set.Categories(), "domains", set.Len())
						}
					}
					log.Info("proxy state loaded", "enabled", f.Enabled, "keys", len(f.VerifyKeys),
						"revoked_jtis", len(f.RevokedJTIs), "revoked_subjects", len(f.RevokedSubjects))
				}
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		}
	}
}

type certReloader struct {
	cert, key string
	mu        sync.Mutex
	cur       *tls.Certificate
	mod       time.Time
}

func (c *certReloader) get(*tls.ClientHelloInfo) (*tls.Certificate, error) {
	st, err := os.Stat(c.cert)
	if err != nil {
		return nil, err
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.cur != nil && st.ModTime().Equal(c.mod) {
		return c.cur, nil
	}
	kp, err := tls.LoadX509KeyPair(c.cert, c.key)
	if err != nil {
		if c.cur != nil {
			return c.cur, nil // keep serving the old cert during a partial write
		}
		return nil, err
	}
	c.cur, c.mod = &kp, st.ModTime()
	return c.cur, nil
}

func listsKey(files map[string]string) string {
	parts := make([]string, 0, len(files))
	for c, p := range files {
		parts = append(parts, c+"="+p)
	}
	sort.Strings(parts)
	return strings.Join(parts, ";")
}

func loadBlocklists(files map[string]string) (*blocklist.Set, error) {
	b := blocklist.NewBuilder()
	for cat, path := range files {
		if err := b.AddFile(cat, path); err != nil {
			return nil, err
		}
	}
	return b.Build(), nil
}
