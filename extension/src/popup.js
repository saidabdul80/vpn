// Popup: talks only to the service worker (no network access of its own).
const $ = (id) => document.getElementById(id);
let st = null;
let locations = [];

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

function render() {
    if (!st.signedIn) {
        show('signin');
        showError(st.lastError);
        return;
    }
    if (!$('view-settings').hidden) return;
    show('main');
    const c = st.connection;
    $('status').classList.toggle('on', !!c);
    $('status-title').textContent = c ? `Connected · ${c.server.city}` : 'Not connected';
    $('status-sub').textContent = c ? `${flag(c.server.country)} Browser traffic exits via ${c.server.id}` : 'Your browser uses your normal connection.';
    $('toggle').textContent = c ? 'Disconnect' : 'Connect';
    $('toggle').className = c ? 'secondary wide big' : 'primary wide big';
    $('blocked').hidden = !st.proxyBlocked;
    showError(st.lastError);
    renderLocations();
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
    for (const c of locations) {
        const cities = c.cities.filter((city) => !q || c.name.toLowerCase().includes(q) || city.name.toLowerCase().includes(q) || c.code.toLowerCase() === q);
        for (const city of cities) {
            const best = [...city.servers].sort((a, b) => ['low', 'medium', 'high'].indexOf(a.load) - ['low', 'medium', 'high'].indexOf(b.load))[0];
            item(`${city.name}, ${c.name}`, best.load === 'high' ? 'Busy' : '', c.code,
                () => connectTo({ serverId: best.id }), current && city.servers.some((s) => s.id === current.id));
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

async function connectTo(args) {
    $('toggle').disabled = true;
    $('toggle').textContent = 'Connecting…';
    try {
        st = await send('connect', args);
    } catch (e) {
        st = await send('state');
        st.lastError = e.message;
    }
    $('toggle').disabled = false;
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
    const dl = $('account');
    dl.replaceChildren();
    const row = (k, v) => { const dt = document.createElement('dt'); dt.textContent = k; const dd = document.createElement('dd'); dd.textContent = v; dl.append(dt, dd); };
    try {
        const { me } = await send('account');
        row('Access', me.label);
        row('Expires', me.expires_at ? new Date(me.expires_at).toLocaleDateString() : 'Never');
        row('Devices', `${me.devices_in_use} of ${me.device_limit}`);
        row('This browser', me.current_device.name);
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
    if (st.signedIn) loadLocations();
})();
