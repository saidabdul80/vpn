<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import ConfirmDialog from '../../components/ConfirmDialog.vue';
import SubscriptionCard from '../../components/SubscriptionCard.vue';
import { detect, onPresence, request } from '../../lib/extension';
import { ago, bytes, date, flag, platform } from '../../lib/format';

const props = defineProps({ access: Object, devices: Array, usage: Object, extension: Object, billing: Object });

// ---- Extension state --------------------------------------------------------------------------
const ext = ref('checking'); // checking | missing | ready
const status = ref(null);
const locations = ref([]);
const choice = ref('');
const busy = ref('');
const error = ref('');
let timer = null;

const deviceIds = computed(() => props.devices.map((d) => d.id));
const linkedHere = computed(() => status.value?.signedIn && deviceIds.value.includes(status.value.deviceId));
const otherCode = computed(() => status.value?.signedIn && !linkedHere.value);
const connected = computed(() => !!status.value?.connection);

async function refresh() {
    try {
        status.value = await request('status');
        ext.value = 'ready';
        if (linkedHere.value && !locations.value.length) loadLocations();
    } catch (e) {
        if (e.timeout) ext.value = 'missing';
    }
}

async function loadLocations() {
    try {
        locations.value = await request('locations');
    } catch (e) {
        error.value = e.message;
    }
}

function csrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function linkBrowser(replace = false) {
    busy.value = 'link';
    error.value = '';
    try {
        const r = await fetch('/account/extension-link', {
            method: 'POST', credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
        });
        const body = await r.json().catch(() => ({}));
        if (r.status === 401) return router.visit('/');
        if (!r.ok) throw new Error(body.message || 'Could not create a sign-in link.');
        status.value = await request('link', { token: body.link_token, replace });
        router.reload({ only: ['devices'] });
        await loadLocations();
    } catch (e) {
        error.value = e.status === 403 ? 'All your device slots are in use. Sign out a device below, then try again.' : e.message;
    }
    busy.value = '';
}

function choiceArgs() {
    const [kind, value] = choice.value.split(':');
    return kind === 'server' ? { serverId: value } : kind === 'country' ? { country: value } : {};
}

async function toggle() {
    busy.value = 'toggle';
    error.value = '';
    try {
        status.value = await request(connected.value ? 'disconnect' : 'connect', connected.value ? {} : choiceArgs());
    } catch (e) {
        error.value = e.message;
    }
    busy.value = '';
}

// Changing location while switched on moves the browser straight to the new server.
watch(choice, async () => {
    if (!connected.value || busy.value) return;
    busy.value = 'toggle';
    error.value = '';
    try {
        status.value = await request('connect', choiceArgs());
    } catch (e) {
        error.value = e.message;
    }
    busy.value = '';
});

onMounted(async () => {
    const found = await detect();
    ext.value = found ? 'ready' : 'missing';
    if (found) await refresh();
    timer = setInterval(() => document.visibilityState === 'visible' && ext.value === 'ready' && refresh(), 3000);
});
const off = onPresence(() => { if (ext.value !== 'ready') refresh(); });
onBeforeUnmount(() => { clearInterval(timer); off(); });

const reloadPage = () => window.location.reload();

// ---- Devices ----------------------------------------------------------------------------------
const removing = ref(null);
const removeDevice = () => router.delete(`/account/devices/${removing.value.id}`, {
    preserveScroll: true, onFinish: () => (removing.value = null), onSuccess: () => refresh(),
});
const total = computed(() => Number(props.usage?.rx || 0) + Number(props.usage?.tx || 0));
const slotsFree = computed(() => props.access.device_limit - props.devices.length);
</script>

