# Ashlab VPN — Chrome extension (Manifest V3)

Routes **Chrome's traffic only** through an Ashlab node's HTTPS proxy gateway (`ashlab-proxy`, tcp/8443).
Other apps are not covered; the popup says so.

## How it works

1. Sign in with an access code → `POST /api/v1/auth/code` (platform `chrome`). The code itself is not stored;
   the access token lives in `chrome.storage.session` (memory only), the refresh token in `chrome.storage.local`.
2. Pick a location (or "Fastest available") → `POST /api/v1/proxy-tokens` → a ~60-minute PASETO token for that server.
   Servers without the browser proxy are not offered.
3. A PAC script sends everything to `HTTPS <node>.vpn.ashlabtech.ng:8443` **with no DIRECT fallback**: if the gateway is
   unreachable, pages fail to load instead of leaking (browser kill switch). Local/private destinations, the
   control plane (`vpn.ashlabtech.ng`, so token renewal always works) and user exclusions go direct. The PAC never
   resolves hostnames locally; the node resolves them (no DNS leak for proxied requests).
4. `webRequest.onAuthRequired` answers the gateway's 407 with the token (`username: token`). A rejected token
   (expired/revoked) is replaced once automatically; tokens are renewed 15 minutes before expiry by an alarm.
5. WebRTC leak protection: `webRTCIPHandlingPolicy = disable_non_proxied_udp` while connected (on by default).

6. On the Ashlab website (`vpn.ashlabtech.ng` only) a content script lets the signed-in account page link the
   extension with a one-time token and switch it on/off (`src/bridge.js`). No other site can talk to it.

Permissions: `proxy`, `privacy` (WebRTC), `webRequest` + `webRequestAuthProvider` (proxy auth), `storage`, `alarms`,
host access `<all_urls>` (needed for Chrome to deliver proxy authentication challenges). The only content script runs on the Ashlab website; the extension never reads other pages. Extension pages may only connect to `https://vpn.ashlabtech.ng`.

## Develop and test

```sh
cd extension
npm test                     # PAC / exclusion unit tests (no dependencies)
npm i && npx playwright install chromium
npm run e2e                  # real Chromium + extension + Laravel (test DB) + ashlab-proxy; needs internet
npm run build                # dist/ashlab-vpn-<version>.zip for the Chrome Web Store
```

Load unpacked for manual testing: `chrome://extensions` → Developer mode → Load unpacked → `extension/` (production API)
or `node scripts/build.mjs --api http://127.0.0.1:8099 --out dist-test` and load `dist-test/unpacked`.

The e2e test covers: wrong/right access code, only browser-proxy servers listed, nothing secret stored, connect sets
the PAC and WebRTC policy, traffic measurably crosses the gateway, excluded domains bypass it, a revoked token is
replaced, **fail-closed when the gateway is down**, disconnect restores settings, sign-out clears tokens.

## Publishing (Chrome Web Store, unlisted beta)

Needs a Chrome Web Store developer account. Upload `dist/ashlab-vpn-<version>.zip`, visibility **Unlisted**,
and in the privacy section declare: no browsing data collected; proxy used to route browser traffic; single purpose
"route browser traffic through the user's Ashlab VPN server". Justify `<all_urls>` as required for proxy authentication.
