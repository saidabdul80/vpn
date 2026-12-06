<script setup>
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { ago, flag } from '../../lib/format';

const props = defineProps({ servers: Array, filters: Object, statuses: Array });
usePoll(30000, { only: ['servers'] });
const filter = (status) => router.get('/admin/servers', status ? { status } : {}, { preserveState: true });
const load = (s) => (s.capacity_peers ? Math.min(100, Math.round((s.peers_active / s.capacity_peers) * 100)) : 0);
const fresh = (s) => s.last_heartbeat_at && Date.now() - new Date(s.last_heartbeat_at).getTime() < 120000;
</script>

<template>
    <Head title="Servers" />
    <PageHeader title="Servers" subtitle="VPN nodes. A node goes live only after it enrolls, reports in and passes verification.">
        <Link href="/admin/servers/create" class="btn-primary">Add server</Link>
    </PageHeader>

    <div class="mb-4 flex flex-wrap gap-2" role="group" aria-label="Filter by status">
        <button :class="!filters.status ? 'btn-primary py-1' : 'btn-secondary py-1'" @click="filter(null)">Current</button>
        <button v-for="s in statuses" :key="s" :class="filters.status === s ? 'btn-primary py-1 capitalize' : 'btn-secondary py-1 capitalize'" @click="filter(s)">{{ s }}</button>
    </div>

    <div class="card overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr><th class="th">Server</th><th class="th hidden sm:table-cell">Location</th><th class="th">Status</th><th class="th hidden md:table-cell">Heartbeat</th><th class="th hidden sm:table-cell">Load</th><th class="th hidden lg:table-cell">Agent</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <tr v-for="s in servers" :key="s.id" class="cursor-pointer hover:bg-slate-50" @click="router.visit(`/admin/servers/${s.id}`)">
                    <td class="td">
                        <Link :href="`/admin/servers/${s.id}`" class="font-medium text-slate-900 hover:underline" @click.stop>{{ s.hostname }}</Link>
                        <div class="font-mono text-xs text-slate-500">{{ s.ipv4 || 'no IP yet' }}</div>
                        <div class="text-xs text-slate-500 sm:hidden">{{ flag(s.country) }} {{ s.city }}</div>
                    </td>
                    <td class="td hidden sm:table-cell">{{ flag(s.country) }} {{ s.city }}<div class="text-xs text-slate-500">{{ s.provider_region || '—' }}</div></td>
                    <td class="td"><StatusBadge :status="s.status" /></td>
                    <td class="td hidden md:table-cell">
                        <span :class="['mr-1.5 inline-block h-2 w-2 rounded-full', fresh(s) ? 'bg-emerald-500' : 'bg-slate-300']" aria-hidden="true" />
                        <span :class="fresh(s) ? '' : 'text-slate-500'">{{ s.last_heartbeat_at ? ago(s.last_heartbeat_at) : 'never' }}</span>
                    </td>
                    <td class="td hidden sm:table-cell w-40">
                        <div class="flex items-center gap-2">
                            <div class="h-1.5 flex-1 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-brand-500" :style="{ width: load(s) + '%' }" /></div>
                            <span class="w-20 text-right text-xs tabular-nums text-slate-600">{{ s.peers_active }} / {{ s.capacity_peers }}</span>
                        </div>
                    </td>
                    <td class="td hidden lg:table-cell font-mono text-xs">{{ s.agent_version || '—' }}</td>
                </tr>
                <tr v-if="!servers.length"><td colspan="6" class="td py-10 text-center text-slate-500">No servers{{ filters.status ? ` with status “${filters.status}”` : '' }}.</td></tr>
            </tbody>
        </table>
    </div>
</template>
