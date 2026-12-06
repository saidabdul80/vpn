# 01 — System architecture

## Component map

```
                          ┌─────────────────────────── CONTROL PLANE (1 region, later HA) ───────────────────────────┐
                          │                                                                                            │
 Mobile app (Flutter) ─┐  │  ┌──────────────┐   ┌──────────────┐   ┌──────────────┐   ┌───────────────┐              │
 Desktop app (Tauri) ──┼──┼─▶│ Edge: nginx  │──▶│ Laravel API  │──▶│ PostgreSQL   │   │ Admin SPA     │              │
 Chrome extension ─────┤  │  │ TLS, WAF,    │   │ /api/v1      │   │ (primary)    │   │ (Inertia+Vue) │              │
 Admin browser ────────┘  │  │ rate limits  │   │ Sanctum/RBAC │──▶│ Redis        │   └───────────────┘              │
                          │  └──────────────┘   │ Horizon jobs │   │ cache/queue  │                                  │
 Paystack / Stripe ───────┼─ webhooks ─────────▶│ Scheduler    │   └──────────────┘                                  │
 (only if billing on)     │                     │              │                                                     │
                          │                     └──────┬───────┘                                                     │
                          │          mTLS (agent API)  │ jobs: provision/decommission (Terraform runner)             │
                          └────────────────────────────┼────────────────────────────────────────────────────────────┘
                                                       │
          ┌────────────────────────────────────────────┼───────────────────────────────────────────┐
          ▼                                            ▼                                           ▼
 ┌──────── VPN NODE (e.g. uk-lon-01) ──────┐   ┌──── VPN NODE (de-fra-01) ────┐            ┌──── VPN NODE (…) ────┐
 │ ashlab-agent (Go)  ◀─ desired state     │   │ same layout                  │            │                      │
 │ WireGuard  udp/51820 (+ udp/443 alt)    │   └──────────────────────────────┘            └──────────────────────┘
 │ OpenVPN    udp/1194, tcp/443(tls-crypt) │
 │ Proxy gateway  tcp/8443 (HTTPS proxy)   │──── browser-only traffic (Chrome extension)
 │ Unbound DNS 10.x.0.1 (+ blocklists)     │──── Threat Protection
 │ nftables firewall, node_exporter        │
 └─────────────────────────────────────────┘
```

## Components

### Laravel API (control plane)
- Laravel (current stable, PHP 8.3+), PostgreSQL 16, Redis 7, Laravel Horizon for queues.
- **Users log in with an access code only** (no sign-up form, no password). Codes are either issued by an admin
  or generated automatically after a verified purchase. The code is exchanged for Sanctum tokens; each code has a
  device limit, optional expiry, and can be revoked instantly.
- **Billing is optional and admin-controlled:** a dashboard switch turns Paystack/Stripe checkout on or off; plans,
  prices, trials and device limits are all edited by the admin. With billing off, the product runs free on admin codes.
- Admins are a separate table/guard: email + password + mandatory TOTP/WebAuthn.
- RBAC (admins only): `spatie/laravel-permission` with roles `super_admin`, `ops`, `support`, `finance`.
- Modules are organised as bounded contexts under `app/Domain/*` (AccessCodes, Billing, Devices, Fleet,
  Provisioning, Connections, Security, Support, Notifications, Audit) with thin HTTP controllers.
- API versioned under `/api/v1`, documented with OpenAPI 3.1 (generated + hand-reviewed).

### Admin dashboard
- Served by the same Laravel app (Inertia.js + Vue 3), separate route group, separate session cookie,
  IP allow-list optional, MFA enforced.
- Map: Leaflet + OpenStreetMap tiles (no Google dependency).
- Metrics: node-reported metrics stored as rollups in PostgreSQL; optionally Prometheus/Grafana for ops.

