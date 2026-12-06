// Command ashlab-agent runs on every Ashlab VPN node.
//
//	ashlab-agent enroll --config /etc/ashlab/agent.json --token-file /root/enroll-token
//	ashlab-agent run    --config /etc/ashlab/agent.json
//	ashlab-agent pubkey --config /etc/ashlab/agent.json
//	ashlab-agent version
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/agent"
	"github.com/ashlabtech/ashlab-vpn/node/internal/wg"
)

// version is set at build time with -ldflags "-X main.version=...".
var version = "dev"

func main() {
	log := slog.New(slog.NewJSONHandler(os.Stdout, nil))
	if len(os.Args) < 2 {
		usage()
	}
	cmd, args := os.Args[1], os.Args[2:]
	var err error
	switch cmd {
	case "enroll":
		err = enroll(args, log)
	case "run":
		err = run(args, log)
	case "pubkey":
		err = pubkey(args)
	case "version":
		fmt.Println(version)
	default:
		usage()
	}
	if err != nil {
		log.Error(cmd+" failed", "err", err)
		os.Exit(1)
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, "usage: ashlab-agent enroll|run|pubkey|version [--config path]")
	os.Exit(2)
}

func enroll(args []string, log *slog.Logger) error {
	fs := flag.NewFlagSet("enroll", flag.ExitOnError)
	cfgPath := fs.String("config", "/etc/ashlab/agent.json", "config file")
	tokenFile := fs.String("token-file", "", "file holding the one-time enrollment token (deleted after success)")
	force := fs.Bool("force", false, "re-enroll an already enrolled node")
	_ = fs.Parse(args)
	if *tokenFile == "" {
		return errors.New("--token-file is required (tokens are not accepted on the command line)")
	}
	b, err := os.ReadFile(*tokenFile)
	if err != nil {
		return err
	}
	cfg, err := agent.LoadConfig(*cfgPath)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	if _, err := agent.Enroll(ctx, cfg, version, strings.TrimSpace(string(b)), *force, log); err != nil {
		return err
	}
	return os.Remove(*tokenFile)
}

func run(args []string, log *slog.Logger) error {
	fs := flag.NewFlagSet("run", flag.ExitOnError)
	cfgPath := fs.String("config", "/etc/ashlab/agent.json", "config file")
	_ = fs.Parse(args)
	cfg, err := agent.LoadConfig(*cfgPath)
	if err != nil {
		return err
	}
	wc, err := wg.OpenClient()
	if err != nil {
		return err
	}
	defer wc.Close()
	a, err := agent.New(cfg, version, log, wc)
	if err != nil {
		return err
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()
	log.Info("ashlab-agent starting", "version", version)
	return a.Run(ctx)
}

func pubkey(args []string) error {
	fs := flag.NewFlagSet("pubkey", flag.ExitOnError)
	cfgPath := fs.String("config", "/etc/ashlab/agent.json", "config file")
	_ = fs.Parse(args)
	cfg, err := agent.LoadConfig(*cfgPath)
	if err != nil {
		return err
	}
	k, err := wg.LoadOrCreateKey(filepath.Join(cfg.DataDir, agent.FileWGKey))
	if err != nil {
		return err
	}
	fmt.Println(k.PublicKey().String())
	return nil
}
