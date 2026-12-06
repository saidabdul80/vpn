// Build-time settings. scripts/build.mjs can override API_BASE for local testing.
export const API_BASE = 'https://vpn.ashlabtech.ng';
export const APP_VERSION = '0.1.0';
// Renew the browser-proxy token this long before it expires (tokens live ~60 minutes).
export const PROXY_RENEW_BEFORE_MS = 15 * 60 * 1000;