### Node agent (`ashlab-agent`, Go)
Why Go rather than SSH-from-Laravel: SSH push does not scale, needs a key with root on every node in
the control plane, and fails silently. The agent:
- Authenticates to the control plane with a per-node mTLS client certificate (issued at provisioning).
- Long-polls `GET /agent/v1/state?since=<rev>` for the desired peer list and config revision.
- Applies peers with the official `wgctrl` library (no shelling out to `wg`), reconciling add/remove.
- Reports health every 30 s: CPU, memory, load, peer count, aggregate rx/tx, service status.
- Never sends per-destination, DNS-query or traffic-content data (no-logs design, see 06).
- Keeps working with its last known state if the control plane is unreachable.

### Proxy gateway (Chrome extension backend)
- Small Go HTTPS forward proxy (HTTP CONNECT over TLS) on each node, standard library `crypto/tls`.
- Authenticates with **short-lived signed proxy tokens** (Ed25519, 1-hour TTL) issued by the API to
  holders of an active access code. Nodes hold only the public verification key → no per-request call to the control plane,
  nothing permanent embedded in the extension.
- Resolves hostnames at the node using the node's Unbound resolver → no DNS leak for proxied requests.

### Clients
| Platform | Shell | Tunnel implementation |
|----------|-------|------------------------|
| Android | Flutter | Platform channel → Kotlin `VpnService` + official `wireguard-android` tunnel library (GoBackend) |
| iOS | Flutter | Platform channel → Swift Network Extension (`NEPacketTunnelProvider`) + official `WireGuardKit` |
| macOS | Tauri (Rust + web UI) | System Network Extension + WireGuardKit (Swift helper) |
| Windows | Tauri | Official `wireguard-nt` driver via the embeddable tunnel service; WFP-based kill switch |
| Linux | Tauri | Kernel WireGuard via netlink (`wireguard-control` crate) + nftables kill switch; CLI also provided |
| Chrome | MV3 extension | `chrome.proxy` → HTTPS proxy gateway. **Browser traffic only — stated in UI.** |

All native clients generate the WireGuard keypair locally (OS keystore / Keychain / DPAPI);
only the public key is sent to the API.

## Key flows

### Connect (native app)
1. First launch: user types their access code → `POST /api/v1/auth/code` with the device's WireGuard public key
   → tokens + device record (enforces the code's device limit). The code is not stored on the device.
2. App → `GET /api/v1/servers/recommended?country=GB` (score = latency probe + load + health).
3. App → `POST /api/v1/connections` `{device_id, server_id, protocol}` → API assigns tunnel IPs from the
   node's pool, writes the peer to desired state, bumps revision, returns server public key, endpoint,
   allowed IPs, DNS.
4. Agent on node picks up revision within ~1 s (long-poll) and adds the peer.
5. App brings the tunnel up through the OS API; verifies exit IP via `GET /api/v1/ip` through the tunnel.

### Connect (Chrome extension)
1. User enters access code in the popup → `POST /api/v1/auth/code` → Sanctum token (stored in `chrome.storage.session` + refresh token in `chrome.storage.local`, encrypted).
2. `POST /api/v1/proxy-tokens {server_id}` → token valid ~1 h, auto-refreshed by the service worker.
3. `chrome.proxy.settings.set` with a PAC script: HTTPS proxy `gb-lon-01.vpn.ashlabtech.ng:8443`, bypass list = user exclusions.
4. `chrome.webRequest.onAuthRequired` (with `webRequestAuthProvider`) supplies the token.
5. `chrome.privacy.network.webRTCIPHandlingPolicy = "disable_non_proxied_udp"`.

### Double VPN
Client → entry node (WireGuard) → policy route via a node-to-node WireGuard link → exit node → internet.
Entry and exit pairs are pre-defined by admins; the UI shows the expected latency penalty.

### Revocation
Admin or user revokes a device → peer removed from desired state → every agent drops it at next poll
(target < 5 s) → any proxy tokens for that device are added to a short revocation list pushed to nodes.
