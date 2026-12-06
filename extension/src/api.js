// Ashlab user API client (runs in the service worker). Tokens never leave extension storage.
import { API_BASE, APP_VERSION } from './config.js';

export class ApiError extends Error {
    constructor(status, message, body) {
        super(message);
        this.status = status;
        this.body = body;
    }
}

export class SignedOut extends Error {}

const local = chrome.storage.local;
const session = chrome.storage.session;

async function raw(method, path, { body, token } = {}) {
    const headers = { Accept: 'application/json' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (token) headers.Authorization = `Bearer ${token}`;
    let res;
    try {
        res = await fetch(API_BASE + '/api/v1/' + path, {
            method, headers, body: body === undefined ? undefined : JSON.stringify(body),
            credentials: 'omit', cache: 'no-store',
        });
    } catch {
        throw new ApiError(0, 'Cannot reach Ashlab VPN. Check your internet connection.');
    }
    if (res.status === 204) return null;
    const json = await res.json().catch(() => ({}));
    if (!res.ok) throw new ApiError(res.status, json.message || `Request failed (${res.status})`, json);
    return json;
}

async function saveTokens(t) {
    await session.set({ access_token: t.access_token, access_expires_at: Date.parse(t.expires_at) });
    await local.set({ refresh_token: t.refresh_token });
}

let refreshing = null;
/** Rotate tokens once even if several calls need it at the same time. */
async function refresh() {
    if (!refreshing) {
        refreshing = (async () => {
            const { refresh_token } = await local.get('refresh_token');
            if (!refresh_token) throw new SignedOut();
            try {
                await saveTokens(await raw('POST', 'auth/refresh', { body: { refresh_token } }));
            } catch (e) {
                if (e instanceof ApiError && (e.status === 401 || e.status === 403 || e.status === 422)) {
                    await clearAuth();
                    throw new SignedOut();
                }
                throw e;
            }
        })().finally(() => (refreshing = null));
    }
    return refreshing;
}

async function accessToken() {
    const { access_token, access_expires_at } = await session.get(['access_token', 'access_expires_at']);
    if (access_token && access_expires_at - Date.now() > 60_000) return access_token;
    await refresh();
    return (await session.get('access_token')).access_token;
}

/** Authenticated call; refreshes once on 401. */
export async function call(method, path, body) {
    let token = await accessToken();
    try {
        return await raw(method, path, { body, token });
    } catch (e) {
        if (!(e instanceof ApiError) || e.status !== 401) throw e;
    }
    await refresh();
    token = (await session.get('access_token')).access_token;
    try {
        return await raw(method, path, { body, token });
    } catch (e) {
        if (e instanceof ApiError && e.status === 401) {
            await clearAuth();
            throw new SignedOut();
        }
        throw e;
    }
}

export async function signIn(code) {
    const r = await raw('POST', 'auth/code', { body: { code, ...(await deviceInfo()) } });
    await saveTokens(r);
    await local.set({ device: r.device, access: r.access });
    return r;
}

/** Sign in with a one-time link token from the website's account page. */
export async function signInWithLink(linkToken) {
    const r = await raw('POST', 'auth/link', { body: { link_token: linkToken, ...(await deviceInfo()) } });
    await saveTokens(r);
    await local.set({ device: r.device, access: r.access });
    return r;
}

async function deviceInfo() {
    const info = await chrome.runtime.getPlatformInfo();
    const os = { win: 'Windows', mac: 'macOS', linux: 'Linux', cros: 'ChromeOS', android: 'Android', openbsd: 'OpenBSD', fuchsia: 'Fuchsia' }[info.os] || info.os;
    return { device_name: `Chrome on ${os}`, platform: 'chrome', app_version: APP_VERSION };
}

export async function signOut() {
    try {
        const { access_token } = await session.get('access_token');
        if (access_token) await raw('POST', 'auth/logout', { token: access_token });
    } catch { /* signing out locally regardless */ }
    await clearAuth();
}

export async function clearAuth() {
    await session.remove(['access_token', 'access_expires_at', 'proxy']);
    await local.remove(['refresh_token', 'device', 'access']);
}

export async function isSignedIn() {
    return !!(await local.get('refresh_token')).refresh_token;
}
