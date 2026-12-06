# Agent API v1 — control plane ↔ node agent

Implemented by: `node/internal/cpclient` (agent side), `node/cmd/ashlab-labcp` (reference server used in tests).
The Laravel control plane (Phase 3) must implement the server side exactly as below.

Base URL: `https://vpn.ashlabtech.ng/api/agent/v1` (nginx requests a client certificate with `ssl_verify_client optional` and forwards the result only on `/api/agent/`; see `deploy/hestia/`). TLS 1.2+. JSON bodies. Types: `node/internal/protocol/types.go`.

## Authentication
| Endpoint | Auth |
|----------|------|
| `POST /enroll` | `Authorization: Bearer <one-time enrollment token>` (no client cert yet). Token: random ≥128-bit, single use, expires ≤ 1 h, bound to a server record in `provisioning` state. |
| everything else | mTLS client certificate issued at enrollment by the **agent CA**; nginx verifies it against the agent CA and forwards it with a shared secret; the control plane identifies the server by the certificate's SHA-256 fingerprint, pinned at enrollment/renewal (CN is informational). Unknown or superseded fingerprints, or requests without the nginx secret → 401. |

The agent CA is separate from any public CA; its key lives in the secrets manager (or KMS) and is only used by the enrollment/renewal job.

## POST /enroll
Request `EnrollRequest {csr_pem, wg_public_key, agent_version, hostname}`. The CSR's key and the WireGuard key are generated on the node; private keys never leave it.

Server must: verify token (constant-time, then delete), verify CSR signature, sign a **client-auth** certificate (P-256, CN = server id for readability, validity 30 days), pin its fingerprint, store `wg_public_key` on the server record.

Response `EnrollResponse {server_id, certificate_pem, client_ca_pem, wireguard: {address, listen_port, mtu?}}`.
`address` is the node's gateway address with prefix (v1: `10.8.0.1/16` on every node).

## GET /state?since=<revision>&wait=<seconds>
Long-poll. If the server's current revision > `since`, respond `200 DesiredState` immediately; otherwise hold up to `wait` seconds (max 60) and respond `204` if nothing changed.

`DesiredState` is always a **full snapshot** (not a delta):
```json
{
  "revision": 42,
  "peers": [{"public_key": "base64", "allowed_ips": ["10.8.0.5/32"]}],
  "proxy": {
    "enabled": true,
    "verify_keys": ["<hex Ed25519 public key>"],
    "revoked_jtis": ["..."],
    "revoked_subjects": [{"sub": "<device id>", "before": 1765000000}],
    "max_conns_per_token": 256
  }
}
```
Rules enforced by the agent (the control plane must respect them or peers are rejected):
- `allowed_ips`: 1–4 host routes (`/32`) inside the node's subnet, not the gateway or network address, unique across peers.
- Revisions only increase; an older revision is ignored.

Revision bump triggers: connection created/closed, device revoked, access code suspended/revoked/expired, proxy key rotation, token/subject revocation.

## POST /heartbeat
Every 30 s. Body `Heartbeat` (see types). Respond `204`. Contains host metrics, applied revision, per-peer cumulative counters
(public key, rx/tx, last handshake) and proxy per-subject cumulative counters with a `boot_id` (reset when the gateway restarts).
It never contains client source IPs, endpoints, destinations or DNS data. The control plane converts counters to deltas,
adds them to `usage_daily` and discards per-peer values.

## POST /certificate/renew
mTLS. Body `{csr_pem}` → `{certificate_pem}`. The agent renews when < 10 days remain.

## Proxy tokens (issued by the user API, verified on nodes)
PASETO **v4.public** (Ed25519), no footer, no implicit assertion. Claims:
`jti` (unique), `sub` (device id), `aud` (server id the token is valid for), `iat`, `nbf` (iat − 30 s), `exp` (≤ iat + 1 h; nodes reject lifetimes > 2 h).
Laravel: `paragonie/paseto` with the same claims. Signing key in the secrets manager; public keys distributed via `proxy.verify_keys`.
The browser sends it as `Proxy-Authorization: Basic base64("token:<paseto>")`.
