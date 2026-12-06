<script setup>
import { computed } from 'vue';
import { Head, Link, usePoll } from '@inertiajs/vue3';
import PageHeader from '../components/PageHeader.vue';
import StatCard from '../components/StatCard.vue';
import StatusBadge from '../components/StatusBadge.vue';
import ServerMap from '../components/ServerMap.vue';
import BarChart from '../components/BarChart.vue';
import { SERIES } from '../lib/colors';
import { ago, bytes, number } from '../lib/format';

const props = defineProps({ stats: Object, servers: Array, bandwidth: Array, events: Array, activity: Array });
usePoll(30000, { only: ['stats', 'servers', 'events'] });

const sum = (o) => Object.values(o || {}).reduce((a, b) => a + Number(b), 0);
const codesActive = computed(() => props.stats.codes?.active || 0);
const serversTotal = computed(() => sum(props.stats.servers) - (props.stats.servers?.decommissioned || 0));
const rows = computed(() => props.bandwidth.map((d) => ({
    label: new Date(d.date + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' }),
    rx: d.rx, tx: d.tx,
})));
const total14 = computed(() => props.bandwidth.reduce((s, d) => s + d.rx + d.tx, 0));
const attention = computed(() => props.servers.filter((s) => (s.status === 'active' && !s.online) || ['degraded', 'maintenance'].includes(s.status)));
</script>

<template>
    <Head title="Overview" />
    <PageHeader title="Overview" subtitle="Fleet health, usage and recent activity. Refreshes every 30 seconds." />

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <StatCard label="Servers live" :value="`${stats.servers_online} / ${serversTotal}`" :tone="serversTotal && stats.servers_online < (stats.servers?.active || 0) ? 'warn' : 'default'"
            :hint="(stats.servers?.provisioning || 0) + (stats.servers?.verifying || 0) ? `${(stats.servers?.provisioning || 0) + (stats.servers?.verifying || 0)} being set up` : 'Active, verified and reporting'" />
        <StatCard label="Connections" :value="number(stats.connections_active)" :hint="`${number(stats.devices_active)} signed-in devices`" />
        <StatCard label="Active access codes" :value="number(codesActive)" :hint="`${number(stats.codes?.suspended || 0)} suspended · ${number(stats.codes?.expired || 0)} expired`" />
        <StatCard label="Open security events" :value="number(stats.open_security_events)" :tone="stats.open_security_events ? 'bad' : 'default'" hint="Unresolved" />
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-5">
        <section class="card p-5 lg:col-span-3">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="font-semibold">Server locations</h2>
                <Link href="/admin/servers" class="text-sm text-brand-600 hover:underline">All servers →</Link>
            </div>
            <ServerMap :servers="servers" />
            <p v-if="!servers.length" class="mt-3 text-sm text-slate-500">No servers yet. <Link href="/admin/servers/create" class="text-brand-600 hover:underline">Add the first one.</Link></p>
        </section>
        <section class="card p-5 lg:col-span-2">
            <h2 class="mb-3 font-semibold">Needs attention</h2>
            <ul v-if="attention.length || events.length" class="divide-y divide-slate-100">
                <li v-for="s in attention" :key="'s' + s.id" class="flex items-center justify-between py-2.5 text-sm">
                    <Link :href="`/admin/servers/${s.id}`" class="font-medium hover:underline">{{ s.hostname }}</Link>
                    <span class="text-slate-500">{{ s.status === 'active' ? `No heartbeat ${ago(s.last_heartbeat_at)}` : s.status }}</span>
                </li>
                <li v-for="e in events" :key="'e' + e.id" class="flex items-center justify-between gap-3 py-2.5 text-sm">
                    <span class="min-w-0 truncate">{{ e.type.replaceAll('_', ' ') }}</span>
                    <span class="flex shrink-0 items-center gap-2"><StatusBadge :status="e.severity" /><span class="text-slate-500">{{ ago(e.created_at) }}</span></span>
                </li>
            </ul>
            <p v-else class="text-sm text-slate-500">Nothing needs attention.</p>
            <Link href="/admin/security" class="mt-3 inline-block text-sm text-brand-600 hover:underline">Security events →</Link>
        </section>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-5">
        <section class="card p-5 lg:col-span-3">
            <div class="mb-1 flex items-baseline justify-between">
                <h2 class="font-semibold">VPN traffic, last 14 days</h2>
                <span class="text-sm text-slate-500">{{ bytes(total14) }} total</span>
            </div>
            <p class="mb-3 text-xs text-slate-500">Per-day totals across all access codes. No destinations or content are recorded.</p>
            <BarChart title="Daily VPN traffic" :rows="rows" :format="bytes"
                :series="[{ key: 'rx', label: 'Download', color: SERIES[0] }, { key: 'tx', label: 'Upload', color: SERIES[1] }]" />
        </section>
        <section class="card p-5 lg:col-span-2">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="font-semibold">Recent admin activity</h2>
                <Link v-if="$page.props.auth?.can?.includes('audit.view')" href="/admin/audit" class="text-sm text-brand-600 hover:underline">Audit log →</Link>
            </div>
            <ul class="divide-y divide-slate-100">
                <li v-for="a in activity" :key="a.id" class="py-2.5 text-sm">
                    <div class="flex justify-between gap-3">
                        <span class="font-mono text-xs text-slate-700">{{ a.action }}</span>
                        <span class="shrink-0 text-xs text-slate-500">{{ ago(a.created_at) }}</span>
                    </div>
                    <div class="text-xs text-slate-500">{{ a.admin?.name || 'System' }}<template v-if="a.subject_type"> · {{ a.subject_type }} #{{ a.subject_id }}</template></div>
                </li>
                <li v-if="!activity.length" class="py-2.5 text-sm text-slate-500">No activity yet.</li>
            </ul>
        </section>
    </div>
</template>
