<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import Pagination from '../../components/Pagination.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { dateTime } from '../../lib/format';

defineProps({ events: Object, filters: Object });
const setState = (state) => router.get('/admin/security', { state }, { preserveState: true });
const resolve = (e) => router.post(`/admin/security/${e.id}/resolve`, {}, { preserveScroll: true });
const details = (d) => (d ? Object.entries(d).map(([k, v]) => `${k.replaceAll('_', ' ')}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · ') : '');
</script>

<template>
    <Head title="Security events" />
    <PageHeader title="Security events" subtitle="Raised automatically, e.g. refresh-token reuse (a possibly stolen session) or a node with a bad certificate." />
    <div class="mb-4 flex gap-2" role="group" aria-label="Filter">
        <button v-for="s in ['open', 'resolved', 'all']" :key="s" :class="filters.state === s ? 'btn-primary py-1 capitalize' : 'btn-secondary py-1 capitalize'" @click="setState(s)">{{ s }}</button>
    </div>
    <div class="card overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50"><tr><th class="th">When</th><th class="th">Event</th><th class="th">Severity</th><th class="th">Related</th><th class="th">Details</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                <tr v-for="e in events.data" :key="e.id">
                    <td class="td whitespace-nowrap text-slate-500">{{ dateTime(e.created_at) }}</td>
                    <td class="td font-medium capitalize">{{ e.type.replaceAll('_', ' ') }}</td>
                    <td class="td"><StatusBadge :status="e.severity" /></td>
                    <td class="td text-sm">
                        <Link v-if="e.access_code_id && $page.props.auth?.can?.includes('codes.manage')" :href="`/admin/codes/${e.access_code_id}`" class="text-brand-600 hover:underline">Code #{{ e.access_code_id }}</Link>
                        <Link v-if="e.server_id && $page.props.auth?.can?.includes('servers.manage')" :href="`/admin/servers/${e.server_id}`" class="ml-2 text-brand-600 hover:underline">Server #{{ e.server_id }}</Link>
                    </td>
                    <td class="td max-w-xs truncate text-xs text-slate-500" :title="details(e.details)">{{ details(e.details) }}</td>
                    <td class="td text-right whitespace-nowrap">
                        <button v-if="!e.resolved_at" class="btn-secondary py-1 text-xs" @click="resolve(e)">Mark resolved</button>
                        <span v-else class="text-xs text-slate-500">Resolved {{ dateTime(e.resolved_at) }}</span>
                    </td>
                </tr>
                <tr v-if="!events.data.length"><td colspan="6" class="td py-10 text-center text-slate-500">{{ filters.state === 'open' ? 'No open security events.' : 'No events.' }}</td></tr>
            </tbody>
        </table>
        <Pagination :paginator="events" />
    </div>
</template>
