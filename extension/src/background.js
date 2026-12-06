// Ashlab VPN service worker: sign-in, location list, proxy connection, token renewal, proxy auth.
import { API_BASE, PROXY_RENEW_BEFORE_MS } from './config.js';
import { ApiError, SignedOut, call, clearAuth, isSignedIn, signIn, signInWithLink, signOut } from './api.js';
import { buildPac, parseExclusions } from './pac.js';

const local = chrome.storage.local;
const session = chrome.storage.session;
const API_HOST = new URL(API_BASE).hostname;

// ---- Proxy authentication -------------------------------------------------------------------
// Registered at top level so Chrome wakes the worker for proxy challenges.
const attempts = new Map(); // requestId -> number of credential attempts

chrome.webRequest.onAuthRequired.addListener((details, callback) => {
    if (!details.isProxy) return callback({});
    proxyCredentials(details).then(callback, (e) => {
        console.warn('proxy auth failed', e);
        callback({ cancel: true });
    });
}, { urls: ['<all_urls>'] }, ['asyncBlocking']);

chrome.webRequest.onCompleted.addListener((d) => attempts.delete(d.requestId), { urls: ['<all_urls>'] });
chrome.webRequest.onErrorOccurred.addListener((d) => attempts.delete(d.requestId), { urls: ['<all_urls>'] });

async function proxyCredentials(details) {
    const { connection } = await local.get('connection');
    if (!connection || details.challenger?.host !== connection.proxy.host) {
        console.warn('proxy challenge not for us', details.challenger, connection?.proxy);
        return { cancel: true };
    }
    const n = (attempts.get(details.requestId) || 0) + 1;
    attempts.set(details.requestId, n);
    // Second challenge for the same request: the token was rejected (expired or revoked). Get a new one once.
    const p = await proxyToken({ force: n === 2 });
    if (!p || n > 2) {
        await setError('The VPN server rejected this browser. Reconnect or sign in again.');
        return { cancel: true };
    }
    return { authCredentials: { username: 'token', password: p.token } };
}

// ---- Connection -----------------------------------------------------------------------------

/** A valid proxy token for the current server, renewed when close to expiry. */
let renewing = null;
async function proxyToken({ force = false } = {}) {
    const { connection } = await local.get('connection');
    if (!connection) return null;
    const { proxy } = await session.get('proxy');
    if (!force && proxy && proxy.server === connection.server.id && proxy.expires_at - Date.now() > PROXY_RENEW_BEFORE_MS) return proxy;
    if (!renewing) {
        renewing = (async () => {
            try {
                const r = await call('POST', 'proxy-tokens', { server_id: connection.server.id });
                const p = { token: r.token, expires_at: Date.parse(r.expires_at), server: connection.server.id };
                await session.set({ proxy: p });
                if (r.proxy.host !== connection.proxy.host || r.proxy.port !== connection.proxy.port) {
                    connection.proxy = { host: r.proxy.host, port: r.proxy.port };
                    await local.set({ connection });
                    await applyProxy(connection);
                }
                return p;
            } catch (e) {
                if (e instanceof SignedOut) {
                    await disconnect('Your session ended. Enter your access code again.');
                } else if (e instanceof ApiError && e.status === 404) {
                    await setError('This server is no longer available. Choose another location.');
                } else {
                    await setError(e.message);
                }
                return proxy && proxy.expires_at > Date.now() ? proxy : null;
            }
        })().finally(() => (renewing = null));
    }
    return renewing;
}

async function applyProxy(connection) {
    const { settings = {} } = await local.get('settings');
    const bypass = [API_HOST, ...(settings.exclusions || [])];
    await chrome.proxy.settings.set({
        value: { mode: 'pac_script', pacScript: { data: buildPac({ ...connection.proxy, bypass }), mandatory: true } },
        scope: 'regular',
    });
    if (settings.webrtc !== false) {
        await chrome.privacy.network.webRTCIPHandlingPolicy.set({ value: 'disable_non_proxied_udp' });
    } else {
        await chrome.privacy.network.webRTCIPHandlingPolicy.clear({});
    }
}

