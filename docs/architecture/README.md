# Ashlab VPN — Phase 1 Architecture Package

Status: **DRAFT — awaiting approval.** No application code will be written until this package is approved.

| # | Document | Covers spec section |
|---|----------|---------------------|
| 00 | [Constraints & decisions needed](00-constraints-and-decisions.md) | Things that change scope, cost or legality — read first |
| 01 | [System architecture](01-system-architecture.md) | §2, §7, §9, §16 |
| 02 | [Infrastructure architecture](02-infrastructure-architecture.md) | §3, §11 |
| 03 | [Database schema](03-database-schema.md) | §7, §10, §14 |
| 04 | [API specification](04-api-specification.md) | §7, §16 |
| 05 | [VPN provisioning architecture](05-vpn-provisioning.md) | §3, §5 |
| 06 | [Security threat model](06-threat-model.md) | §4, §12 |
| 07 | [Deployment strategy](07-deployment-strategy.md) | §11 |
| 08 | [Development roadmap](08-roadmap.md) | §13 |
| 09 | [AWS cost estimate](09-cost-estimate.md) | §3, §11 |
| 10 | [Testing strategy](10-testing-strategy.md) | §12 |

## One-paragraph summary

**Access model:** users log in with an access code only, in any app or the Chrome extension. Codes are issued
free by an admin, or generated automatically after a verified Paystack/Stripe payment. **Billing is optional:**
the admin switches it on or off and sets plans, prices, trials and device limits in the dashboard.
Each code has a device limit, an optional expiry, and can be revoked at any time.

A Laravel control plane (API + admin dashboard, PostgreSQL, Redis) manages a fleet of VPN nodes.
Each node runs WireGuard (primary), OpenVPN (fallback/obfuscation-friendly), an
authenticated HTTPS proxy gateway (for the Chrome extension only), a local
filtering DNS resolver, and a small **node agent** that pulls its desired state from the
control plane over mutual TLS and reports health. Nodes are created by Terraform
through a provider abstraction (Lightsail first), configured by Ansible, and only
appear to customers after automated verification passes. Native clients (Flutter mobile,
Tauri desktop) create genuine OS-level tunnels using the official WireGuard libraries;
client private keys are generated on the device and never leave it. The Chrome extension
is explicitly a browser-only proxy and says so in its UI.
