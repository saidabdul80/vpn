// Package token verifies (and, for the control plane and tests, issues)
// short-lived browser proxy tokens. Tokens are PASETO v4.public (Ed25519)
// with claims: jti, sub (device id), aud (server id), iat, nbf, exp, and the
// optional Phase 7 claims:
//
//	tp  string    Threat Protection categories to block, comma-separated ("malware,ads");
//	              a string because the PHP issuer encodes every array as a JSON object
//	nx  {h,p,t}   Double VPN: forward everything to proxy h:p with token t
//	rl  bool      relay token: only valid from an entry node (see ProxyState.RelaySources)
package token

import (
	"errors"
	"fmt"
	"regexp"
	"strings"
	"time"

	"aidanwoods.dev/go-paseto"
)

// MaxLifetime bounds exp-iat so a leaked signing key cannot mint long-lived tokens
// that outlast a key rotation by much.
const MaxLifetime = 2 * time.Hour

// ErrInvalid is returned for every verification failure; callers must not
// reveal the reason to clients.
var ErrInvalid = errors.New("invalid proxy token")

// Claims is the verified content of a token.
type Claims struct {
	JTI       string
	Subject   string
	Audience  string
	IssuedAt  time.Time
	ExpiresAt time.Time
	// ThreatProtection lists blocklist categories to enforce (empty = off).
	ThreatProtection []string
	// Next is set for Double VPN entry tokens: traffic is relayed through this proxy.
	Next *Hop
	// Relay marks a token an entry node presents to the exit node.
	Relay bool
}

// Hop is the next proxy in a Double VPN chain.
type Hop struct {
	Host  string `json:"h"`
	Port  int    `json:"p"`
	Token string `json:"t"`
}

var (
	categoryRe = regexp.MustCompile(`^[a-z][a-z0-9_]{0,31}$`)
	hostRe     = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
)

// Verifier checks tokens against a set of public keys for one server.
type Verifier struct {
	serverID string
	keys     []paseto.V4AsymmetricPublicKey
	now      func() time.Time
}

// NewVerifier builds a verifier. keysHex are hex-encoded Ed25519 public keys.
func NewVerifier(serverID string, keysHex []string) (*Verifier, error) {
	if serverID == "" {
		return nil, errors.New("server id required")
	}
	v := &Verifier{serverID: serverID, now: time.Now}
	for _, h := range keysHex {
		k, err := paseto.NewV4AsymmetricPublicKeyFromHex(h)
		if err != nil {
			return nil, fmt.Errorf("verify key: %w", err)
		}
		v.keys = append(v.keys, k)
	}
	return v, nil
}

// Verify returns the claims of a valid token for this server.
func (v *Verifier) Verify(raw string) (Claims, error) {
	if len(raw) == 0 || len(raw) > 4096 {
		return Claims{}, ErrInvalid
	}
	now := v.now()
	p := paseto.NewParserWithoutExpiryCheck()
	p.SetRules([]paseto.Rule{paseto.ValidAt(now), paseto.ForAudience(v.serverID)})
	for _, k := range v.keys {
		t, err := p.ParseV4Public(k, raw, nil)
		if err != nil {
			continue
		}
		c, err := claimsOf(t)
		if err != nil {
			return Claims{}, ErrInvalid
		}
		if c.ExpiresAt.Sub(c.IssuedAt) > MaxLifetime {
			return Claims{}, ErrInvalid
		}
		return c, nil
	}
	return Claims{}, ErrInvalid
}

func claimsOf(t *paseto.Token) (Claims, error) {
	var c Claims
	var err error
	if c.JTI, err = t.GetJti(); err != nil || c.JTI == "" {
		return c, ErrInvalid
	}
	if c.Subject, err = t.GetSubject(); err != nil || c.Subject == "" {
		return c, ErrInvalid
	}
	if c.Audience, err = t.GetAudience(); err != nil {
		return c, ErrInvalid
	}
	if c.IssuedAt, err = t.GetIssuedAt(); err != nil {
		return c, ErrInvalid
	}
	if c.ExpiresAt, err = t.GetExpiration(); err != nil {
		return c, ErrInvalid
	}
	// Optional claims: absent is fine, present-but-malformed rejects the token.
	if _, ok := t.Claims()["tp"]; ok {
		raw, err := t.GetString("tp")
		if err != nil {
			return c, ErrInvalid
		}
		if raw != "" {
			c.ThreatProtection = strings.Split(raw, ",")
		}
		if len(c.ThreatProtection) > 16 {
			return c, ErrInvalid
		}
		for _, cat := range c.ThreatProtection {
			if !categoryRe.MatchString(cat) {
				return c, ErrInvalid
			}
		}
	}
	if _, ok := t.Claims()["nx"]; ok {
		var h Hop
		if err := t.Get("nx", &h); err != nil || !hostRe.MatchString(h.Host) || h.Port < 1 || h.Port > 65535 || h.Token == "" {
			return c, ErrInvalid
		}
		c.Next = &h
	}
	if _, ok := t.Claims()["rl"]; ok {
		if err := t.Get("rl", &c.Relay); err != nil {
			return c, ErrInvalid
		}
	}
	if c.Relay && c.Next != nil {
		return c, ErrInvalid // relays are never chained further
	}
	return c, nil
}

// Issue signs a token. Used by the lab control plane and tests; the production
// issuer is the Laravel API (paragonie/paseto), which must produce identical claims.
func Issue(secretKeyHex, jti, subject, serverID string, issuedAt time.Time, ttl time.Duration) (string, error) {
	return IssueWith(secretKeyHex, jti, subject, serverID, issuedAt, ttl, Options{})
}

// Options are the optional claims of IssueWith.
type Options struct {
	ThreatProtection []string
	Next             *Hop
	Relay            bool
}

// IssueWith signs a token with optional Phase 7 claims.
func IssueWith(secretKeyHex, jti, subject, serverID string, issuedAt time.Time, ttl time.Duration, o Options) (string, error) {
	sk, err := paseto.NewV4AsymmetricSecretKeyFromHex(secretKeyHex)
	if err != nil {
		return "", err
	}
	t := paseto.NewToken()
	t.SetJti(jti)
	t.SetSubject(subject)
	t.SetAudience(serverID)
	t.SetIssuedAt(issuedAt)
	t.SetNotBefore(issuedAt.Add(-30 * time.Second))
	t.SetExpiration(issuedAt.Add(ttl))
	if len(o.ThreatProtection) > 0 {
		t.SetString("tp", strings.Join(o.ThreatProtection, ","))
	}
	if o.Next != nil {
		if err := t.Set("nx", o.Next); err != nil {
			return "", err
		}
	}
	if o.Relay {
		if err := t.Set("rl", true); err != nil {
			return "", err
		}
	}
	return t.V4Sign(sk, nil), nil
}

// NewKeyPair returns hex-encoded (secret, public) keys.
func NewKeyPair() (secretHex, publicHex string) {
	sk := paseto.NewV4AsymmetricSecretKey()
	return sk.ExportHex(), sk.Public().ExportHex()
}
