<script setup>
import { Head, router } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import Pagination from '../../components/Pagination.vue';
import { dateTime } from '../../lib/format';

const props = defineProps({ logs: Object, filters: Object });
const groups = [['', 'All'], ['admin.', 'Sign-ins'], ['access_code.', 'Access codes'], ['device.', 'Devices'], ['server.', 'Servers'], ['security_event.', 'Security']];
const setAction = (a) => router.get('/admin/audit', a ? { action: a } : {}, { preserveState: true });
const meta = (m) => (m ? Object.entries(m).map(([k, v]) => `${k}: ${Array.isArray(v) ? v.join(', ') : v}`).join(' · ') : '');
</script>

<template>
    <Head title="Audit log" />
    <PageHeader title="Audit log" subtitle="Every admin and system action. Append-only: entries cannot be edited or deleted, even from the database." />
    <div class="mb-4 flex flex-wrap gap-2" role="group" aria-label="Filter">
        <button v-for="[a, l] in groups" :key="l" :class="(filters.action || '') === a ? 'btn-primary py-1' : 'btn-secondary py-1'" @click="setAction(a)">{{ l }}</button>
    </div>
    <div class="card overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50"><tr><th class="th">When</th><th class="th">Who</th><th class="th">Action</th><th class="th">Subject</th><th class="th">Details</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                <tr v-for="l in logs.data" :key="l.id">
                    <td class="td whitespace-nowrap text-slate-500">{{ dateTime(l.created_at) }}</td>
                    <td class="td">{{ l.admin?.name || 'System' }}</td>
                    <td class="td font-mono text-xs">{{ l.action }}</td>
                    <td class="td text-xs">{{ l.subject_type ? `${l.subject_type} #${l.subject_id}` : '—' }}</td>
                    <td class="td max-w-xs truncate text-xs text-slate-500" :title="meta(l.metadata)">{{ meta(l.metadata) }}</td>
                </tr>
                <tr v-if="!logs.data.length"><td colspan="5" class="td py-10 text-center text-slate-500">No entries.</td></tr>
            </tbody>
        </table>
        <Pagination :paginator="logs" />
    </div>
</template>
