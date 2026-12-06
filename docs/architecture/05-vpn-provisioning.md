# 05 — VPN provisioning architecture

## Lifecycle
```
provisioning ──terraform apply──▶ configuring ──ansible──▶ verifying ──tests pass──▶ active
     ▲                                                          │ fail                 │ heartbeat lost / admin
     │                                                          ▼                      ▼
     └──────────── replace ◀──────────────────────────── degraded ◀──────────── maintenance / disabled
                                                                                       │
                                                                          decommission ▼ (terraform destroy)
```

## Steps (triggered from the admin dashboard; runs as a queued job)
1. **Create** — `ProvisionServerJob` writes `provisioning_runs`, renders `terraform.tfvars` for the provider module
   (region, bundle, static IP, firewall ports), runs `terraform plan` → stores plan hash → `apply`.
   Runner: an isolated worker container with an IAM role limited to Lightsail actions in Ashlab-tagged resources.
2. **Configure** — Ansible playbook `node.yml` over SSH using a short-lived SSH certificate (signed by the ops CA, 15-min TTL):
   - roles: `base` (unattended-upgrades, sysctl: ip_forward, rp_filter, BBR; disable IPv6 forwarding for tunnel),
     `firewall` (nftables default-drop, NAT masquerade for tunnel subnets, block tunnel→RFC1918/metadata 169.254.169.254, block SMTP/25 egress),
     `wireguard`, `openvpn` (optional), `unbound` (DNS + blocklists, no query logging), `proxy-gateway`,
     `agent`, `node_exporter`, `hardening` (SSH key/cert only, no root login, fail2ban, auditd minimal).
   - **Node WireGuard private key is generated on the node** (`wg genkey` equivalent inside the agent) and stored
     root-only (0600). Only the public key is reported back.
   - Agent mTLS certificate: node creates a CSR; the control-plane CA signs it with a 30-day validity; auto-renewed.
3. **Verify** — staging test client (on the ops instance) runs: WG handshake, `GET /ip` through tunnel equals node IP,
   DNS answered by node resolver, IPv6 blocked, blocklisted test domain returns NXDOMAIN when Threat Protection is on,
   proxy gateway CONNECT with a test token, geo-IP country check, throughput test. Pass → `active`.
4. **Operate** — config changes are versioned Ansible runs (git SHA recorded); agent self-updates from a signed
   release (Ed25519 signature verified before install), staged rollout 1 node → 10% → 100%.
5. **Decommission** — set `disabled`, wait for/force disconnects, revoke agent cert, `terraform destroy`, release static IP,
   purge secrets.

## Peer management
- Tunnel IPs: each server gets `10.<n>.0.0/16` (≈65k peers, far beyond realistic capacity); allocated in Postgres with a
  unique `(server_id, tunnel_ipv4)` constraint.
- Desired state = all active connections for the server; delivered as revisioned **full snapshots** (simpler and self-healing; a 5k-peer snapshot is ~400 KB); the agent also re-applies its cached snapshot every 5 min. Protocol: [../agent-protocol.md](../agent-protocol.md).
- Idle peers (no handshake for 3 min and client disconnected) are removed to minimise state.

## Feature modules on the node
| Feature | Implementation |
|---------|----------------|
| Kill switch | Client side (OS APIs). Server side not applicable. |
| DNS leak protection | Client forces DNS to node resolver inside tunnel; Unbound listens only on tunnel IP; outbound udp/53 from clients to other resolvers redirected/blocked |
| Threat Protection | Unbound RPZ zones from maintained public lists (e.g. URLhaus, OISD/StevenBlack-style lists, licences checked) selected per user via separate resolver views (resolver IP per policy) |
| Double VPN | Permanent node-to-node WireGuard link; policy routing (`ip rule` by fwmark on source subnet) sends entry-node traffic to the exit node, which NATs it |
| Obfuscation | OpenVPN TCP/443 with `tls-crypt-v2` (looks like generic TLS-wrapped traffic, resists simple DPI); WireGuard on udp/443 for networks that only block 51820. No misrepresentation of IP ownership. |
| Dedicated IP | A server flagged `dedicated` with its own static IP assigned to one account; API only issues connections to that account; reassignment after a cool-down |
| Mesh (Phase 7) | Per-account private subnet; control plane distributes peers between the user's own devices, relayed through a node when direct UDP fails |

## Streaming compatibility module
Scheduled job per active node: latency + throughput tests and per-service availability checks (HTTP-level checks
of whether the service's public pages report a proxy block). Results stored in `server_checks` and shown honestly
("Verified working on <date>" / "Not working"). No attempt to evade detection.
