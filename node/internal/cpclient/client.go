// Package cpclient is the agent's HTTP client for the control-plane agent API.
package cpclient

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/identity"
	"github.com/ashlabtech/ashlab-vpn/node/internal/protocol"
)

// ErrUnauthorized means the control plane rejected the node's identity.
var ErrUnauthorized = errors.New("control plane rejected node credentials")

// Client talks to <BaseURL>/... (BaseURL ends with /agent/v1).
type Client struct {
	BaseURL string
	HTTP    *http.Client
	Version string
}

// TLSConfig builds a client TLS config. serverCAFile is optional (added to the
// system pool); certs, if non-nil, provides the mTLS client certificate.
func TLSConfig(serverCAFile string, certs *identity.Store) (*tls.Config, error) {
	pool, err := x509.SystemCertPool()
	if err != nil || pool == nil {
		pool = x509.NewCertPool()
	}
	if serverCAFile != "" {
		b, err := os.ReadFile(serverCAFile)
		if err != nil {
			return nil, err
		}
		if !pool.AppendCertsFromPEM(b) {
			return nil, errors.New("server CA file has no certificates")
		}
	}
	cfg := &tls.Config{RootCAs: pool, MinVersion: tls.VersionTLS12}
	if certs != nil {
		cfg.GetClientCertificate = func(*tls.CertificateRequestInfo) (*tls.Certificate, error) {
			return certs.Get()
		}
	}
	return cfg, nil
}

// New returns a client. Long-poll requests use their own timeout.
func New(baseURL, version string, tlsCfg *tls.Config) (*Client, error) {
	u, err := url.Parse(baseURL)
	if err != nil || u.Scheme != "https" {
		return nil, fmt.Errorf("control plane URL must be https: %q", baseURL)
	}
	return &Client{
		BaseURL: strings.TrimRight(baseURL, "/"),
		Version: version,
		HTTP: &http.Client{Transport: &http.Transport{
			TLSClientConfig:     tlsCfg,
			TLSHandshakeTimeout: 10 * time.Second,
			ForceAttemptHTTP2:   true,
			IdleConnTimeout:     90 * time.Second,
		}},
	}, nil
}

func (c *Client) do(ctx context.Context, method, path string, body any, bearer string, out any) (int, error) {
	var rd io.Reader
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return 0, err
		}
		rd = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.BaseURL+path, rd)
	if err != nil {
		return 0, err
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "ashlab-agent/"+c.Version)
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	if bearer != "" {
		req.Header.Set("Authorization", "Bearer "+bearer)
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return 0, err
	}
	defer resp.Body.Close()
	lr := io.LimitReader(resp.Body, 32<<20)
	switch {
	case resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden:
		return resp.StatusCode, ErrUnauthorized
	case resp.StatusCode == http.StatusNoContent || resp.StatusCode == http.StatusNotModified:
		return resp.StatusCode, nil
	case resp.StatusCode >= 300:
		msg, _ := io.ReadAll(io.LimitReader(lr, 512))
		return resp.StatusCode, fmt.Errorf("%s %s: HTTP %d: %s", method, path, resp.StatusCode, strings.TrimSpace(string(msg)))
	}
	if out != nil {
		if err := json.NewDecoder(lr).Decode(out); err != nil {
			return resp.StatusCode, fmt.Errorf("decode %s: %w", path, err)
		}
	}
	return resp.StatusCode, nil
}

// Enroll registers the node using a one-time enrollment token.
func (c *Client) Enroll(ctx context.Context, enrollToken string, req protocol.EnrollRequest) (*protocol.EnrollResponse, error) {
	var out protocol.EnrollResponse
	if _, err := c.do(ctx, http.MethodPost, "/enroll", req, enrollToken, &out); err != nil {
		return nil, err
	}
	if out.ServerID == "" || out.CertificatePEM == "" || out.WireGuard.Address == "" || out.WireGuard.ListenPort == 0 {
		return nil, errors.New("enroll: incomplete response")
	}
	return &out, nil
}

// FetchState long-polls for a revision newer than since. It returns nil when
// nothing changed within wait.
func (c *Client) FetchState(ctx context.Context, since int64, wait time.Duration) (*protocol.DesiredState, error) {
	ctx, cancel := context.WithTimeout(ctx, wait+15*time.Second)
	defer cancel()
	q := url.Values{"since": {strconv.FormatInt(since, 10)}, "wait": {strconv.Itoa(int(wait.Seconds()))}}
	var st protocol.DesiredState
	code, err := c.do(ctx, http.MethodGet, "/state?"+q.Encode(), nil, "", &st)
	if err != nil {
		return nil, err
	}
	if code == http.StatusNoContent || code == http.StatusNotModified {
		return nil, nil
	}
	return &st, nil
}

// Heartbeat posts health and counters.
func (c *Client) Heartbeat(ctx context.Context, hb protocol.Heartbeat) error {
	ctx, cancel := context.WithTimeout(ctx, 15*time.Second)
	defer cancel()
	_, err := c.do(ctx, http.MethodPost, "/heartbeat", hb, "", nil)
	return err
}

// Renew requests a new client certificate for csrPEM.
func (c *Client) Renew(ctx context.Context, csrPEM string) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	var out protocol.RenewResponse
	if _, err := c.do(ctx, http.MethodPost, "/certificate/renew", protocol.RenewRequest{CSRPEM: csrPEM}, "", &out); err != nil {
		return "", err
	}
	return out.CertificatePEM, nil
}

// Download fetches a raw file (e.g. a compiled blocklist) of at most maxBytes.
func (c *Client) Download(ctx context.Context, path string, maxBytes int64) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.BaseURL+path, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "ashlab-agent/"+c.Version)
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		return nil, ErrUnauthorized
	}
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("GET %s: HTTP %d", path, resp.StatusCode)
	}
	b, err := io.ReadAll(io.LimitReader(resp.Body, maxBytes+1))
	if err != nil {
		return nil, err
	}
	if int64(len(b)) > maxBytes {
		return nil, fmt.Errorf("GET %s: larger than %d bytes", path, maxBytes)
	}
	return b, nil
}
