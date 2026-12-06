# Ashlab VPN

VPN platform for `vpn.ashlabtech.ng`: WireGuard nodes on AWS Lightsail managed by a central control plane,
with native apps and a Chrome extension. Architecture and decisions: [docs/architecture](docs/architecture/README.md).

## Status

| Phase | State |
|-------|-------|
| 1 Architecture | Approved 2026-12-06 |
| 2 VPN infrastructure & provisioning | **Built and tested in a lab; not yet deployed to AWS** (see [Phase 2 report](docs/phase-2-report.md)) |
| 3 Laravel backend | Next |

## Repository

```
node/                 Go: ashlab-agent (node agent), ashlab-proxy (browser proxy gateway), ashlab-labcp (test control plane)
infra/terraform/      Lightsail node module + per-node root module (S3 state, Route 53 record)
infra/ansible/        Node configuration: base hardening, nftables firewall, unbound DNS, TLS, proxy, agent
infra/scripts/        provision-node.sh / decommission-node.sh
tests/e2e/            netns-lab.sh — end-to-end test with real kernel WireGuard in network namespaces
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
export ASHLAB_TF_STATE_BUCKET=... ASHLAB_TF_LOCK_TABLE=... ASHLAB_KEY_PAIR=... ASHLAB_SSH_KEY=~/.ssh/ashlab-ops.pem
export ASHLAB_SSH_ALLOWED=203.0.113.10/32 ASHLAB_ACME_EMAIL=ops@ashlabtech.ng ASHLAB_ENROLL_TOKEN=...
infra/scripts/provision-node.sh gb-lon-01 eu-west-2 eu-west-2a
```

Never commit AWS credentials, `.tfvars`, enrollment tokens or keys. `.gitignore` excludes them.
