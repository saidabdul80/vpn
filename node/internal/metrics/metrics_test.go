package metrics

import (
	"os"
	"path/filepath"
	"testing"
)

func write(t *testing.T, dir, name, s string) {
	t.Helper()
	if err := os.WriteFile(filepath.Join(dir, name), []byte(s), 0o644); err != nil {
		t.Fatal(err)
	}
}

func TestSampler(t *testing.T) {
	d := t.TempDir()
	write(t, d, "meminfo", "MemTotal:       1000 kB\nMemFree:         100 kB\nMemAvailable:    250 kB\n")
	write(t, d, "loadavg", "0.42 0.30 0.20 1/100 1234\n")
	write(t, d, "uptime", "3600.55 7000.00\n")
	write(t, d, "stat", "cpu  100 0 100 800 0 0 0 0 0 0\ncpu0 1 1 1 1\n")
	s := &Sampler{ProcDir: d}
	if _, err := s.Read(); err != nil {
		t.Fatal(err)
	}
	// +100 busy, +100 idle → 50%
	write(t, d, "stat", "cpu  150 0 150 900 0 0 0 0 0 0\n")
	snap, err := s.Read()
	if err != nil {
		t.Fatal(err)
	}
	if snap.CPUPercent != 50 || snap.MemoryPercent != 75 || snap.Load1 != 0.42 || snap.UptimeSeconds != 3600 {
		t.Fatalf("%+v", snap)
	}
}
