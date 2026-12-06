// Package identity manages the agent's mTLS key pair and certificate.
// The private key is generated on the node and never leaves it.
package identity

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"sync"
	"time"

	"github.com/ashlabtech/ashlab-vpn/node/internal/fsutil"
)

// LoadOrCreateKey loads a PEM EC private key or creates one (0600).
func LoadOrCreateKey(path string) (*ecdsa.PrivateKey, error) {
	b, err := os.ReadFile(path)
	if err == nil {
		blk, _ := pem.Decode(b)
		if blk == nil {
			return nil, errors.New("agent key: not PEM")
		}
		return x509.ParseECPrivateKey(blk.Bytes)
	}
	if !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	k, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return nil, err
	}
	der, err := x509.MarshalECPrivateKey(k)
	if err != nil {
		return nil, err
	}
	if err := fsutil.WriteAtomic(path, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: der}), 0o600); err != nil {
		return nil, err
	}
	return k, nil
}

// CSR returns a PEM certificate signing request. The control plane decides
// the certificate subject; commonName is informational.
func CSR(k *ecdsa.PrivateKey, commonName string) (string, error) {
	der, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{
		Subject: pkix.Name{CommonName: commonName},
	}, k)
	if err != nil {
		return "", err
	}
	return string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE REQUEST", Bytes: der})), nil
}

// ParseCertPEM returns the first certificate in a PEM blob.
func ParseCertPEM(p []byte) (*x509.Certificate, error) {
	blk, _ := pem.Decode(p)
	if blk == nil || blk.Type != "CERTIFICATE" {
		return nil, errors.New("not a PEM certificate")
	}
	return x509.ParseCertificate(blk.Bytes)
}

// CheckCertMatchesKey verifies the certificate is for this key.
func CheckCertMatchesKey(certPEM []byte, k *ecdsa.PrivateKey) error {
	c, err := ParseCertPEM(certPEM)
	if err != nil {
		return err
	}
	pub, ok := c.PublicKey.(*ecdsa.PublicKey)
	if !ok || !pub.Equal(&k.PublicKey) {
		return errors.New("certificate does not match agent key")
	}
	return nil
}

// Store serves the current client certificate and reloads it after renewal.
type Store struct {
	CertPath, KeyPath string
	mu                sync.Mutex
	cert              *tls.Certificate
	mod               time.Time
}

// Get returns the current certificate, reloading if the file changed.
func (s *Store) Get() (*tls.Certificate, error) {
	st, err := os.Stat(s.CertPath)
	if err != nil {
		return nil, err
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.cert != nil && st.ModTime().Equal(s.mod) {
		return s.cert, nil
	}
	c, err := tls.LoadX509KeyPair(s.CertPath, s.KeyPath)
	if err != nil {
		return nil, fmt.Errorf("load client cert: %w", err)
	}
	if c.Leaf == nil && len(c.Certificate) > 0 {
		c.Leaf, _ = x509.ParseCertificate(c.Certificate[0])
	}
	s.cert, s.mod = &c, st.ModTime()
	return s.cert, nil
}

// NotAfter returns the certificate expiry (zero if unavailable).
func (s *Store) NotAfter() time.Time {
	c, err := s.Get()
	if err != nil || c.Leaf == nil {
		return time.Time{}
	}
	return c.Leaf.NotAfter
}
