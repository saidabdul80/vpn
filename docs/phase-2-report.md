# Phase 2 report — VPN infrastructure and automated provisioning

Date: 2026-12-06. Status: **built and tested in a local lab; not yet deployed to AWS** (needs AWS access, see "Needs from you").

## Built

| Component | Path | What it does |
|-----------|------|--------------|
| Node agent | `node/cmd/ashlab-agent`, `node/internal/{agent,wg,cpclient,identity,metrics}` | Enrolls with a one-time token (keys generated on the node), owns the kernel WireGuard interface, reconciles peers from control-plane snapshots via long-poll, validates every peer (host routes inside the tunnel subnet only), keeps serving cached state if the control plane is down, sends privacy-safe heartbeats, renews its mTLS certificate. |
| Proxy gateway | `node/cmd/ashlab-proxy`, `node/internal/{proxy,token,netpolicy}` | HTTPS forward proxy for the Chrome extension: TLS, PASETO v4 short-lived tokens bound to one server, token/device revocation, per-device connection limit, CONNECT + plain HTTP, DNS resolved on the node, blocks internal/metadata ranges and SMTP at dial time (DNS-rebinding safe), per-device byte counters, no destination logging. |
| Lab control plane | `node/cmd/ashlab-labcp` | Reference implementation of the agent API for tests (not for production). |
| Agent protocol | `docs/agent-protocol.md` | Contract the Laravel backend implements in Phase 3. |
| Firewall | `infra/ansible/roles/firewall` | Default-deny nftables: SSH only from admin CIDRs, WireGuard (+UDP 443 alternative), proxy port, NAT, forced DNS to node resolver, no client-to-client, no IPv6 through tunnel, internal/metadata/SMTP blocked, MSS clamping, nothing logged. |
| Node configuration | `infra/ansible` | Roles: base (hardening, sysctl/BBR, volatile journald, auto security updates), firewall, unbound (no query logging), TLS (Let's Encrypt or self-signed), proxy, agent; sandboxed systemd units. |
| Provisioning | `infra/terraform`, `infra/scripts` | Lightsail instance + static IP + Lightsail firewall + Route 53 record (`<node>.vpn.ashlabtech.ng`), one local state file per node; `provision-node.sh` runs Terraform → waits for SSH/DNS → Ansible → enrollment. `decommission-node.sh` destroys with confirmation. |

## Tested

- **Unit tests** (`make -C node test`, race detector): token verification (expiry, audience, wrong key, lifetime cap, not-before), destination policy, proxy (auth, CONNECT, HTTP forwarding without leaking `Proxy-Authorization`/`X-Forwarded-For`, policy 403s, revocation, connection limit, disabled state), WireGuard reconciliation (add/remove/update, untouched peers keep sessions, unsafe peers rejected), metrics.
- **End-to-end lab** (`tests/e2e/netns-lab.sh`, real kernel WireGuard + production nftables ruleset rendered from the Ansible template): **24/24 passed** — enrollment and one-time token, key file permissions, peer applied in ~0.2 s, traffic exits with the node's IP, tunnel clients cannot reach the metadata endpoint, proxy HTTP and CONNECT, 407/403 cases, device revocation for both proxy (token) and tunnel (peer removed in < 0.2 s), recovery from control-plane outage + agent restart + lost interface, and privacy checks (heartbeats and logs contain no client IPs or destinations).
- **Static checks:** `terraform validate` (AWS provider 6.75), `ansible-playbook --syntax-check`, `nft -c` on the rendered ruleset.

## Not yet verified

- Terraform and Ansible have **not been run against real AWS** — no credentials yet. First real run will be on a staging node.
- unbound/certbot/systemd sandboxing are exercised only on a real node (not in the namespace lab). DNS-leak and IPv6-leak tests run on the staging node.

## Deferred (by plan)

| Item | Phase |
|------|-------|
| Control-plane side of the agent API, verification job, server status/health UI | 3–4 |
| Prometheus/node_exporter over a management network, alerting | 4 / 10 |
| Signed agent self-update with staged rollout | 9 |
| OpenVPN + obfuscation, Threat Protection blocklists, Double VPN, Dedicated IP | 7 |

## Needs from you before the first real node

1. **AWS access for Terraform**: an IAM user or role limited to Lightsail, Route 53 (zone `ashlabtech.ng`). Give it to the shell as environment variables or an AWS profile — not in chat or the repo.
2. ~~State storage~~ — Terraform state is kept on this server in `/root/.ashlab/terraform-state` (decided 2026-12-06: no S3/DynamoDB). Include it in server backups.
3. **Lightsail key pair** for the ops SSH key, and **your admin IP(s)** for the SSH allow-list.
4. **ACME email** for Let's Encrypt (e.g. ops@ashlabtech.ng).
5. **First region**: recommended London (`eu-west-2`, node `gb-lon-01`).

Note (updated in Phase 3): the control plane runs on the HestiaCP server at `https://vpn.ashlabtech.ng`
(user API `/api/v1`, agent API `/api/agent/v1` with mTLS, admin API `/api/admin/v1`). VPN nodes are separate
Lightsail instances named `<node>.vpn.ashlabtech.ng`; the Hestia host never carries VPN traffic.
