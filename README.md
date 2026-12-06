# Ashlab VPN

VPN platform for `vpn.ashlabtech.ng`: WireGuard nodes on AWS Lightsail managed by a central control plane,
with native apps and a Chrome extension. Architecture and decisions: [docs/architecture](docs/architecture/README.md).

## Status

| Phase | State |
|-------|-------|
| 1 Architecture | Approved 2026-12-06 |
| 2 VPN infrastructure & provisioning | **Built and tested in a lab; not yet deployed to AWS** (see [Phase 2 report](docs/phase-2-report.md)) |
| 3 Laravel backend | Built, tested, deployed at https://vpn.ashlabtech.ng ([report](docs/phase-3-report.md)) |
| 4 Admin dashboard | Built and tested; deploy with `deploy/hestia/deploy.sh` ([report](docs/phase-4-report.md)) |
| 4b Chrome extension | Built and tested end-to-end; publish needs a Web Store account ([report](docs/phase-4b-report.md)) |
| 7 Privacy features (reduced) | Threat Protection, Dedicated IP, Double VPN (proxy chaining), proxy on tcp/443. Built and tested (lab + extension e2e). OpenVPN and mesh deferred |
| 8 Billing (optional, Paystack only) | Plans, checkout, auto-renewal, trials, code recovery, invoices, admin billing page. Built and tested with a faked Paystack API; off until switched on in Access & billing |

Deploy: `sudo deploy/hestia/deploy.sh [branch|tag|commit]`. On the server, `public_html` is a git clone of this repo (web root `backend/public`); deploys fetch what is pushed to GitHub (default `main`) and check it out in place.

## Repository

```
node/                 Go: ashlab-agent (node agent), ashlab-proxy (browser proxy gateway), ashlab-labcp (test control plane)
infra/terraform/      Lightsail node module + per-node root module (local state on this server, Route 53 record)
infra/ansible/        Node configuration: base hardening, nftables firewall, unbound DNS, TLS, proxy, agent
infra/scripts/        provision-node.sh / decommission-node.sh
tests/e2e/            netns-lab.sh — end-to-end test with real kernel WireGuard in network namespaces
backend/              Laravel control plane: user/agent/admin APIs and the admin dashboard (/admin)
extension/            Chrome MV3 extension (browser proxy)
docs/                 Architecture, agent protocol, phase reports
```

## Build and test

```sh
make -C node build          # binaries in node/bin
make -C node test           # unit tests (race detector)
sudo tests/e2e/netns-lab.sh # end-to-end lab (root, kernel WireGuard, nft, curl, python3, ansible)
```

The lab creates only network namespaces (`ashlab-e2e-*`) and removes them on exit; it does not change the host's network.

## Provision a node (needs AWS access)

```sh
export ASHLAB_KEY_PAIR=... ASHLAB_SSH_KEY=~/.ssh/ashlab-ops.pem
export ASHLAB_SSH_ALLOWED=203.0.113.10/32 ASHLAB_ACME_EMAIL=ops@ashlabtech.ng ASHLAB_ENROLL_TOKEN=...
infra/scripts/provision-node.sh gb-lon-01 eu-west-2 eu-west-2a
```

Never commit AWS credentials, `.tfvars`, enrollment tokens or keys. `.gitignore` excludes them.
