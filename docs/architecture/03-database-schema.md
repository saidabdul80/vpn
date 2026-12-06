# 03 — Database schema (PostgreSQL)

Conventions: `id` = `uuid` (v7) primary keys; `created_at/updated_at` on all tables; money in minor units
(`bigint`) with ISO currency; soft deletes only where noted. Encrypted columns use Laravel's encrypter
(AES-256-GCM via `APP_KEY`, key held in secrets manager, rotated with `APP_PREVIOUS_KEYS`).

## Access codes (users log in with a code only — no email, password or payment)
```
access_codes       id, label (admin note, e.g. "Ade – phone+laptop"), code_hash (unique; HMAC-SHA256 with
                   server-side pepper), code_hint (last 4 chars, for admin display), device_limit (default 5),
                   features jsonb (double_vpn, dedicated_ip …), status(active|suspended|revoked|expired),
                   source(admin|purchase), plan_id (nullable), is_complimentary bool,
                   expires_at (nullable = never), created_by (admin_user_id, null for purchases), last_used_at, revoked_at
access_code_attempts id, ip_hash, succeeded, created_at              -- brute-force tracking, retained 30 days
personal_access_tokens (Sanctum, tokenable = access_code) + device_id, expires_at
refresh_tokens     id, access_code_id, device_id, token_hash, expires_at, revoked_at
```
- Codes are 20 random characters from an unambiguous alphabet (≈100 bits), shown as `XXXXX-XXXXX-XXXXX-XXXXX`.
  The plain code is shown **once** when an admin creates it; only the HMAC is stored, so a database leak does not reveal codes.
- Revoking or suspending a code immediately removes all of its devices' peers and proxy tokens.

## Billing (optional — active only when the admin switches it on)
```
settings           key (pk), value jsonb      -- billing.enabled, billing.providers[], trial.days, defaults …
                                              -- changes written to audit_logs
plans              id, code, name, description, duration_days, device_limit, features jsonb,
                   trial_days, is_public (shown on checkout), sort_order, active
plan_prices        id, plan_id, currency(NGN|USD|…), amount_minor, provider_price_ref (Stripe price / Paystack plan code)
subscriptions      id, access_code_id, plan_id, buyer_email (for receipts & code recovery only),
                   status(trialing|active|past_due|cancelled|expired), current_period_start, current_period_end,
                   cancel_at_period_end, auto_renew, provider(paystack|stripe), provider_subscription_ref
payments           id, subscription_id, provider, provider_reference (unique per provider),
                   amount_minor, currency, status(pending|verified|failed|refunded), verified_at,
                   raw_verification jsonb (provider's verify-API response; card data never stored)
webhook_events     id, provider, event_id (unique), type, signature_valid, payload jsonb, processed_at, error
invoices           id, subscription_id, payment_id, number (unique, sequential), pdf_path, issued_at
```
Rules:
- A subscription becomes `active` (and its code is generated or extended) **only** from a job that called the
  provider's verify endpoint and got a matching amount, currency and reference — never from the webhook body alone.
- `access_codes.expires_at` follows `subscriptions.current_period_end` + a grace period set by the admin.
- `is_complimentary = true` codes are never billed or expired by billing jobs.

## Administrators (separate from code users)
```
admin_users        id, email (citext unique), password_hash (Argon2id), name, status, last_login_at
mfa_credentials    id, admin_user_id, type(totp|webauthn), secret_encrypted, label, last_used_at
recovery_codes     id, admin_user_id, code_hash, used_at
roles/permissions  (spatie/laravel-permission tables, admin guard only)
```

## Devices & connections
```
devices            id, access_code_id, name, platform(android|ios|windows|macos|linux|chrome), app_version,
                   wg_public_key (unique, null for chrome), status(active|revoked), last_seen_at, revoked_at
connections        id, device_id, server_id, protocol(wireguard|openvpn|proxy), tunnel_ipv4 (inet),
                   status(pending|active|closed), created_at, closed_at
                   -- active rows only; closed rows deleted after 24 h (no history kept)
proxy_tokens       jti, device_id, server_id, expires_at, revoked_at      -- deleted after expiry
dedicated_ips      id, server_id, ipv4 (inet), assigned_access_code_id, assigned_at, released_at
```
No column stores a client WireGuard **private** key. If a "download config for the official WireGuard app"
feature is offered, the keypair is generated in the browser (WebCrypto X25519) and only the public key is uploaded.

## Fleet
```
countries          code (pk), name, flag
cities             id, country_code, name, lat, lng
servers            id, hostname, city_id, provider(lightsail|ec2|…), provider_region, provider_ref,
                   ipv4 (inet), ipv6, status(provisioning|verifying|active|degraded|maintenance|disabled|decommissioned),
                   wg_public_key, wg_port, wg_subnet (cidr), openvpn_enabled, proxy_enabled,
                   capacity_peers, features jsonb (streaming, double_vpn, dedicated), desired_state_revision,
                   agent_version, last_heartbeat_at
server_secrets     server_id, kind(wg_private_key|agent_cert|ovpn_ca …), ciphertext, key_version
                   -- only if escrow is needed for rebuilds; default: private key generated on node, never leaves it
server_metrics_1m  server_id, ts, cpu_pct, mem_pct, load1, peers, rx_bytes, tx_bytes   -- 48 h, then rolled up
server_metrics_1h  server_id, ts, avg/max of above                                    -- 13 months
server_checks      id, server_id, type(verification|streaming|latency), service, result, details jsonb, ran_at
double_vpn_routes  id, entry_server_id, exit_server_id, active
provisioning_runs  id, server_id, action(create|configure|update|destroy), status, terraform_plan_hash,
                   log_excerpt, started_by (admin_user_id), started_at, finished_at
```

## Bandwidth accounting (privacy-preserving)
```
usage_daily        access_code_id, date, rx_bytes, tx_bytes   -- per code per day, no server/destination; 90 days
```
Agent reports per-peer counters; API aggregates into `usage_daily` and discards per-peer values.

## Security, audit, support, notifications
```
audit_logs         id, actor_admin_id, actor_role, action, subject_type, subject_id, ip_hash, metadata jsonb, created_at
                   -- admin/security actions only, append-only (DB trigger blocks UPDATE/DELETE), 1 year
security_events    id, type(brute_force|token_reuse|node_tamper|…), severity, access_code_id?, server_id?, details, resolved_at
support_tickets    id, access_code_id, subject, status, priority, assigned_to
support_messages   id, ticket_id, author_id, body, attachments jsonb
notifications      (Laravel default table)
blocklists         id, name, category(malware|phishing|ads|trackers), source_url, version, entry_count, updated_at
```

## Retention summary (published in the privacy policy)
| Data | Retention |
|------|-----------|
| Active connection row (device ↔ server ↔ tunnel IP) | While connected; deleted ≤ 24 h after disconnect |
| Daily usage totals | 90 days |
| Code login attempts (hashed IP) | 30 days |
| Admin audit log | 1 year |
| Payments/invoices (if billing on) | As required by tax law (typically 6–7 years) |
| Buyer email | While the subscription exists + 1 year |
| Browsing, DNS queries, source IP of connections, traffic content | **Never collected** |
