// Popup: talks only to the service worker (no network access of its own).
const $ = (id) => document.getElementById(id);
let st = null;
let locations = [];
let privacy = { settings: null, routes: [] };

async function send(type, args) {
    const r = await chrome.runtime.sendMessage({ type, args });
    if (!r?.ok) throw Object.assign(new Error(r?.error || 'Something went wrong.'), { status: r?.status });
    return r.data;
}

function flag(cc) {
    return cc && cc.length === 2 ? String.fromCodePoint(...[...cc.toUpperCase()].map((c) => 0x1f1a5 + c.charCodeAt(0))) : '🌐';
}

function show(view) {
    for (const v of ['signin', 'main', 'settings']) $(`view-${v}`).hidden = v !== view;
    $('settings-btn').hidden = !st?.signedIn || view === 'settings';
}

function showError(msg) {
    $('error').textContent = msg || '';
    $('error').hidden = !msg;
}

let billingChecked = false;
async function loadBilling() {
    if (billingChecked) return;
    billingChecked = true;
    const b = await send('billing').catch(() => ({ enabled: false }));
    if (!b.enabled) return;
    $('pricing-link').href = b.pricingUrl;
    $('recover-link').href = b.recoverUrl;
    $('get-code').hidden = false;
}

function render() {
    if (!st.signedIn) {
        show('signin');
        loadBilling();
        showError(st.lastError);
        return;
    }
    if (!$('view-settings').hidden) return;
    show('main');
    const c = st.connection;
    $('status').classList.toggle('on', !!c);
    $('status-title').textContent = c ? (c.route ? `Double VPN · ${c.route.exit.city}` : `Connected · ${c.server.city}`) : 'Not connected';
    $('status-sub').textContent = !c ? 'Your browser uses your normal connection.'
        : c.route ? `${flag(c.route.entry.country)} ${c.route.entry.city} → ${flag(c.route.exit.country)} ${c.route.exit.city}`
        : c.server.dedicatedIp ? `${flag(c.server.country)} Your dedicated IP ${c.server.dedicatedIp}`
        : `${flag(c.server.country)} Browser traffic exits via ${c.server.id}`;
    $('toggle').setAttribute('aria-label', c ? 'Disconnect' : 'Connect');
    $('toggle').title = c ? 'Disconnect' : 'Connect';
    $('status').classList.remove('busy');
    $('blocked').hidden = !st.proxyBlocked;
    showError(st.lastError);
    renderLocations();
    renderRoutes();
}

function renderLocations() {
    const q = $('search').value.trim().toLowerCase();
    const ul = $('locations');
    ul.replaceChildren();
    const current = st.connection?.server;
    const item = (label, meta, cc, onClick, isCurrent) => {
        const li = document.createElement('li');
        const b = document.createElement('button');
        b.className = 'loc' + (isCurrent ? ' current' : '');
        const f = document.createElement('span'); f.className = 'flag'; f.textContent = cc === '*' ? '⚡' : flag(cc);
        const n = document.createElement('span'); n.className = 'name'; n.textContent = label;
        const m = document.createElement('span'); m.className = 'meta'; m.textContent = meta;
        b.append(f, n, m);
        b.addEventListener('click', onClick);
        li.append(b);
        ul.append(li);
    };
    if (!q) item('Fastest available', 'Auto', '*', () => connectTo({}), false);
    let shown = 0;
    const isDedicated = (s) => (s.features || []).includes('dedicated_ip');
    // The customer's own dedicated IPs come first.
    for (const c of locations) for (const city of c.cities) for (const s of city.servers.filter(isDedicated)) {
        if (q && !`${c.name} ${city.name} dedicated`.toLowerCase().includes(q)) continue;
        item(`Dedicated IP · ${city.name}`, s.dedicated_ip || '', c.code, () => connectTo({ serverId: s.id }), current?.id === s.id && !st.connection?.route);
        shown++;
    }
    for (const c of locations) {
        const cities = c.cities.filter((city) => city.servers.some((s) => !isDedicated(s)))
            .filter((city) => !q || c.name.toLowerCase().includes(q) || city.name.toLowerCase().includes(q) || c.code.toLowerCase() === q);
        for (const city of cities) {
            const best = city.servers.filter((s) => !isDedicated(s)).sort((a, b) => ['low', 'medium', 'high'].indexOf(a.load) - ['low', 'medium', 'high'].indexOf(b.load))[0];
            item(`${city.name}, ${c.name}`, best.load === 'high' ? 'Busy' : '', c.code,
                () => connectTo({ serverId: best.id }), current && !st.connection?.route && city.servers.some((s) => s.id === current.id && !isDedicated(s)));
            shown++;
        }
    }
    if (!shown && (q || !locations.length)) {
        const li = document.createElement('li');
        li.className = 'muted small pad';
        li.textContent = q ? 'No matching locations.' : 'No locations are available right now.';
        ul.append(li);
    }
}

