package agent

import (
	"crypto/sha256"
	"encoding/hex"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"

	"github.com/ashlabtech/ashlab-vpn/node/internal/cpclient"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
)

func TestSyncBlocklists(t *testing.T) {
	content := map[string][]byte{"malware": []byte("evil.test\n"), "ads": []byte("ads.test\n")}
	ver := func(b []byte) string { s := sha256.Sum256(b); return hex.EncodeToString(s[:]) }
	fail := false
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		cat := filepath.Base(r.URL.Path)
		if fail || content[cat] == nil {
			http.Error(w, "nope", 500)
			return
		}
		_, _ = w.Write(content[cat])
	}))
	defer srv.Close()
	cl, err := cpclient.New(srv.URL, "test", srv.Client().Transport.(*http.Transport).TLSClientConfig)
	if err != nil {
		t.Fatal(err)
	}
	dir := t.TempDir()
	a := &Agent{cfg: &Config{BlocklistDir: dir}, client: cl, log: slog.New(slog.NewTextHandler(io.Discard, nil))}

	v1 := ver(content["malware"])
	files := a.syncBlocklists([]protocol.Blocklist{{Category: "malware", Version: v1}, {Category: "ads", Version: ver(content["ads"])}})
	if len(files) != 2 || a.blPending {
		t.Fatalf("files=%v pending=%v", files, a.blPending)
	}

	// A wrong checksum is refused and the previous file is kept.
	content["malware"] = []byte("evil.test\nworse.test\n")
	bad := ver([]byte("something else"))
	files = a.syncBlocklists([]protocol.Blocklist{{Category: "malware", Version: bad}})
	if files["malware"] != filepath.Join(dir, "malware-"+v1+".txt") || !a.blPending {
		t.Fatalf("fallback not used: %v pending=%v", files, a.blPending)
	}

	// New good version: downloaded, old files cleaned up.
	v2 := ver(content["malware"])
	files = a.syncBlocklists([]protocol.Blocklist{{Category: "malware", Version: v2}})
	if files["malware"] != filepath.Join(dir, "malware-"+v2+".txt") || a.blPending {
		t.Fatalf("files=%v", files)
	}
	left, _ := filepath.Glob(filepath.Join(dir, "*.txt"))
	if len(left) != 1 {
		t.Fatalf("stale files kept: %v", left)
	}
	if _, err := os.Stat(files["malware"]); err != nil {
		t.Fatal(err)
	}

	// Malformed entries from the control plane are ignored.
	if f := a.syncBlocklists([]protocol.Blocklist{{Category: "../etc", Version: v2}}); len(f) != 0 {
		t.Fatalf("malformed accepted: %v", f)
	}
}
