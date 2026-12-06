<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import Modal from '../../components/Modal.vue';
import ConfirmDialog from '../../components/ConfirmDialog.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { ago, number } from '../../lib/format';

const props = defineProps({
    lists: Array, categories: Object, compiled: Object, allowlist: String, blocked_total: Number, routes: Array, servers: Array,
});

// ---- Threat Protection lists
const refreshing = ref(false);
const refresh = () => {
    refreshing.value = true;
    router.post('/admin/privacy/blocklists/refresh', {}, { preserveScroll: true, onFinish: () => (refreshing.value = false) });
};
const toggleList = (l) => router.patch(`/admin/privacy/blocklists/${l.id}`, { enabled: !l.enabled }, { preserveScroll: true });

const listModal = ref(false);
const editing = ref(null);
const listForm = useForm({ name: '', category: 'malware', source_url: '', format: 'domains', licence: '', enabled: true });
const openList = (l = null) => {
    editing.value = l;
    listForm.reset();
    listForm.clearErrors();
    if (l) Object.assign(listForm, { name: l.name, category: l.category, source_url: l.source_url, format: l.format, licence: l.licence || '', enabled: l.enabled });
    listModal.value = true;
};
const saveList = () => {
    const opts = { preserveScroll: true, onSuccess: () => (listModal.value = false) };
    editing.value ? listForm.patch(`/admin/privacy/blocklists/${editing.value.id}`, opts) : listForm.post('/admin/privacy/blocklists', opts);
};
const deleting = ref(null);
const deleteList = () => router.delete(`/admin/privacy/blocklists/${deleting.value.id}`, { preserveScroll: true, onFinish: () => (deleting.value = null) });

const allowForm = useForm({ allowlist: props.allowlist });
const saveAllow = () => allowForm.put('/admin/privacy/allowlist', { preserveScroll: true });

const compiledRows = computed(() => Object.entries(props.categories).map(([id, label]) => ({ id, label, c: props.compiled[id] })));

// ---- Double VPN routes
const routeForm = useForm({ entry_server_id: '', exit_server_id: '' });
const addRoute = () => routeForm.post('/admin/privacy/routes', { preserveScroll: true, onSuccess: () => routeForm.reset() });
const toggleRoute = (r) => router.patch(`/admin/privacy/routes/${r.id}`, { active: !r.active }, { preserveScroll: true });
const removingRoute = ref(null);
const removeRoute = () => router.delete(`/admin/privacy/routes/${removingRoute.value.id}`, { preserveScroll: true, onFinish: () => (removingRoute.value = null) });
</script>

