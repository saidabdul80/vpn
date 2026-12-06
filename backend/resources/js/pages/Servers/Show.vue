<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import ConfirmDialog from '../../components/ConfirmDialog.vue';
import CopyButton from '../../components/CopyButton.vue';
import DedicatedIpPanel from '../../components/DedicatedIpPanel.vue';
import LineChart from '../../components/LineChart.vue';
import { SERIES } from '../../lib/colors';
import { ago, dateTime, flag } from '../../lib/format';

const props = defineProps({
    server: Object, checks: Array, metrics: Array, connections_active: Number, runs: Array, manual_command: String, actions: Array, dedicated: Object,
});
const page = usePage();
usePoll(10000, { only: ['server', 'checks', 'metrics', 'connections_active', 'runs'] });

const s = computed(() => props.server);
const allPass = computed(() => props.checks.every((c) => c.ok));
const automatic = computed(() => page.props.provisioner === 'automatic');
const runActive = computed(() => props.runs.some((r) => ['queued', 'running'].includes(r.status)));
const latestRun = computed(() => props.runs[0]);

// Lifecycle progress
const steps = computed(() => {
    const st = s.value.status;
    const live = ['active', 'degraded', 'maintenance', 'disabled'].includes(st) && s.value.verified_at;
    return [
        { label: 'Registered', done: true },
        { label: 'Provisioned', done: !!s.value.ipv4 || s.value.enrolled },
        { label: 'Enrolled', done: s.value.enrolled },
        { label: 'Verified', done: !!s.value.verified_at },
        { label: st === 'active' ? 'Live' : st === 'decommissioned' ? 'Decommissioned' : live ? st[0].toUpperCase() + st.slice(1) : 'Live', done: st === 'active' || st === 'decommissioned' || !!live },
    ];
});

const allowed = {
    verify: ['provisioning', 'verifying', 'degraded'],
    enable: ['maintenance', 'disabled', 'degraded'],
    maintenance: ['active', 'degraded', 'verifying'],
    disable: ['provisioning', 'verifying', 'active', 'degraded', 'maintenance'],
    decommission: ['provisioning', 'verifying', 'maintenance', 'disabled'],
};
const meta = {
    verify: { label: 'Verify & go live', cls: 'btn-primary', msg: 'Runs the go-live checks. If they all pass the server becomes visible to customers.' },
    enable: { label: 'Enable', cls: 'btn-primary', msg: 'Puts the server back into service for customers.' },
    maintenance: { label: 'Maintenance', cls: 'btn-secondary', msg: 'Hides the server and disconnects its clients; their apps reconnect to another server.' },
    disable: { label: 'Disable', cls: 'btn-secondary', msg: 'Takes the server out of service and disconnects its clients.' },
    decommission: { label: 'Decommission', cls: 'btn-danger', msg: 'Permanent. Revokes the agent certificate' },
};
const available = computed(() => props.actions.filter((a) => allowed[a].includes(s.value.status)));

const confirming = ref(null);
const acting = ref(false);
const actionError = ref('');
function run(action, typed) {
    acting.value = true;
    actionError.value = '';
    router.post(`/admin/servers/${s.value.id}/${action}`, action === 'decommission' ? { confirm: typed } : {}, {
        preserveScroll: true,
        onSuccess: () => (confirming.value = null),
        onError: (e) => (actionError.value = e.confirm || Object.values(e)[0]),
        onFinish: () => (acting.value = false),
    });
}
const newToken = () => router.post(`/admin/servers/${s.value.id}/enrollment-token`, {}, { preserveScroll: true });
const provision = () => router.post(`/admin/servers/${s.value.id}/provision`, {}, { preserveScroll: true });

// Enrollment token flashed for this server → show a ready-to-run command.
// Kept locally: the flash is gone after the next (poll) request.
const flashedToken = ref(null);
watch(() => page.props.flash?.secret, (f) => {
    if (f?.type === 'enrollment_token' && f.server_id === s.value.id) flashedToken.value = f.items[0];
}, { immediate: true });
const command = computed(() => (flashedToken.value ? props.manual_command.replace('<enrollment-token>', flashedToken.value) : props.manual_command));

