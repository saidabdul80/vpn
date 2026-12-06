# 04 — API specification (v1 outline)

Base URL `https://api.vpn.ashlabtech.ng/api/v1`. JSON only. Errors follow RFC 9457 (`application/problem+json`).
Auth: `Authorization: Bearer <sanctum token>` unless marked public. Full OpenAPI 3.1 document is produced in Phase 3.

## Rate limits (Redis-backed, per IP + per account)
| Group | Limit |
|-------|-------|
| `auth/code` | 5/min and 20/day per IP, exponential backoff; alert on distributed guessing |
| User API | 120/min per token |
| `checkout`, `codes/recover` | 10/hour per IP |
| Webhooks | Signature check + provider IP allow-list; no rate limit |
| `proxy-tokens`, `connections` | 30/min per device |
| Agent API | per-node mTLS identity, 10 req/s |

## User endpoints
| Method & path | Purpose |
|---------------|---------|
| POST `/auth/code` (public) | `{code, device_name, platform, wg_public_key?}` → access + refresh tokens and the device record. Same error for wrong/revoked/expired code. |
| POST `/auth/refresh` (public, refresh token) | Rotate access + refresh tokens (reuse detection revokes family); fails once the code is revoked/expired |
| POST `/auth/logout` | Revoke current tokens and remove this device's peers |
| GET `/me` | Code status: label, expiry, device limit, devices in use (never returns the code itself) |
| GET `/devices` · POST `/devices` · PATCH/DELETE `/devices/{id}` | Register (with WG public key), rename, revoke; enforces the code's device limit |
| GET `/locations` | Countries → cities → availability, load bucket, feature flags (only verified servers) |
| GET `/servers/recommended?country=&city=&feature=` | Ranked list for auto-select |
| GET `/servers/{id}/probe` | Endpoints for client-side latency probes |
| POST `/connections` | `{device_id, server_id, protocol, double_vpn_route_id?}` → tunnel config (server pubkey, endpoint, address, DNS, allowed IPs) |
| DELETE `/connections/{id}` | Disconnect (frees IP, removes peer) |
| POST `/proxy-tokens` | Extension: `{server_id}` → `{token, host, port, expires_at}` |
| GET `/ip` | Echo caller's public IP + geo (used for exit-IP verification) |
| GET `/settings` · PATCH `/settings` | Threat Protection categories, kill-switch preference (synced) |
| GET `/billing/config` (public) | `{enabled, providers, currencies}` — apps hide all purchase UI when disabled |
| GET `/plans` (public) | Public plans + prices (404 when billing is disabled) |
| POST `/checkout` (public) | `{plan_price_id, provider, email, access_code?}` → provider checkout URL/reference (new code, or renew an existing one) |
| GET `/checkout/{reference}` (public) | Polls result; after server-side verification returns the access code **once** |
| POST `/codes/recover` (public) | `{email}` → emails codes for active subscriptions under that email (same response whether found or not) |
| GET `/subscription` · POST `/subscription/cancel` | For the logged-in code, if it is a purchased code |
| GET `/payments` · GET `/invoices/{id}/pdf` | Payment history and invoices for the logged-in code |
| GET/POST `/support/tickets`, POST `/support/tickets/{id}/messages` | Support |
| GET `/usage` | Own daily usage totals |

## Webhooks (accepted only for enabled providers)
| POST `/webhooks/paystack` | Verify `x-paystack-signature` (HMAC-SHA512 of raw body), store event idempotently, queue job that calls Paystack *Verify Transaction* before changing state |
| POST `/webhooks/stripe` | Verify `Stripe-Signature` with tolerance window, idempotent; fetch the object from Stripe API before acting |

## Agent API (mTLS, `https://agent.vpn.ashlabtech.ng/agent/v1`)
| GET `/state?since=<rev>` | Long-poll: full snapshot `{revision, peers, proxy}` — see [agent-protocol.md](../agent-protocol.md) |
| POST `/heartbeat` | Health + aggregate metrics + per-peer byte counters |
| POST `/checks` | Results of on-node self-tests |

## Admin API (`/admin/v1`, session + MFA + role permissions)
- `GET /stats/overview` (active codes, connected devices, servers online/offline, bandwidth)
- `GET /stats/geo` (country-level aggregates only, k-anonymity threshold ≥ 10)
- `GET|POST /servers`, `POST /servers/{id}/{verify|maintenance|enable|disable|update|reboot|decommission}`
- `GET /servers/{id}/metrics?range=`
- `GET /access-codes`, `POST /access-codes` (`{label, device_limit, expires_at?, count?}` → plain code(s) returned **once**; bulk create supported)
- `PATCH /access-codes/{id}` (label, limit, expiry), `POST /access-codes/{id}/{suspend|unsuspend|revoke|regenerate}`
- `GET /access-codes/{id}/devices`, `DELETE /access-codes/{id}/devices/{device}`
- `POST /access-codes/{id}/{comp|extend|change-plan}` (make free, extend expiry, move plan)
- `GET|PATCH /settings/billing` (on/off, providers, trial days, grace period, default currency)
- `GET|POST|PATCH /plans`, `POST /plans/{id}/{activate|deactivate}`, `GET|POST|PATCH /plans/{id}/prices`
- `GET /subscriptions`, `GET /payments`, `POST /payments/{id}/reverify`, `POST /payments/{id}/refund`
- `GET /stats/revenue` (only meaningful when billing is on)
- `GET /security-events`, `PATCH /security-events/{id}`
- `GET /audit-logs`
- `GET|POST /dedicated-ips`, `POST /dedicated-ips/{id}/{assign|release}`
- `GET|POST /double-vpn-routes`, `GET|PATCH /blocklists`
Every admin mutation writes `audit_logs`.
