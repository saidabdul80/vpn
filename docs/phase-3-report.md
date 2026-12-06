# Phase 3 report — Laravel control plane

Date: 2026-12-06. Status: **built, tested and deployed** at `https://vpn.ashlabtech.ng` (HestiaCP on this server, user `ashlabtech`, MariaDB + Redis).

## Built (`backend/`)

| Area | What it does |
|------|--------------|
| User API `/api/v1` | Access-code login (`POST auth/code`), device limits, rotating refresh tokens with reuse detection, logout, devices, locations, recommended servers, WireGuard connections (address allocation, config), proxy tokens for the Chrome extension, usage, `ip`. |
| Agent API `/api/agent/v1` | One-time enrollment token → CSR signed by a private agent CA; nginx verifies the client certificate and forwards it with a secret; Laravel pins the certificate fingerprint. Long-poll desired state, heartbeats (health, metrics, usage accounting, idle connections), certificate renewal. |
| Admin API `/api/admin/v1` | Password + TOTP login (8 single-use recovery codes; admins without MFA can only enrol MFA), roles `super_admin`/`ops`/`support`, access-code management (create/bulk, edit, suspend, revoke, regenerate, devices), server management (register + enrollment token, verify/enable/maintenance/disable/decommission, metrics), overview, audit log (append-only via DB triggers), security events. |
| Commands | `ashlab:admin`, `ashlab:code`, `ashlab:server`, `ashlab:agent-ca`, `ashlab:proxy-key`, `ashlab:maintain` (every minute: expiry, stale servers, retention). |
| Deploy | `deploy/hestia/setup.sh` (one-time, idempotent) and `deploy/hestia/deploy.sh` (updates). |

## Tested

- **31 feature tests, 190 assertions** on MariaDB (`php artisan test`): code login and normalisation, codes never stored in plain text, rate limiting, device limit, suspended/expired codes, refresh rotation and reuse, cross-code isolation, connection allocation and moves, address reuse, revocation removes peers, unavailable servers hidden, enrollment single-use, client-auth certificate, forged agent headers/unknown certificates rejected, heartbeat usage accounting, certificate rotation, admin TOTP and recovery codes, role limits, servers cannot go live before reporting in, audit log immutability, scheduled expiry.
- **PHP → Go interop**: a token issued by Laravel is verified by the node's Go verifier and rejected for another server.
- **Production smoke test** through nginx: Let's Encrypt certificate; all unauthenticated and forged requests return 401; `.env` not served; a temporary node enrolled, fetched state with its client certificate, long-poll returned 204 after the wait, a self-signed certificate was refused by nginx; test node removed.

## Notes and outstanding

- The control plane shares this host with your other sites; it carries **no VPN traffic**. VPN nodes are separate Lightsail instances (Phase 2 tooling).
- Long-poll holds one PHP-FPM worker per node for up to 20 s; the pool has 8 workers. Raise `pm.max_children` before passing ~5 nodes.
- No admin user exists yet (see README / below).
- Not in this phase: dashboard UI (Phase 4), Chrome extension (4b), billing (Phase 8, optional, admin-switched).