<template>
    <Head title="Privacy features" />
    <PageHeader title="Privacy features" subtitle="Threat Protection, Double VPN and Dedicated IP for the browser extension." />

    <div class="space-y-6">
        <!-- Threat Protection -->
        <section class="card">
            <div class="flex flex-wrap items-start justify-between gap-3 px-5 pt-5 pb-3">
                <div>
                    <h2 class="font-semibold">Threat Protection</h2>
                    <p class="mt-1 max-w-2xl text-sm text-slate-500">
                        Nodes refuse browser connections to listed domains (and their subdomains) for users who switched a category on.
                        Lists are downloaded here daily at 03:30 and sent to every node. No browsing data is recorded: only a total count of blocked requests.
                    </p>
                </div>
                <div class="flex gap-2">
                    <button class="btn-secondary" @click="openList()">Add list</button>
                    <button class="btn-primary" :disabled="refreshing" @click="refresh">{{ refreshing ? 'Downloading…' : 'Refresh now' }}</button>
                </div>
            </div>

            <div class="grid gap-4 px-5 pb-4 sm:grid-cols-3">
                <div v-for="r in compiledRows" :key="r.id" class="rounded-lg border border-slate-200 p-3">
                    <div class="text-sm text-slate-500">{{ r.label }}</div>
                    <div class="text-xl font-semibold tabular-nums">{{ r.c ? number(r.c.entries) : '—' }}</div>
                    <div class="text-xs text-slate-500">{{ r.c ? `domains · published ${ago(r.c.compiled_at)}` : 'Nothing published: no enabled list has been downloaded' }}</div>
                </div>
                <div class="rounded-lg border border-slate-200 p-3">
                    <div class="text-sm text-slate-500">Requests blocked</div>
                    <div class="text-xl font-semibold tabular-nums">{{ number(blocked_total) }}</div>
                    <div class="text-xs text-slate-500">all nodes, since each proxy last restarted</div>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50"><tr><th class="th">List</th><th class="th">Category</th><th class="th">Domains</th><th class="th">Updated</th><th class="th">Licence</th><th class="th">Enabled</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="l in lists" :key="l.id">
                            <td class="td">
                                <div class="font-medium text-slate-900">{{ l.name }}</div>
                                <div class="max-w-md truncate font-mono text-xs text-slate-500" :title="l.source_url">{{ l.source_url }}</div>
                                <div v-if="l.last_error" class="text-xs text-red-600">Last download failed: {{ l.last_error }}</div>
                            </td>
                            <td class="td">{{ categories[l.category] || l.category }}</td>
                            <td class="td tabular-nums">{{ l.fetched_at ? number(l.entry_count) : '—' }}</td>
                            <td class="td text-slate-500">{{ l.fetched_at ? ago(l.fetched_at) : 'never' }}</td>
                            <td class="td text-xs">{{ l.licence || '—' }}</td>
                            <td class="td">
                                <button type="button" role="switch" :aria-checked="l.enabled" :aria-label="`Enable ${l.name}`"
                                    :class="['relative inline-flex h-5 w-9 rounded-full transition', l.enabled ? 'bg-brand-600' : 'bg-slate-300']" @click="toggleList(l)">
                                    <span :class="['absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition', l.enabled ? 'left-4.5' : 'left-0.5']" />
                                </button>
                            </td>
                            <td class="td text-right whitespace-nowrap">
                                <button class="text-sm text-brand-600 hover:underline" @click="openList(l)">Edit</button>
                                <button class="ml-3 text-sm text-red-600 hover:underline" @click="deleting = l">Delete</button>
                            </td>
                        </tr>
                        <tr v-if="!lists.length"><td colspan="7" class="td py-8 text-center text-slate-500">No lists. Add one to enable Threat Protection.</td></tr>
                    </tbody>
                </table>
            </div>

            <form class="border-t border-slate-200 p-5" @submit.prevent="saveAllow">
                <label class="label" for="allow">Allow-list</label>
                <p class="mb-2 text-xs text-slate-500">Domains that are never blocked, one per line (subdomains included). Use this for false positives. If a parent domain is on a list, allow the parent.</p>
                <textarea id="allow" v-model="allowForm.allowlist" rows="4" class="input font-mono text-xs" placeholder="example.com" />
                <p v-if="allowForm.errors.allowlist" class="field-error">{{ allowForm.errors.allowlist }}</p>
                <div class="mt-2 flex justify-end"><button class="btn-secondary" :disabled="allowForm.processing || !allowForm.isDirty">Save allow-list</button></div>
            </form>
        </section>

        <!-- Double VPN -->
        <section class="card">
            <div class="px-5 pt-5 pb-3">
                <h2 class="font-semibold">Double VPN routes</h2>
                <p class="mt-1 max-w-2xl text-sm text-slate-500">
                    The browser connects to the entry server, which relays everything through the exit server. Websites see the exit server's IP;
                    the exit server sees only the entry server. Each route uses bandwidth on both servers. Dedicated servers cannot be used.
                </p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50"><tr><th class="th">Entry</th><th class="th"></th><th class="th">Exit</th><th class="th">Customers see it</th><th class="th">Active</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="r in routes" :key="r.id">
                            <td class="td"><Link :href="`/admin/servers/${r.entry.id}`" class="font-medium text-brand-600 hover:underline">{{ r.entry.hostname }}</Link> <span class="text-slate-500">{{ r.entry.city }}</span>
                                <div v-if="!r.entry.ipv4" class="text-xs text-amber-700">No public IP yet</div></td>
                            <td class="td text-slate-400">→</td>
                            <td class="td"><Link :href="`/admin/servers/${r.exit.id}`" class="font-medium text-brand-600 hover:underline">{{ r.exit.hostname }}</Link> <span class="text-slate-500">{{ r.exit.city }}</span></td>
                            <td class="td"><StatusBadge :status="r.usable ? 'active' : 'disabled'" /><div v-if="!r.usable && r.active" class="text-xs text-slate-500">One end is offline, unverified or has no proxy</div></td>
                            <td class="td">
                                <button type="button" role="switch" :aria-checked="r.active" :aria-label="`Activate route ${r.public_id}`"
                                    :class="['relative inline-flex h-5 w-9 rounded-full transition', r.active ? 'bg-brand-600' : 'bg-slate-300']" @click="toggleRoute(r)">
                                    <span :class="['absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition', r.active ? 'left-4.5' : 'left-0.5']" />
                                </button>
                            </td>
                            <td class="td text-right"><button class="text-sm text-red-600 hover:underline" @click="removingRoute = r">Delete</button></td>
                        </tr>
                        <tr v-if="!routes.length"><td colspan="6" class="td py-8 text-center text-slate-500">No routes yet.</td></tr>
                    </tbody>
                </table>
            </div>
            <form class="flex flex-wrap items-end gap-3 border-t border-slate-200 p-5" @submit.prevent="addRoute">
                <div class="min-w-48 flex-1"><label class="label" for="r-entry">Entry server</label>
                    <select id="r-entry" v-model="routeForm.entry_server_id" class="input"><option value="" disabled>Choose…</option>
                        <option v-for="s in servers" :key="s.id" :value="s.id">{{ s.hostname }} · {{ s.city }}</option></select>
                    <p v-if="routeForm.errors.entry_server_id" class="field-error">{{ routeForm.errors.entry_server_id }}</p></div>
                <div class="min-w-48 flex-1"><label class="label" for="r-exit">Exit server</label>
                    <select id="r-exit" v-model="routeForm.exit_server_id" class="input"><option value="" disabled>Choose…</option>
                        <option v-for="s in servers" :key="s.id" :value="s.id" :disabled="s.id === routeForm.entry_server_id">{{ s.hostname }} · {{ s.city }}</option></select>
                    <p v-if="routeForm.errors.exit_server_id" class="field-error">{{ routeForm.errors.exit_server_id }}</p></div>
                <button class="btn-primary" :disabled="routeForm.processing || !routeForm.entry_server_id || !routeForm.exit_server_id">Add route</button>
            </form>
        </section>

        <section class="card p-5">
            <h2 class="font-semibold">Dedicated IP</h2>
            <p class="mt-1 text-sm text-slate-500">Open a server and use its <em>Dedicated IP</em> panel to reserve it for one access code. Each dedicated IP is a separate Lightsail instance you pay for.</p>
        </section>
    </div>

    <Modal :open="listModal" :title="editing ? 'Edit list' : 'Add list'" @close="listModal = false">
        <form id="list-form" class="space-y-3" @submit.prevent="saveList">
            <div><label class="label" for="l-name">Name</label><input id="l-name" v-model="listForm.name" class="input"><p v-if="listForm.errors.name" class="field-error">{{ listForm.errors.name }}</p></div>
            <div class="grid grid-cols-2 gap-3">
                <div><label class="label" for="l-cat">Category</label><select id="l-cat" v-model="listForm.category" class="input"><option v-for="(label, id) in categories" :key="id" :value="id">{{ label }}</option></select></div>
                <div><label class="label" for="l-fmt">Format</label><select id="l-fmt" v-model="listForm.format" class="input"><option value="domains">One domain per line</option><option value="hosts">Hosts file (0.0.0.0 domain)</option></select></div>
            </div>
            <div><label class="label" for="l-url">Source URL (https)</label><input id="l-url" v-model="listForm.source_url" class="input font-mono text-xs"><p v-if="listForm.errors.source_url" class="field-error">{{ listForm.errors.source_url }}</p></div>
            <div><label class="label" for="l-lic">Licence</label><input id="l-lic" v-model="listForm.licence" class="input" placeholder="e.g. MIT, GPL-3.0">
                <p class="mt-1 text-xs text-slate-500">Check that the list's licence allows use in a commercial service.</p></div>
        </form>
        <template #footer>
            <button class="btn-secondary" @click="listModal = false">Cancel</button>
            <button class="btn-primary" form="list-form" :disabled="listForm.processing">{{ listForm.processing ? 'Downloading…' : 'Save' }}</button>
        </template>
    </Modal>
    <ConfirmDialog :open="!!deleting" title="Delete list" :message="deleting ? `Delete “${deleting.name}”? Its domains stop being blocked once nodes update.` : ''"
        confirm-label="Delete" danger @close="deleting = null" @confirm="deleteList" />
    <ConfirmDialog :open="!!removingRoute" title="Delete route" :message="removingRoute ? `Delete ${removingRoute.public_id}? Browsers using it are disconnected when their token renews.` : ''"
        confirm-label="Delete" danger @close="removingRoute = null" @confirm="removeRoute" />
</template>