/** Connect to a server id, or pick the best server (optionally in a country) when id is null. */
async function connect({ serverId = null, country = null } = {}) {
    let server;
    if (serverId) {
        const { data } = await call('GET', 'locations');
        for (const c of data) for (const city of c.cities) for (const s of city.servers) if (s.id === serverId) server = s;
    } else {
        const q = country ? `?country=${encodeURIComponent(country)}` : '';
        const { data } = await call('GET', 'servers/recommended' + q);
        server = data.find((s) => (s.features || []).includes('browser_proxy'));
    }
    if (!server || !(server.features || []).includes('browser_proxy')) {
        throw new Error(country ? 'No browser servers are available in that country right now.' : 'No browser servers are available right now.');
    }
    const r = await call('POST', 'proxy-tokens', { server_id: server.id });
    const connection = {
        server: { id: server.id, country: server.country, city: server.city },
        proxy: { host: r.proxy.host, port: r.proxy.port },
        since: Date.now(),
        choice: { serverId, country },
    };
    await session.set({ proxy: { token: r.token, expires_at: Date.parse(r.expires_at), server: server.id } });
    await local.set({ connection, lastError: null, lastChoice: { serverId, country } });
    await applyProxy(connection);
    await chrome.alarms.create('renew-proxy-token', { periodInMinutes: 5 });
    await updateBadge();
    return connection;
}

async function disconnect(reason = null) {
    await chrome.proxy.settings.clear({ scope: 'regular' });
    await chrome.privacy.network.webRTCIPHandlingPolicy.clear({});
    await chrome.alarms.clear('renew-proxy-token');
    await session.remove('proxy');
    await local.set({ connection: null, lastError: reason });
    await updateBadge();
}

async function setError(message) {
    await local.set({ lastError: message });
    await updateBadge();
}

async function updateBadge() {
    const { connection, lastError } = await local.get(['connection', 'lastError']);
    const on = !!connection;
    await chrome.action.setIcon({ path: on ? { 16: '/icons/16.png', 32: '/icons/32.png' } : { 16: '/icons/16-off.png', 32: '/icons/32-off.png' } });
    await chrome.action.setBadgeText({ text: on && lastError ? '!' : '' });
    await chrome.action.setBadgeBackgroundColor({ color: '#d97706' });
    await chrome.action.setTitle({ title: on ? `Ashlab VPN — connected to ${connection.server.city}` : 'Ashlab VPN — not connected' });
}

chrome.proxy.onProxyError.addListener(async (e) => {
    const { connection } = await local.get('connection');
    if (connection && e.fatal !== false) await setError(`Proxy error: ${e.error}`);
});

chrome.alarms.onAlarm.addListener(async (a) => {
    if (a.name === 'renew-proxy-token') await proxyToken();
});

// Chrome keeps proxy settings across restarts; make sure state and settings still agree.
async function reconcile() {
    const { connection } = await local.get('connection');
    if (connection && !(await isSignedIn())) return disconnect();
    if (!connection) {
        const { levelOfControl, value } = await chrome.proxy.settings.get({});
        if (levelOfControl === 'controlled_by_this_extension' && value.mode !== 'system') await chrome.proxy.settings.clear({ scope: 'regular' });
        return updateBadge();
    }
    await applyProxy(connection);
    await chrome.alarms.create('renew-proxy-token', { periodInMinutes: 5 });
    await proxyToken();
    await updateBadge();
}
chrome.runtime.onStartup.addListener(reconcile);
chrome.runtime.onInstalled.addListener(reconcile);

// ---- Popup messages -------------------------------------------------------------------------