<template>
    <Head title="Your account" />
    <div class="mb-8">
        <h1 class="text-2xl font-semibold tracking-tight">Your account</h1>
        <p class="mt-1 text-sm text-slate-500">{{ access.label }} · code ending {{ access.hint }} · {{ access.expires_at ? `valid until ${date(access.expires_at)}` : 'no expiry' }}</p>
    </div>

    <div class="grid gap-6 lg:grid-cols-5">
        <!-- Extension -->
        <section class="card p-6 lg:col-span-3" aria-labelledby="ext-title">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="ext-title" class="text-lg font-semibold">Chrome extension</h2>
                    <p class="mt-1 text-sm text-slate-500">Protects Chrome's traffic. Other apps on your computer use your normal connection.</p>
                </div>
                <span v-if="ext === 'ready' && status?.version" class="shrink-0 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">v{{ status.version }}</span>
            </div>

            <p v-if="error" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</p>

            <div v-if="ext === 'checking'" class="mt-6 text-sm text-slate-500">Looking for the extension…</div>

            <!-- Not installed -->
            <div v-else-if="ext === 'missing'" class="mt-6">
                <template v-if="extension.store_url">
                    <a :href="extension.store_url" target="_blank" rel="noopener" class="btn-primary py-2.5">Add to Chrome</a>
                    <p class="mt-3 text-sm text-slate-500">After installing, reload this page.</p>
                </template>
                <template v-else>
                    <a v-if="extension.download" href="/account/extension/download" class="btn-primary py-2.5">Download for Chrome{{ extension.version ? ` (v${extension.version})` : '' }}</a>
                    <p v-else class="text-sm text-amber-700">The download isn't available yet. Please check back soon.</p>
                    <ol class="mt-5 list-decimal space-y-2 pl-5 text-sm text-slate-700">
                        <li>Download the file, then <strong>extract it</strong>: on Windows right-click it → <strong>Extract All</strong>; on Mac double-click it. This creates an <code class="rounded bg-slate-100 px-1 font-mono text-xs">ashlab-vpn-chrome</code> folder. Chrome can't load the .zip file itself.</li>
                        <li>In Chrome, open <code class="rounded bg-slate-100 px-1 font-mono text-xs">chrome://extensions</code> and switch on <strong>Developer mode</strong> (top right).</li>
                        <li>Click <strong>Load unpacked</strong>, select the <code class="rounded bg-slate-100 px-1 font-mono text-xs">ashlab-vpn-chrome</code> folder (the one containing <code class="rounded bg-slate-100 px-1 font-mono text-xs">manifest.json</code>) and click <strong>Select Folder</strong>. Keep the folder: Chrome runs the extension from it.</li>
                        <li>Come back here and <button class="text-brand-600 underline" @click="reloadPage">reload this page</button>.</li>
                    </ol>
                    <p class="mt-4 text-xs text-slate-500">Chrome only allows one-click installs from the Chrome Web Store. Until Ashlab VPN is listed there, it's installed this way.</p>
                </template>
            </div>

            <!-- Installed -->
            <div v-else class="mt-6">
                <div v-if="status?.proxyBlocked" class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">Another extension controls Chrome's proxy settings. Turn it off to use Ashlab VPN.</div>

                <template v-if="!status?.signedIn || otherCode">
                    <p class="text-sm text-slate-700">
                        <template v-if="otherCode">This browser's extension is signed in with a different access code.</template>
                        <template v-else>The extension is installed. Connect it to your account — no need to type your code again.</template>
                    </p>
                    <button class="btn-primary mt-4 py-2.5" :disabled="busy === 'link' || slotsFree < 1" @click="linkBrowser(otherCode)">
                        {{ busy === 'link' ? 'Connecting…' : otherCode ? 'Use this account instead' : 'Connect this browser' }}
                    </button>
                    <p v-if="slotsFree < 1" class="mt-2 text-sm text-amber-700">All {{ access.device_limit }} device slots are in use. Sign out a device to add this browser.</p>
                </template>

                <template v-else>
                    <div class="flex flex-wrap items-center gap-5">
                        <button :class="['relative inline-flex h-9 w-16 shrink-0 items-center rounded-full transition focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 focus-visible:outline-none',
                                connected ? 'bg-emerald-600' : 'bg-slate-300', busy === 'toggle' ? 'opacity-60' : '']"
                            role="switch" :aria-checked="connected" aria-label="VPN for this browser" :disabled="busy === 'toggle'" @click="toggle">
                            <span :class="['inline-block h-7 w-7 transform rounded-full bg-white shadow transition', connected ? 'translate-x-8' : 'translate-x-1']" />
                        </button>
                        <div>
                            <div class="text-lg font-semibold">{{ busy === 'toggle' ? (connected ? 'Disconnecting…' : 'Connecting…') : connected ? `On · ${status.connection.server.city}` : 'Off' }}</div>
                            <div class="text-sm text-slate-500">
                                <template v-if="connected">{{ flag(status.connection.server.country) }} Chrome's traffic exits via {{ status.connection.server.id }}</template>
                                <template v-else>Chrome uses your normal connection</template>
                            </div>
                        </div>
                    </div>
                    <div class="mt-6">
                        <label class="label" for="loc">Location</label>
                        <select id="loc" v-model="choice" class="input max-w-sm" :disabled="busy === 'toggle'">
                            <option value="">Fastest available</option>
                            <optgroup v-for="c in locations" :key="c.code" :label="c.name">
                                <option :value="`country:${c.code}`">{{ flag(c.code) }} {{ c.name }} — any city</option>
                                <option v-for="city in c.cities" :key="city.id" :value="`server:${city.servers[0].id}`">{{ flag(c.code) }} {{ city.name }}</option>
                            </optgroup>
                        </select>
                        <p class="mt-1 text-xs text-slate-500">{{ connected ? 'Changing it moves this browser right away.' : 'Used when you switch on.' }}</p>
                    </div>
                    <p v-if="status?.lastError" class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ status.lastError }}</p>
                    <p class="mt-6 text-xs text-slate-500">You can also switch it from the Ashlab icon in Chrome's toolbar. Exclusions and WebRTC settings are in the extension's settings.</p>
                </template>
            </div>
        </section>

        <!-- Access -->
        <div class="space-y-6 lg:col-span-2">
            <SubscriptionCard v-if="billing" :billing="billing" />
            <section class="card p-6">
                <div class="flex items-baseline justify-between">
                    <h2 class="text-lg font-semibold">Devices</h2>
                    <span class="text-sm text-slate-500 tabular-nums">{{ devices.length }} of {{ access.device_limit }}</span>
                </div>
                <ul class="mt-3 divide-y divide-slate-100">
                    <li v-for="d in devices" :key="d.id" class="flex items-center justify-between gap-3 py-3">
                        <div class="min-w-0">
                            <div class="truncate text-sm font-medium">{{ d.name }}<span v-if="status?.deviceId === d.id" class="ml-2 rounded bg-brand-50 px-1.5 py-0.5 text-xs text-brand-700">this browser</span></div>
                            <div class="text-xs text-slate-500">{{ platform(d.platform) }} · active {{ ago(d.last_seen_at || d.created_at) }}</div>
                        </div>
                        <button class="shrink-0 text-sm text-red-600 hover:underline" @click="removing = d">Sign out</button>
                    </li>
                    <li v-if="!devices.length" class="py-3 text-sm text-slate-500">No devices yet.</li>
                </ul>
            </section>
            <section class="card p-6">
                <h2 class="text-lg font-semibold">Data used</h2>
                <p class="mt-2 text-3xl font-semibold tabular-nums">{{ bytes(total) }}</p>
                <p class="text-sm text-slate-500">Last 30 days, all devices. Only totals are kept.</p>
            </section>
        </div>
    </div>

    <ConfirmDialog :open="!!removing" title="Sign out device" confirm-label="Sign out" danger
        :message="removing ? `Sign out “${removing.name}”? It frees a device slot. You can sign in on it again later.` : ''"
        @close="removing = null" @confirm="removeDevice" />
</template>
