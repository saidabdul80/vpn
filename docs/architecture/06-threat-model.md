# 06 — Security threat model (STRIDE)

## Assets
Access codes & tokens · admin credentials · client WireGuard private keys (on devices) · node WireGuard private keys ·
agent mTLS CA · proxy-token signing key · access-code HMAC pepper · payment & webhook secrets · AWS credentials ·
user ↔ IP association (most privacy-sensitive) · the admin dashboard.

## Trust boundaries
Internet ↔ edge (API) · API ↔ DB/Redis · control plane ↔ nodes (mTLS) · node ↔ internet (exit traffic) ·
client device ↔ node (WireGuard/OpenVPN/TLS proxy) · control plane ↔ payment providers · CI/CD ↔ production.

## Threats and mitigations
| # | STRIDE | Threat | Mitigation |
|---|--------|--------|------------|
| T1 | S | Guessing access codes | ~100-bit random codes (infeasible to guess), per-IP rate limits + backoff, alerting on distributed attempts, identical error for wrong/expired/revoked |
| T1b | S | Access code shared or leaked | Device limit per code, admin sees device list per code, one-click revoke/regenerate (drops all peers), optional expiry |
| T2 | S | Stolen access token reused | Short-lived (15 min) access tokens, rotating refresh tokens with reuse detection → revoke whole family |
| T3 | S | Fake node joins fleet | Agent mTLS certs only issued during provisioning run; CA key offline/KMS; certs bound to server id |
| T4 | I | Database leak exposes access codes | Only HMAC-SHA256 (pepper in secrets manager, not in DB) stored; plain code shown once at creation |
| T5 | T | Tampered agent update | Releases signed (Ed25519); agent verifies before install; staged rollout |
| T4b | T | Forged payment webhook generates a code | Signature check **and** server-side verify call to provider; amount/currency/reference match; idempotency on event id; webhooks rejected for disabled providers |
| T6 | R | Admin denies destructive action | Append-only `audit_logs`, MFA re-prompt for destructive actions |
| T7 | I | Control-plane DB breach links users to IPs | No source IPs stored; connections deleted ≤ 24 h; tunnel IPs only; usage aggregated daily |
| T8 | I | Node seizure/compromise reveals user activity | No logs on node (journald volatile, no conntrack logging, Unbound `log-queries: no`); node only knows public keys + tunnel IPs; full-disk encryption where provider supports it |
| T9 | I | DNS / IPv6 / WebRTC leaks | Forced tunnel DNS, IPv6 blackholed in AllowedIPs (`::/0`) and firewall, kill switch; extension sets WebRTC policy |
| T10 | I | SSRF from tunnel to cloud metadata / internal nets | nftables drops tunnel → 169.254.169.254, RFC1918 (except node DNS), management interface |
| T11 | I | Secrets in repo/clients | Secrets in AWS Secrets Manager / SSM; gitleaks in CI; extension contains no credentials; proxy tokens short-lived |
| T12 | D | DDoS on API | Cloudflare/CloudFront + WAF, rate limiting, autoscaling path |
| T13 | D | DDoS on VPN node | Provider-level protection (AWS Shield Standard), WireGuard is silent to unauthenticated packets, node replacement with new IP |
| T14 | E | Code holder abuses VPN (spam, attacks) → IP blacklisted | Block egress tcp/25, abuse-handling process, per-device rate limits, ToS; code suspension without traffic logging |
| T15 | E | Admin account takeover | WebAuthn/TOTP mandatory, separate admin domain, optional IP allow-list, RBAC least privilege |
| T16 | E | Vulnerable dependencies | Dependabot/Renovate, `composer audit`, `govulncheck`, `cargo audit`, `npm audit`, SBOM per release |
| T17 | I | Extension token theft by malicious page | Tokens only in extension storage (not page-accessible), minimal host permissions, strict CSP, no remote code (MV3) |
| T18 | T | Malicious proxy use as open relay | Token required; per-token concurrency/bandwidth limits; block private ranges and SMTP |

## Cryptography (established libraries only)
WireGuard (Noise IK, Curve25519, ChaCha20-Poly1305) · OpenVPN with TLS 1.3 + `tls-crypt-v2`, AES-256-GCM ·
TLS 1.2/1.3 for all HTTPS · Argon2id admin password hashing · HMAC-SHA256 access-code hashing · Laravel encrypter (AES-256-GCM) for at-rest fields ·
Ed25519 for proxy tokens and release signing. No custom crypto.

## Residual risks (documented, not hidden)
- AWS can be compelled to provide network metadata about node traffic.
- A no-logs claim is unverified until an independent audit (spec §4).
- Browser extension protects browser traffic only.