async function state() {
    const { connection, lastError, device, access, lastChoice, settings = {} } = await local.get(['connection', 'lastError', 'device', 'access', 'lastChoice', 'settings']);
    const { levelOfControl } = await chrome.proxy.settings.get({});
    return {
        signedIn: await isSignedIn(), connection, lastError, device, access, lastChoice: lastChoice || {},
        settings: { exclusions: settings.exclusions || [], webrtc: settings.webrtc !== false },
        // Another extension controls the proxy: ours cannot take effect.
        proxyBlocked: levelOfControl === 'controlled_by_other_extensions' || levelOfControl === 'not_controllable',
    };
}

const handlers = {
    state,
    async signIn({ code }) {
        await signIn(code);
        return state();
    },
    async signOut() {
        await disconnect();
        await signOut();
        return state();
    },
    async locations() {
        const { data } = await call('GET', 'locations');
        // Only servers that run the browser proxy are useful here.
        return data.map((c) => ({ ...c, cities: c.cities.map((city) => ({ ...city, servers: city.servers.filter((s) => (s.features || []).includes('browser_proxy')) }))
            .filter((city) => city.servers.length) })).filter((c) => c.cities.length);
    },
    async connect(args) {
        await connect(args);
        return state();
    },
    async disconnect() {
        await disconnect();
        return state();
    },
    async saveSettings({ exclusionsText, webrtc }) {
        const { domains, invalid } = parseExclusions(exclusionsText);
        const { settings = {} } = await local.get('settings');
        await local.set({ settings: { ...settings, exclusions: domains, webrtc: !!webrtc } });
        const { connection } = await local.get('connection');
        if (connection) await applyProxy(connection);
        return { ...(await state()), invalid };
    },
    async account() {
        const [me, devices] = await Promise.all([call('GET', 'me'), call('GET', 'devices')]);
        return { me, devices: devices.data };
    },
};

// Requests from the Ashlab website, relayed by bridge.js. Only that origin, only these actions.
const portalHandlers = {
    async status() {
        const s = await state();
        return { signedIn: s.signedIn, deviceId: s.device?.id || null, connection: s.connection, lastError: s.lastError,
            proxyBlocked: s.proxyBlocked, version: chrome.runtime.getManifest().version };
    },
    locations: handlers.locations,
    async connect(args) {
        await connect({ serverId: typeof args.serverId === 'string' ? args.serverId : null, country: typeof args.country === 'string' ? args.country : null });
        return portalHandlers.status();
    },
    async disconnect() {
        await disconnect();
        return portalHandlers.status();
    },
    async link({ token, replace }) {
        if (typeof token !== 'string' || !token.startsWith('ashl_')) throw new Error('Invalid sign-in link.');
        if (await isSignedIn()) {
            if (!replace) return portalHandlers.status();
            await disconnect();
            await signOut();
        }
        await signInWithLink(token);
        await local.set({ lastError: null });
        return portalHandlers.status();
    },
};

function fromPortal(sender) {
    return sender.id === chrome.runtime.id && !!sender.tab && sender.origin === new URL(API_BASE).origin && sender.frameId === 0;
}

chrome.runtime.onMessage.addListener((msg, sender, reply) => {
    if (sender.id !== chrome.runtime.id) return false;
    const portal = msg?.type === 'portal';
    if (portal && !fromPortal(sender)) return false;
    // Popup/settings messages come from the extension's own pages only, never from content scripts.
    if (!portal && sender.origin !== `chrome-extension://${chrome.runtime.id}` && !(sender.url || '').startsWith(`chrome-extension://${chrome.runtime.id}/`)) return false;
    const fn = portal ? portalHandlers[msg.action] : handlers[msg?.type];
    if (!fn) return false;
    fn(msg.args || {})
        .then((data) => reply({ ok: true, data }))
        .catch(async (e) => {
            if (e instanceof SignedOut) {
                await disconnect('Your session ended. Enter your access code again.');
                await clearAuth();
            }
            reply({ ok: false, error: e instanceof SignedOut ? 'Your session ended. Enter your access code again.' : e.message, status: e.status });
        });
    return true;
});