const edit = ref(false);
const form = useForm({
    provider_region: s.value.provider_region || '', provider_zone: s.value.provider_zone || '', bundle_id: s.value.bundle_id || '',
    ipv4: s.value.ipv4 || '', capacity_peers: s.value.capacity_peers, proxy_enabled: s.value.proxy_enabled,
});
const save = () => form.transform((d) => Object.fromEntries(Object.entries(d).map(([k, v]) => [k, v === '' ? null : v])))
    .patch(`/admin/servers/${s.value.id}`, { preserveScroll: true, onSuccess: () => (edit.value = false) });

const health = computed(() => s.value.health || {});
const uptime = computed(() => {
    const u = health.value.uptime_seconds;
    if (!u) return '—';
    const d = Math.floor(u / 86400), h = Math.floor((u % 86400) / 3600);
    return d ? `${d}d ${h}h` : `${h}h ${Math.floor((u % 3600) / 60)}m`;
});
const metricRows = computed(() => props.metrics.map((m) => ({ t: m.recorded_at, cpu: m.cpu_percent, mem: m.memory_percent, peers: m.peers_active })));
const pct = (v) => `${Math.round(v)}%`;
</script>

<template>
    <Head :title="s.hostname" />
    <PageHeader :title="s.hostname" :subtitle="`${flag(s.country)} ${s.city || ''} · ${s.fqdn}`">
        <template #breadcrumb><Link href="/admin/servers" class="text-sm text-slate-500 hover:underline">← Servers</Link></template>
        <StatusBadge :status="s.status" class="self-center" />
        <button v-for="a in available" :key="a" :class="meta[a].cls" :disabled="a === 'verify' && !allPass" @click="confirming = a; actionError = ''">{{ meta[a].label }}</button>
    </PageHeader>

    <!-- Lifecycle -->
    <ol class="card mb-6 flex flex-wrap items-center gap-x-2 gap-y-3 p-4 text-sm" aria-label="Lifecycle">
        <li v-for="(st, i) in steps" :key="st.label" class="flex items-center gap-2">
            <span :class="['flex h-6 w-6 items-center justify-center rounded-full text-xs font-semibold', st.done ? 'bg-emerald-600 text-white' : 'bg-slate-200 text-slate-600']">
                <template v-if="st.done">✓</template><template v-else>{{ i + 1 }}</template>
            </span>
            <span :class="st.done ? 'font-medium text-slate-900' : 'text-slate-500'">{{ st.label }}</span>
            <span v-if="i < steps.length - 1" class="mx-1 h-px w-6 bg-slate-300 sm:w-10" aria-hidden="true" />
        </li>
    </ol>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <!-- Go-live checks -->
            <section v-if="s.status !== 'decommissioned'" class="card p-5">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Go-live checks</h2>
                    <span :class="['text-sm font-medium', allPass ? 'text-emerald-700' : 'text-slate-500']">{{ checks.filter((c) => c.ok).length }} / {{ checks.length }} passing</span>
                </div>
                <ul class="divide-y divide-slate-100">
                    <li v-for="c in checks" :key="c.key" class="flex items-start gap-3 py-2.5">
                        <span :class="['mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs font-bold', c.ok ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700']"
                            :aria-label="c.ok ? 'Pass' : 'Fail'">{{ c.ok ? '✓' : '✕' }}</span>
                        <div class="min-w-0">
                            <div class="text-sm font-medium text-slate-900">{{ c.label }}</div>
                            <div class="text-xs break-words text-slate-500">{{ c.detail }}</div>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Provisioning -->
            <section v-if="['provisioning', 'verifying'].includes(s.status)" class="card p-5">
                <h2 class="font-semibold">Provisioning</h2>
                <template v-if="automatic">
                    <p class="mt-1 text-sm text-slate-600">Creates the Lightsail instance with Terraform, configures it with Ansible and enrolls the agent. Takes about 10 minutes.</p>
                    <button class="btn-primary mt-3" :disabled="runActive || s.status !== 'provisioning'" @click="provision">{{ runActive ? 'Running…' : 'Provision now' }}</button>
                </template>
                <template v-else>
                    <p class="mt-1 text-sm text-slate-600">Run this on the ops host from the repository root, with AWS credentials and the <code>ASHLAB_*</code> settings exported (see <code>infra/scripts/provision-node.sh</code>). The node enrolls itself and this page updates when it reports in.</p>
                    <div class="mt-3 rounded-lg bg-slate-900 p-3">
                        <pre class="overflow-x-auto font-mono text-xs leading-relaxed text-slate-100">{{ command }}</pre>
                        <div class="mt-2 flex justify-end"><CopyButton :text="command" label="Copy command" class="btn py-1 text-xs text-slate-200 hover:bg-white/10" /></div>
                    </div>
                    <p class="mt-3 text-sm text-slate-600">
                        <template v-if="!flashedToken">The command needs a fresh enrollment token (single use, 60 minutes).</template>
                        <template v-else>The token is included above. It is shown only once.</template>
                    </p>
                    <button class="btn-secondary mt-2" @click="newToken">{{ flashedToken ? 'Issue another token' : 'Issue enrollment token' }}</button>
                </template>
            </section>

            <section v-if="runs.length" class="card p-5">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Provisioning runs</h2>
                    <span v-if="latestRun" class="flex items-center gap-2 text-sm"><span class="capitalize">{{ latestRun.kind }}</span><StatusBadge :status="latestRun.status" /></span>
                </div>
                <pre v-if="latestRun?.output" class="max-h-96 overflow-auto rounded-lg bg-slate-900 p-3 font-mono text-xs leading-relaxed text-slate-100">{{ latestRun.output }}</pre>
                <ul class="mt-3 divide-y divide-slate-100 text-sm">
                    <li v-for="r in runs" :key="r.id" class="flex justify-between py-2">
                        <span><span class="capitalize">{{ r.kind }}</span> #{{ r.id }} · {{ r.admin?.name || 'system' }}</span>
                        <span class="flex items-center gap-2 text-slate-500">{{ dateTime(r.created_at) }}<StatusBadge :status="r.status" /></span>
                    </li>
                </ul>
            </section>

            <!-- Metrics -->
            <section class="card p-5">
                <h2 class="mb-1 font-semibold">Load, last 6 hours</h2>
                <p class="mb-3 text-xs text-slate-500">Reported by the node agent every 30 seconds.</p>
                <LineChart title="CPU and memory" :rows="metricRows" :max="100" :format="pct"
                    :series="[{ key: 'cpu', label: 'CPU', color: SERIES[0] }, { key: 'mem', label: 'Memory', color: SERIES[1] }]" />
                <h3 class="mt-6 mb-2 text-sm font-medium text-slate-700">Active peers</h3>
                <LineChart title="Active peers" :rows="metricRows" :height="120" :series="[{ key: 'peers', label: 'Active peers', color: SERIES[0] }]" />
            </section>
        </div>

        <div class="space-y-6">
            <section class="card p-5">
                <h2 class="mb-3 font-semibold">Health</h2>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                    <div><dt class="text-slate-500">Heartbeat</dt><dd class="font-medium">{{ ago(s.last_heartbeat_at) }}</dd></div>
                    <div><dt class="text-slate-500">Uptime</dt><dd class="font-medium">{{ uptime }}</dd></div>
                    <div><dt class="text-slate-500">Connections</dt><dd class="font-medium tabular-nums">{{ connections_active }}</dd></div>
                    <div><dt class="text-slate-500">Peers active</dt><dd class="font-medium tabular-nums">{{ s.peers_active }} / {{ s.capacity_peers }}</dd></div>
                    <div><dt class="text-slate-500">CPU</dt><dd class="font-medium tabular-nums">{{ health.cpu_percent ?? '—' }}{{ health.cpu_percent != null ? '%' : '' }}</dd></div>
                    <div><dt class="text-slate-500">Memory</dt><dd class="font-medium tabular-nums">{{ health.memory_percent ?? '—' }}{{ health.memory_percent != null ? '%' : '' }}</dd></div>
                    <div><dt class="text-slate-500">Config revision</dt><dd class="font-medium tabular-nums">{{ s.applied_revision }} / {{ s.desired_revision }}</dd></div>
                    <div><dt class="text-slate-500">Agent</dt><dd class="font-mono text-xs">{{ s.agent_version || '—' }}</dd></div>
                </dl>
                <div v-if="health.services && Object.keys(health.services).length" class="mt-4">
                    <div class="mb-1 text-sm text-slate-500">Services</div>
                    <ul class="space-y-1 text-sm">
                        <li v-for="(state, name) in health.services" :key="name" class="flex justify-between">
                            <span class="font-mono text-xs">{{ name }}</span>
                            <span :class="state === 'active' ? 'text-emerald-700' : 'text-red-700'">{{ state }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <section class="card p-5">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Details</h2>
                    <button v-if="!edit && s.status !== 'decommissioned'" class="text-sm text-brand-600 hover:underline" @click="edit = true">Edit</button>
                </div>
                <dl v-if="!edit" class="space-y-2.5 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Public IP</dt><dd class="font-mono">{{ s.ipv4 || '—' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Region / zone</dt><dd class="font-mono text-xs">{{ s.provider_region || '—' }} / {{ s.provider_zone || '—' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Bundle</dt><dd class="font-mono text-xs">{{ s.bundle_id || 'default' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">WireGuard</dt><dd class="font-mono text-xs">udp/{{ s.wg_port }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Proxy gateway</dt><dd class="font-mono text-xs">{{ s.proxy_enabled ? `tcp/${s.proxy_port}` : 'off' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Verified</dt><dd>{{ dateTime(s.verified_at) }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Agent cert expires</dt><dd>{{ dateTime(s.agent_cert_expires_at) }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-slate-500">Registered</dt><dd>{{ dateTime(s.created_at) }}</dd></div>
                </dl>
                <form v-else class="space-y-3" @submit.prevent="save">
                    <div><label class="label" for="e-ip">Public IPv4</label><input id="e-ip" v-model="form.ipv4" class="input font-mono"><p v-if="form.errors.ipv4" class="field-error">{{ form.errors.ipv4 }}</p></div>
                    <div class="grid grid-cols-2 gap-3">
                        <div><label class="label" for="e-r">Region</label><input id="e-r" v-model="form.provider_region" class="input font-mono text-xs"><p v-if="form.errors.provider_region" class="field-error">{{ form.errors.provider_region }}</p></div>
                        <div><label class="label" for="e-z">Zone</label><input id="e-z" v-model="form.provider_zone" class="input font-mono text-xs"><p v-if="form.errors.provider_zone" class="field-error">{{ form.errors.provider_zone }}</p></div>
                    </div>
                    <div><label class="label" for="e-b">Bundle</label><input id="e-b" v-model="form.bundle_id" class="input font-mono text-xs"></div>
                    <div><label class="label" for="e-c">Peer capacity</label><input id="e-c" v-model.number="form.capacity_peers" type="number" min="1" class="input"><p v-if="form.errors.capacity_peers" class="field-error">{{ form.errors.capacity_peers }}</p></div>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.proxy_enabled" type="checkbox" class="rounded border-slate-300"> Proxy gateway enabled (Chrome extension)</label>
                    <div class="flex justify-end gap-2"><button type="button" class="btn-secondary" @click="edit = false">Cancel</button><button class="btn-primary" :disabled="form.processing">Save</button></div>
                </form>
            </section>

            <DedicatedIpPanel :server="s" :dedicated="dedicated" />
        </div>
    </div>

    <ConfirmDialog :open="!!confirming" :title="confirming ? meta[confirming].label + ' ' + s.hostname : ''"
        :message="confirming === 'decommission'
            ? `${meta.decommission.msg}, closes all connections and removes the server permanently.${automatic ? ' The Lightsail instance and static IP are destroyed.' : ' Afterwards run infra/scripts/decommission-node.sh to destroy the instance.'}`
            : confirming ? meta[confirming].msg + (['maintenance', 'disable'].includes(confirming) && connections_active ? ` ${connections_active} active connection(s) will be moved.` : '') : ''"
        :confirm-label="confirming ? meta[confirming].label : ''" :danger="confirming === 'decommission'"
        :type-to-confirm="confirming === 'decommission' ? s.hostname : undefined" :processing="acting" :error="actionError"
        @close="confirming = null" @confirm="(typed) => run(confirming, typed)" />
</template>
