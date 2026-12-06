# 08 — Development roadmap

Effort is in focused working sessions with me plus your actions; calendar time depends mostly on
the external dependencies listed in the last column.

| Phase | Deliverables | Exit criteria | Needs from you |
|-------|--------------|---------------|----------------|
| 1 Architecture | This package | Your approval of the docs and decisions in 00 | Decisions D1–D4, open questions |
| 2 VPN infrastructure | Terraform Lightsail module, Ansible roles, Go agent, proxy gateway, Docker WG lab | A node provisioned from scratch in one command and passes verification; agent reconciles peers | AWS account + IAM credentials, domain DNS |
| 3 Backend core | Laravel: access-code login, admin auth + MFA, RBAC, devices, servers, connections, agent API, proxy tokens, OpenAPI | Real device connects through a real node using API-issued config | — |
| 4 Admin dashboard | Overview, map, server provisioning/maintenance, access-code management (create, bulk create, limits, expiry, revoke), devices, audit, security events | Admin can provision → verify → enable → decommission a node from the UI | — |
| 4b Chrome extension (moved earlier) | MV3 extension, access-code login, location list, proxy connect, WebRTC protection, exclusions | Browser traffic exits via node; leak tests pass; Web Store unlisted beta | Chrome Web Store account |
| 5 Mobile apps | Flutter app, Android VpnService + WireGuard, iOS Network Extension + WireGuardKit | Connect/disconnect, kill switch, auto-select on real devices | Apple Developer + Play Console accounts, test phones |
| 6 Desktop apps | Tauri app for Windows, macOS, Linux | Signed installers, kill-switch tests pass per OS | Code-signing certificate, a Mac for building |
| 7 Privacy features | Threat Protection, Double VPN, OpenVPN/obfuscation, Dedicated IP, mesh (basic) | Feature e2e tests pass | — |
| 8 Billing (optional, admin-controlled) | Billing on/off switch, plan & price editor, trials, Paystack + Stripe checkout, code generation on verified payment, renewals, invoices, cancellations, code recovery by email | Live-mode test payment produces a working code; switching billing off hides all purchase UI | Merchant accounts (only if you plan to turn billing on) |
| 9 Hardening | Load tests, failover drills, internal security review, external pen test | No open high/critical findings | Pen-test vendor |
| 10 Production | Multi-region rollout, monitoring, runbooks, status page | Go-live checklist complete | Legal review, launch decision |

I've suggested moving the Chrome extension to straight after Phase 4. It's the quickest way to get a
usable product, and it was your original request.
