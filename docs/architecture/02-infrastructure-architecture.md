# 02 — Infrastructure architecture

## Environments
| Env | Where | Purpose |
|-----|-------|---------|
| dev | Docker Compose on a workstation (or this Hestia box, isolated ports) | Laravel, Postgres, Redis, 2 containerised WG nodes |
| staging | 1 small control-plane instance + 1 VPN node | Release verification, end-to-end tests |
| production | Control-plane instance(s) + VPN nodes per region | Customers |

## Control plane (production)
- Phase 1–8: one Lightsail instance (4 GB) running nginx, PHP-FPM, Horizon, Redis; **Lightsail managed
  PostgreSQL** for automatic backups and point-in-time restore.
- **Decided 2026-12-06:** the control plane runs on the existing Lightsail server (HestiaCP, domain `vpn.ashlabtech.ng`) with
  MariaDB and Redis on localhost. No EC2, RDS, ElastiCache or DynamoDB. Scale-out path if ever needed: a larger Lightsail
  bundle, then a separate Lightsail instance for the control plane.
- Fronted by Cloudflare (or AWS CloudFront + WAF) for DDoS absorption and rate limiting on the API/dashboard.
  VPN node traffic is **not** proxied through a CDN.

## VPN nodes
- Naming: `<cc>-<city>-<nn>` e.g. `gb-lon-01`, DNS `gb-lon-01.vpn.ashlabtech.ng` (Route 53 record created by Terraform).
- Base image: Ubuntu 24.04 LTS minimal. Size: 2 vCPU / 2 GB is enough for WireGuard at the bandwidth Lightsail provides; bandwidth, not CPU, is the limit.
- Static IPv4 per node (Lightsail static IP). IPv6: disabled on the tunnel in v1 (blocked in client
  allowed-IPs to prevent leaks); dual-stack later.
- Ports: WireGuard udp/51820 and udp/443 (alt), OpenVPN udp/1194 + tcp/443 (tls-crypt-v2), proxy tcp/8443,
  SSH only from the ops bastion/VPN, node_exporter only over the management WireGuard interface.

## Region plan (Lightsail regions that exist for every requested country)
| Country | Lightsail region | Node |
|---------|------------------|------|
| United States | us-east-1 (Virginia), us-west-2 (Oregon) | us-ash-01, us-pdx-01 |
| United Kingdom | eu-west-2 (London) | gb-lon-01 |
| Germany | eu-central-1 (Frankfurt) | de-fra-01 |
| France | eu-west-3 (Paris) | fr-par-01 |
| Singapore | ap-southeast-1 | sg-sin-01 |
| India | ap-south-1 (Mumbai) | in-bom-01 (subject to legal review, see 00 §C4) |
| Canada | ca-central-1 (Montreal) | ca-yul-01 |
| Japan | ap-northeast-1 (Tokyo) | jp-tyo-01 |
| Australia | ap-southeast-2 (Sydney) | au-syd-01 |
| Ireland (optional) | eu-west-1 (Dublin) | ie-dub-01 — separate from the Hestia host |

A location is shown to customers only when `servers.status = 'active'` **and** the most recent
verification run passed (tunnel up, exit IP matches, DNS resolves via node, geo-IP lookup reports the expected country).

## Provider abstraction
```
interface CloudProvider {
  createNode(NodeSpec): ProviderNodeRef        // instance + static IP + firewall
  destroyNode(ProviderNodeRef)
  attachStaticIp / releaseStaticIp
  getStatus(ProviderNodeRef): ProviderStatus
  listRegions(): Region[]
}
```
- Implementations: `LightsailProvider` (v1); other providers only if needed later.
- Implemented in two layers: a Terraform module per provider (`infra/terraform/modules/<provider>-node`)
  for creation/destruction, and a thin PHP adapter that runs Terraform in an isolated worker and records state.
- Terraform state: local backend on the control-plane server (`/root/.ashlab/terraform-state/<node>.tfstate`), backed up with the server.

## Observability
- Node agent heartbeats → control plane (customer-facing status, auto-selection).
- Prometheus + Grafana + Alertmanager on a small ops instance scraping node_exporter over the management
  WireGuard network (ops view: CPU, memory, NIC throughput, conntrack).
- Central logs: system/service logs only (journald → Loki), with filters that drop anything containing
  peer IPs. No connection logs, no DNS logs.
- Alerts: node heartbeat missing 90 s, CPU > 85% 10 min, transfer allowance > 80%, certificate expiry < 14 d,
  failed verification, queue backlog, access-code brute-force attempts.

## Failover and recovery
- **Client side:** if handshake fails for 10 s the app tries the next recommended node in the same country, then a neighbour country (configurable).
- **Control plane side:** node missing heartbeats → status `degraded` → hidden from recommendations; after
  N minutes → automatic reboot via provider API → if still down, the node is replaced from Terraform (new IP), and the
  old one is decommissioned. Peers are re-pointed automatically because clients request a fresh connection.
- Control-plane outage does **not** drop existing tunnels: agents keep last known state.
- Backups: managed Postgres automated backups (7–35 days) + nightly encrypted `pg_dump` to S3 in a second region;
  quarterly restore drill.
