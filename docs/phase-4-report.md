# Phase 4 report — Admin dashboard

Date: 2026-12-07. Status: **built and tested; not yet deployed** (run `deploy/hestia/deploy.sh` as root).

URL after deploy: `https://vpn.ashlabtech.ng/admin`

## Built

| Area | What it does |
|------|--------------|
| Sign-in | Email + password, then a TOTP code or single-use recovery code. Admins without MFA are taken to enrolment (QR code) and must sign in again. Session cookie (`ashlab_session`, Secure, SameSite=Strict, encrypted), 8-hour absolute lifetime, optional IP allow-list (`ASHLAB_ADMIN_IP_ALLOWLIST`, also applies to the admin API), strict CSP. TOTP codes cannot be replayed. |
| Overview | Servers live, connections, active codes, open security events; Leaflet/OpenStreetMap server map coloured by state; "needs attention" list; 14-day traffic chart; recent admin activity. Refreshes every 30 s. |
| Servers | List with heartbeat and load; register a server (Lightsail region presets); detail page with lifecycle progress, **go-live checks**, provisioning panel, provisioning-run output, 6-hour CPU/memory/peers charts, health, editable details; actions verify / enable / maintenance / disable / decommission (typed confirmation). |
| Go-live checks | Agent enrolled (WireGuard key + client cert), heartbeat < 120 s, peer configuration applied, node services (`ashlab-proxy`, `unbound`, `nftables`) active, agent certificate valid ≥ 3 days, and from the control plane: DNS name → server IP and proxy port reachable (cached 60 s). "Verify" refuses until all pass; "enable" requires a prior verification and passing checks. |
| Provisioning | `ASHLAB_PROVISIONER=manual` (default): the page shows the exact `provision-node.sh` command and issues the one-time enrollment token. `automatic`: a queued job runs `provision-node.sh` / `decommission-node.sh`, streams output into `provisioning_runs`, records the IP; decommission queues `terraform destroy`. |
| Access codes | Search (label or last 4 characters), status filter, create one or up to 200 at once with device limit and expiry presets; one-time display with copy/CSV; detail page with devices (sign out), 30-day usage, history; edit, suspend/reactivate, issue new code, revoke. |
| Devices | All devices across codes, platform/status filters, connected indicator, sign out. |
| Security events / audit log | Filterable lists; resolve events (recorded who/when); audit log is append-only. |

Shared rules moved into services so the API and the dashboard cannot drift: `ServerLifecycle`, `AccessCodeAdmin`, `AdminMfa`. The admin API gained `GET servers/{id}/checks` and `POST security-events/{id}/resolve`. State conflicts return 409 (API) or a flash error (dashboard).

## Tested

- **42 tests, 499 assertions** (`php artisan test`), 11 new for the dashboard: login steps, replay protection, MFA enrolment, absolute session expiry, IP allow-list (dashboard + API → 404 before auth), role limits, **provision → enroll → heartbeat → verify → maintenance → enable → disable → decommission through the UI** with a real agent enrollment and failing service check, automatic provisioner with a stub script (output, IP capture, destroy queued), manual mode refusal, access-code flows (bulk create, search by hint, device sign-out, suspend, regenerate, revoke), devices/audit/security pages, every page renders.
- Rendered in headless Chromium against seeded test data (desktop and mobile widths): no console errors, OSM tiles load under the CSP, one-time code dialog, chart hover.

## To deploy

```sh
sudo ASHLAB_ADMIN_EMAIL=you@example.com ASHLAB_ADMIN_NAME="Your Name" deploy/hestia/deploy.sh   # also seeds the first super admin; prints its password once
```

Then open `/admin`, sign in, and enrol your authenticator.

## Notes

- Automatic provisioning needs AWS credentials on the worker that runs it. Recommended: keep `manual` on this host (it also serves mail/web) until the first node is up, then run the queue worker (`php artisan queue:work --queue=provisioning`) on a separate ops host with an IAM role limited to Lightsail, and set `ASHLAB_REPO_PATH`, `ASHLAB_TF_STATE_DIR` (not under /root), `ASHLAB_KEY_PAIR`, `ASHLAB_SSH_KEY`, `ASHLAB_SSH_ALLOWED`, `ASHLAB_ACME_EMAIL`.
- `decommission-node.sh` accepts `ASHLAB_CONFIRM=<node>` for non-interactive runs.
