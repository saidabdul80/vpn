# 10 — Testing strategy

## Layers
| Layer | Tooling | Scope |
|-------|---------|-------|
| Unit | Pest (PHP), `go test`, `cargo test`, Flutter `test`, Vitest (extension) | Domain logic: IP allocation, plan limits, token signing, webhook verification, scoring |
| Integration | Pest with real PostgreSQL + Redis (Docker), Go tests against real kernel WireGuard in a network namespace | DB constraints, queues, agent reconciliation |
| End-to-end lab | Docker Compose: API + 2 WG node containers + client container with `NET_ADMIN` | Full connect/disconnect/revoke/failover with real tunnels |
| Staging e2e | Real Lightsail node, nightly | Exit IP, DNS, IPv6, throughput, proxy gateway, verification job |
| Device tests | Android emulator + physical devices, iOS physical device (Network Extension not in simulator), Windows/macOS/Linux VMs | Kill switch, reconnection, OS integration |
| Extension | Playwright with Chromium loading the unpacked extension | Proxy applied, exit IP, WebRTC policy, exclusions, logout clears state |
| Security | PHPStan, Larastan, gosec, Semgrep, ZAP baseline against staging API, dependency audit, external pen test | |
| Load | k6 (API), many-peer WireGuard soak on a node | 5k peers/node reconcile time, API p95 < 200 ms |

## Required automated test cases (spec §12)
| Case | How it is tested |
|------|------------------|
| Connection establishment | Lab client requests config, brings up `wg` interface, `curl /ip` returns node IP |
| Disconnection | `DELETE /connections/{id}` → peer gone from node within 5 s, IP freed |
| Device revocation | Revoke → handshake fails within 5 s; proxy token rejected |
| Kill switch | Client firewall rules active, tunnel killed (`ip link del`) → outbound packets dropped, verified with tcpdump |
| DNS leak | Client queries a unique random subdomain of a test zone we host; authoritative logs (test zone only) show only the node's IP as resolver |
| IPv6 leak | IPv6 test endpoint unreachable or reachable only via tunnel |
| IP verification | Exit IP equals server's IPv4 and geo-IP country matches |
| Server failover | Stop node container → client auto-moves to next node; control plane marks degraded |
| Bandwidth accounting | Transfer fixed-size file → `usage_daily` within ±2% |
| Authentication | Code login, wrong-code rate limit/backoff, device-limit enforcement, refresh rotation, reuse detection; admin login + MFA |
| Code expiry / revocation | Time-travel test: expired code → new connections refused, existing peers removed; revoke → all devices disconnected within 5 s |
| Payment verification | Forged webhook (bad signature) ignored; valid signature but verify-API mismatch ignored; valid → code generated/extended exactly once (idempotent); webhook for a disabled provider rejected |
| Billing switch | Billing off → `/plans` and `/checkout` unavailable, apps hide purchase UI, existing paid codes keep working until expiry; complimentary codes never expired by billing jobs |
| Code storage | Database contains no plain codes (only HMACs); plain code returned exactly once on creation |
| API security | Authorization tests per endpoint (IDOR: code A cannot touch code B's devices), rate limits, CORS |
| Infrastructure recovery | Destroy node in staging → replacement provisioned and verified automatically |

Coverage target: ≥ 80% on backend domain code and agent; every bug fix ships with a regression test.
