// Content script, injected only on the Ashlab website (see manifest "content_scripts").
// Relays requests from the account page to the service worker so the page can link and switch the VPN.
(() => {
    const ORIGIN = location.origin;
    const ALLOWED = new Set(['ping', 'status', 'locations', 'connect', 'disconnect', 'link']);
    const version = chrome.runtime.getManifest().version;

    window.addEventListener('message', async (e) => {
        if (e.source !== window || e.origin !== ORIGIN) return;
        const m = e.data;
        if (!m || m.ashlab !== 'page' || typeof m.id !== 'string' || !ALLOWED.has(m.type)) return;
        let reply;
        if (m.type === 'ping') {
            reply = { ok: true, data: { version } };
        } else {
            try {
                reply = await chrome.runtime.sendMessage({ type: 'portal', action: m.type, args: m.args || {} });
            } catch {
                reply = { ok: false, error: 'The extension was updated or restarted. Reload this page.' };
            }
        }
        window.postMessage({ ashlab: 'extension', id: m.id, ...(reply || { ok: false, error: 'No response.' }) }, ORIGIN);
    });
    window.postMessage({ ashlab: 'extension', type: 'hello', version }, ORIGIN);
})();
