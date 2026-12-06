// Package metrics reads basic host health from /proc.
package metrics

import (
	"bufio"
	"context"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"time"
)

// Sampler computes CPU utilisation between successive calls.
type Sampler struct {
	ProcDir         string
	lastIdle, lastT uint64
}

// Snapshot is one host reading.
type Snapshot struct {
	CPUPercent    float64
	MemoryPercent float64
	Load1         float64
	UptimeSeconds int64
}

// Read takes a snapshot. The first CPU value is the average since boot.
func (s *Sampler) Read() (Snapshot, error) {
	dir := s.ProcDir
	if dir == "" {
		dir = "/proc"
	}
	var snap Snapshot
	idle, total, err := readCPU(dir + "/stat")
	if err != nil {
		return snap, err
	}
	dIdle, dTotal := idle-s.lastIdle, total-s.lastT
	if dTotal > 0 {
		snap.CPUPercent = round1(100 * float64(dTotal-dIdle) / float64(dTotal))
	}
	s.lastIdle, s.lastT = idle, total

	if mt, ma, err := readMem(dir + "/meminfo"); err == nil && mt > 0 {
		snap.MemoryPercent = round1(100 * float64(mt-ma) / float64(mt))
	}
	if b, err := os.ReadFile(dir + "/loadavg"); err == nil {
		if f := strings.Fields(string(b)); len(f) > 0 {
			snap.Load1, _ = strconv.ParseFloat(f[0], 64)
		}
	}
	if b, err := os.ReadFile(dir + "/uptime"); err == nil {
		if f := strings.Fields(string(b)); len(f) > 0 {
			u, _ := strconv.ParseFloat(f[0], 64)
			snap.UptimeSeconds = int64(u)
		}
	}
	return snap, nil
}

func readCPU(path string) (idle, total uint64, err error) {
	f, err := os.Open(path)
	if err != nil {
		return 0, 0, err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		fields := strings.Fields(sc.Text())
		if len(fields) < 5 || fields[0] != "cpu" {
			continue
		}
		for i, v := range fields[1:] {
			n, _ := strconv.ParseUint(v, 10, 64)
			if i >= 8 { // guest columns are already included in user/nice
				break
			}
			total += n
			if i == 3 || i == 4 { // idle + iowait
				idle += n
			}
		}
		return idle, total, nil
	}
	return 0, 0, sc.Err()
}

func readMem(path string) (total, avail uint64, err error) {
	f, err := os.Open(path)
	if err != nil {
		return 0, 0, err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		fields := strings.Fields(sc.Text())
		if len(fields) < 2 {
			continue
		}
		n, _ := strconv.ParseUint(fields[1], 10, 64)
		switch fields[0] {
		case "MemTotal:":
			total = n
		case "MemAvailable:":
			avail = n
		}
	}
	return total, avail, sc.Err()
}

// ServiceStates asks systemd for each unit's ActiveState.
func ServiceStates(units []string) map[string]string {
	out := map[string]string{}
	for _, u := range units {
		ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
		b, _ := exec.CommandContext(ctx, "systemctl", "is-active", u).Output()
		cancel()
		st := strings.TrimSpace(string(b))
		if st == "" {
			st = "unknown"
		}
		out[u] = st
	}
	return out
}

func round1(f float64) float64 { return float64(int64(f*10+0.5)) / 10 }
