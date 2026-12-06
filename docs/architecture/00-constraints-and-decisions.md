# 00 — Constraints and decisions needed before implementation

These are facts that materially affect scope, cost, or risk. Each needs an explicit decision.

## C1. Streaming (Netflix etc.) from AWS IP space

Major streaming services maintain lists of cloud/datacenter IP ranges. AWS (Lightsail and EC2)
addresses are, in practice, very commonly blocked or restricted to originals-only catalogues.
This is an IP-reputation issue, not a protocol-strength issue: WireGuard on AWS will be as
fast and secure as any commercial VPN but will usually trigger the provider's proxy error.

The spec already forbids residential-proxy or deceptive IP arrangements, so the streaming
module (§6) will **measure and report** compatibility per node and per service, and the apps
will show "Streaming: not verified / unavailable" honestly. It will not attempt to evade
detection.

**Decision D1:** accept that streaming compatibility on AWS will likely be low, and
market the product on privacy/security/speed. (Recommended.)

## C2. The current server (46.137.148.69, Dublin) must not be a VPN exit node

This machine is a live HestiaCP host serving websites, **mail (exim/dovecot)** and **DNS (bind)**.
If customer VPN traffic exits from this IP:

- Any abuse by a VPN user (spam, scanning, torrent DMCA notices) is attributed to this IP.
- The IP will be listed on DNSBLs such as Spamhaus — **your outbound mail will stop being delivered**.
- AWS abuse reports could lead to the instance being suspended, taking your websites down.
- A busy VPN node competes for CPU/bandwidth with the hosted sites.

**Decision D2:** VPN nodes run on dedicated instances only. This server may host a
*development* copy of the control plane, but production control plane also gets its own
instance. Dublin (eu-west-1) can still be a VPN location — on a separate instance. (Recommended.)

## C3. Bandwidth economics on AWS

On Lightsail, VPN traffic is counted **twice** against the transfer allowance
(internet→node and node→client). On EC2, egress is billed per GB. A single heavy user
streaming video can consume 100–300 GB/month. See [09-cost-estimate](09-cost-estimate.md).
Commercial VPNs use unmetered bare-metal hosting for this reason.

**Decision D3:** start on Lightsail as specified, but treat the provider abstraction as
a priority so that cheaper unmetered providers can be added before scaling customer numbers.

## C4. Third-party accounts and fees you will need

| Item | Why | Approx. cost |
|------|-----|--------------|
| Apple Developer Program | iOS/macOS apps, Network Extension entitlement | US$99/year |
| Google Play Console | Android distribution | US$25 one-time |
| Chrome Web Store developer | Extension publishing | US$5 one-time |
| Windows code-signing certificate | Signed driver/installer, avoids SmartScreen blocks | ~US$200–600/year |
| Domain + TLS | API, dashboard, proxy gateway hostnames | low |
| Paystack / Stripe merchant accounts (only if billing is switched on) | Payments (business verification required) | per-transaction fees |
| Independent penetration test | Required before launch (§12) | typically US$5k–25k |
| No-logs audit (optional, for marketing claim) | §4 forbids the claim until audited | typically US$10k+ |

Also: operating a VPN for other people (even free) can carry licensing or data-retention obligations depending on
where the company is registered and where nodes are located (e.g. India has had VPN-provider
logging directives). **Get local legal advice before selling** — particularly for India and for
your company's home jurisdiction.

## C5. Realistic scale

This spec describes what commercial VPN companies build with dozens of engineers over years.
I will build it phase by phase with real, tested code, but several pieces depend on things only
you can do (app-store accounts, Apple entitlements, payment merchant approval, AWS console access,
signing certificates, legal advice). Each phase report will list these blockers explicitly.

## C6. Things I recommend descoping from v1 (can be added later)

- **Mesh networking with file sharing** — a product in itself. v1: none; Phase 7 adds device-to-device networking; file sharing later.
- **OpenVPN on mobile** — WireGuard everywhere in v1; OpenVPN on desktop/Linux first.
- **Dedicated IP** — technically simple (one static IP per dedicated instance) but each one is a separate server you pay AWS for; enable per access code only when needed.

**Decision D4:** approve the descopes above, or keep them in.

## C7. Open questions

1. ~~Domain~~ — decided 2026-12-06: `vpn.ashlabtech.ng` (DNS zone `ashlabtech.ng` is in AWS Route 53). Hosts: `api.`, `admin.`, `agent.` and one per node, e.g. `gb-lon-01.vpn.ashlabtech.ng`.
2. Launch regions: all nine from day one, or start with 2–3 (e.g. UK, US, Germany) to control cost?
3. Default device limit per admin-issued code (proposed: 5) and whether those codes expire by default.
   Plan prices are set by the admin in the dashboard, so they don't need deciding now.

## C8. Access model (decided 2026-12-06): login by code, billing optional and admin-controlled

- **Everyone logs in with an access code.** No email/password for users.
- Codes come from two sources:
  1. **Admin-issued (free):** created in the dashboard with a label, device limit, optional expiry and optional plan.
  2. **Purchased:** when billing is switched on, a visitor picks a plan, pays via Paystack/Stripe, and after
     server-side payment verification the system generates a code tied to that subscription. The code is shown
     on the success page and emailed to the buyer.
- **The admin decides everything from the dashboard (`Settings → Access & Billing`):**
  - Billing on/off globally (off = free, codes only from admins).
  - Which payment providers are enabled (Paystack, Stripe, both).
  - Plans: name, prices per currency, duration, device limit, features, visible/hidden, free trial length (0 = no trial).
  - Per code: free/comp (never billed), switch plan, extend expiry, suspend, revoke.
- When a paid subscription lapses, its code expires; renewing re-activates the same code.

Free codes still cost you AWS bandwidth: keep them long and random, use device limits, and revoke shared or abused codes.
4. Do you have an AWS account with programmatic access we can use for Terraform (credentials kept out of the repo)?
