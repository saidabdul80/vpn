# Phase 4b report — Chrome extension

Date: 2026-12-07. Status: **built and tested end-to-end; not yet published** (needs your Chrome Web Store account).

## Built (`extension/`)

- Manifest V3, plain JavaScript (no bundler — what's reviewed is what ships), Chrome ≥ 120.
- Access-code sign-in, location list (browser-proxy servers only, "Fastest available" via `servers/recommended`),
  connect/disconnect, token renewal, WebRTC leak protection, per-site exclusions, account panel, sign-out, light/dark.
- Fail-closed PAC (no DIRECT fallback), no local DNS resolution in the PAC, control plane bypassed so renewal works
  even when the gateway rejects an expired token. Strict extension CSP: pages can only reach the API.
- Release package: `extension/dist/ashlab-vpn-0.1.0.zip` (rebuild with `npm run build`).

No backend changes were needed; it uses the Phase 3 endpoints (`auth/code`, `auth/refresh`, `locations`,
`servers/recommended`, `proxy-tokens`, `me`, `devices`, `auth/logout`).

## Tested

- Unit: 6 tests for the PAC script and exclusion parsing (routing, private ranges, subdomain vs lookalike, no DNS
  lookups, injection attempts).
- **End-to-end** (`extension/test/e2e/run.sh`): headless Chromium with the extension, the Laravel API on the test
  database and the real `ashlab-proxy` gateway. Passes repeatedly: sign-in errors and success; WireGuard-only server
  hidden; access code not stored; PAC + WebRTC policy applied; example.com loaded through the gateway (byte counters
  rise); excluded domain bypasses it; revoked token replaced automatically (2nd `proxy-tokens` call observed);
  **gateway down → navigation fails, no leak**; disconnect clears proxy and WebRTC settings; sign-out clears tokens.
- Leak checks covered: DNS (no local resolution for proxied hosts), WebRTC (policy), fail-open (none).
  Not covered here: a real node on AWS (blocked on AWS access) — run the same flow once `gb-lon-01` exists.

## Website account area and remote control (added 2026-12-07)

- `https://vpn.ashlabtech.ng/` is now a landing page with sign-in by access code (does not use a device slot;
  same per-IP limits as the apps). Live server locations shown are those the extension can use.
- `/account`: download the extension (served only to signed-in users; built by `deploy.sh`), install steps,
  **"Connect this browser"** (one-time 5-minute link token → `POST /api/v1/auth/link`, so the code is not typed
  again), an on/off switch and location picker that control the extension, devices (sign out) and 30-day data total.
  If `ASHLAB_EXTENSION_STORE_URL` is set, an "Add to Chrome" link replaces the zip download.
- How the page talks to the extension: a content script (`extension/src/bridge.js`) injected **only** on the
  Ashlab site relays a fixed set of actions (status, locations, connect, disconnect, link) to the service worker,
  which re-checks the sender origin. Other websites cannot control it (covered by the e2e test).
- The account session ends immediately if the code is suspended, revoked, expired or regenerated.
- First admin: `AdminUserSeeder` (from `ASHLAB_ADMIN_EMAIL`), run by `deploy.sh` when that variable is set.

Tests: backend now **51 tests / 599 assertions**; browser e2e adds website sign-in → link → switch on → traffic via
gateway → switch off, and a foreign site trying to control the extension (ignored).

## Needs from you

- Chrome Web Store developer account to publish the unlisted beta (`extension/README.md` → Publishing).