function renderRoutes() {
    const ul = $('routes');
    ul.replaceChildren();
    const routes = privacy.routes || [];
    $('dvpn').hidden = !routes.length;
    for (const r of routes) {
        const li = document.createElement('li');
        const b = document.createElement('button');
        b.className = 'loc' + (st.connection?.route?.id === r.id ? ' current' : '');
        const f = document.createElement('span'); f.className = 'flag'; f.textContent = flag(r.exit.country);
        const n = document.createElement('span'); n.className = 'name'; n.textContent = `${r.entry.city} → ${r.exit.city}`;
        const m = document.createElement('span'); m.className = 'meta'; m.textContent = `${flag(r.entry.country)}→${flag(r.exit.country)}`;
        b.append(f, n, m);
        b.addEventListener('click', () => connectTo({ routeId: r.id }));
        li.append(b);
        ul.append(li);
    }
}

async function loadPrivacy() {
    try {
        privacy = await send('privacy');
    } catch {
        privacy = { settings: null, routes: [] };
    }
    renderRoutes();
}

function renderThreatProtection() {
    const tp = privacy.settings?.threat_protection;
    $('tp').hidden = !tp?.available;
    if (!tp?.available) return;
    const box = $('tp-options');
    box.replaceChildren();
    for (const cat of tp.categories) {
        const label = document.createElement('label');
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.value = cat.id;
        input.checked = tp.enabled.includes(cat.id);
        input.addEventListener('change', saveThreatProtection);
        label.append(input, document.createTextNode(cat.label));
        box.append(label);
    }
}

async function saveThreatProtection() {
    const inputs = [...$('tp-options').querySelectorAll('input')];
    const categories = inputs.filter((i) => i.checked).map((i) => i.value);
    inputs.forEach((i) => (i.disabled = true));
    $('tp-status').textContent = 'Saving…';
    try {
        const settings = await send('setThreatProtection', { categories });
        privacy.settings = settings;
        $('tp-status').textContent = categories.length ? 'On. Takes effect in a few seconds.' : 'Off.';
    } catch (e) {
        $('tp-status').textContent = e.message;
    }
    renderThreatProtection();
}

async function connectTo(args) {
    $('toggle').disabled = true;
    $('status').classList.add('busy');
    $('status-title').textContent = 'Connecting…';
    try {
        st = await send('connect', args);
    } catch (e) {
        st = await send('state');
        st.lastError = e.message;
    }
    $('toggle').disabled = false;
    $('status').classList.remove('busy');
    render();
}

async function loadLocations() {
    try {
        locations = await send('locations');
    } catch (e) {
        locations = [];
        if (e.status !== 401) showError(e.message);
        st = await send('state');
        if (!st.signedIn) return render();
    }
    renderLocations();
}

// Sign in
$('code').addEventListener('input', (e) => {
    const raw = e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 32);
    e.target.value = raw.match(/.{1,5}/g)?.join('-') || '';
});
$('signin-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    $('signin-submit').disabled = true;
    showError('');
    try {
        st = await send('signIn', { code: $('code').value });
        $('code').value = '';
        render();
        loadLocations();
        loadPrivacy();
    } catch (err) {
        showError(err.status === 403 ? 'This code has reached its device limit. Remove a device in another Ashlab app, or ask for a higher limit.' : err.message);
    }
    $('signin-submit').disabled = false;
});

// Connect / disconnect
$('toggle').addEventListener('click', async () => {
    if (st.connection) {
        st = await send('disconnect');
        render();
    } else {
        await connectTo(st.lastChoice || {});
    }
});
$('search').addEventListener('input', renderLocations);

// Settings
$('settings-btn').addEventListener('click', async () => {
    show('settings');
    showError('');
    $('webrtc').checked = st.settings.webrtc;
    $('exclusions').value = st.settings.exclusions.join('\n');
    $('invalid').hidden = true;
    renderThreatProtection();
    loadPrivacy().then(renderThreatProtection);
    const dl = $('account');
    dl.replaceChildren();
    const row = (k, v) => { const dt = document.createElement('dt'); dt.textContent = k; const dd = document.createElement('dd'); dd.textContent = v; dl.append(dt, dd); };
    try {
        const { me } = await send('account');
        row('Access', me.label);
        row('Expires', me.expires_at ? new Date(me.expires_at).toLocaleDateString() : 'Never');
        row('Devices', `${me.devices_in_use} of ${me.device_limit}`);
        row('This browser', me.current_device.name);
        for (const d of me.dedicated_servers || []) row('Dedicated IP', d.ip || d.id);
    } catch (e) {
        row('Access', st.access?.label || '—');
    }
});
$('back').addEventListener('click', () => { show('main'); render(); });
$('settings-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = await send('saveSettings', { exclusionsText: $('exclusions').value, webrtc: $('webrtc').checked });
    st = r;
    $('exclusions').value = r.settings.exclusions.join('\n');
    $('invalid').hidden = !r.invalid.length;
    $('invalid').textContent = r.invalid.length ? `Ignored (not a domain): ${r.invalid.join(', ')}` : '';
    if (!r.invalid.length) { show('main'); render(); }
});
$('signout').addEventListener('click', async () => {
    st = await send('signOut');
    render();
});

(async () => {
    st = await send('state');
    render();
    if (st.signedIn) {
        loadLocations();
        loadPrivacy();
    }
})();
