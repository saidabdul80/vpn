// Talks to the Ashlab Chrome extension through its content script (only injected on this site).
const TIMEOUT = 15000;
let seq = 0;
const pending = new Map();
let presence = null;
const listeners = new Set();

window.addEventListener('message', (e) => {
    if (e.source !== window || e.origin !== location.origin || e.data?.ashlab !== 'extension') return;
    const m = e.data;
    if (m.type === 'hello') {
        presence = { version: m.version };
        listeners.forEach((fn) => fn(presence));
        return;
    }
    const p = pending.get(m.id);
    if (!p) return;
    pending.delete(m.id);
    clearTimeout(p.timer);
    m.ok ? p.resolve(m.data) : p.reject(Object.assign(new Error(m.error || 'The extension did not respond.'), { status: m.status }));
});

export function request(type, args = {}, timeout = TIMEOUT) {
    return new Promise((resolve, reject) => {
        const id = `${Date.now()}-${++seq}`;
        const timer = setTimeout(() => {
            pending.delete(id);
            reject(Object.assign(new Error('The extension did not respond.'), { timeout: true }));
        }, timeout);
        pending.set(id, { resolve, reject, timer });
        window.postMessage({ ashlab: 'page', id, type, args }, location.origin);
    });
}

/** Resolves with { version } if the extension is installed and active on this page, else null. */
export async function detect() {
    if (presence) return presence;
    try {
        presence = await request('ping', {}, 1200);
        return presence;
    } catch {
        return null;
    }
}

export function onPresence(fn) {
    listeners.add(fn);
    return () => listeners.delete(fn);
}
