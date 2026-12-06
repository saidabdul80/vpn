<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import Pagination from '../../components/Pagination.vue';
import ConfirmDialog from '../../components/ConfirmDialog.vue';
import { ago, date, platform } from '../../lib/format';

const props = defineProps({ devices: Object, filters: Object, platforms: Array });
const search = ref(props.filters.search || '');
let t;
const go = (extra) => router.get('/admin/devices', Object.fromEntries(Object.entries({ ...props.filters, ...extra }).filter(([, v]) => v)), { preserveState: true, replace: true });
watch(search, (v) => { clearTimeout(t); t = setTimeout(() => go({ search: v }), 300); });
const removing = ref(null);
const revoke = () => router.delete(`/admin/devices/${removing.value.public_id}`, { preserveScroll: true, onFinish: () => (removing.value = null) });
</script>

<template>
    <Head title="Devices" />
    <PageHeader title="Devices" subtitle="Every device signed in with an access code. Signing a device out frees its slot." />

    <div class="mb-4 flex flex-wrap items-center gap-3">
        <input v-model="search" type="search" class="input max-w-xs" placeholder="Search device name" aria-label="Search devices">
        <select class="input w-auto" :value="filters.platform || ''" aria-label="Platform" @change="go({ platform: $event.target.value })">
            <option value="">All platforms</option>
            <option v-for="p in platforms" :key="p" :value="p">{{ platform(p) }}</option>
        </select>
        <select class="input w-auto" :value="filters.status || 'active'" aria-label="Status" @change="go({ status: $event.target.value })">
            <option value="active">Signed in</option>
            <option value="revoked">Signed out</option>
        </select>
    </div>

    <div class="card overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50"><tr><th class="th">Device</th><th class="th hidden md:table-cell">Platform</th><th class="th hidden sm:table-cell">Access code</th><th class="th">Connected</th><th class="th hidden md:table-cell">Last seen</th><th class="th hidden lg:table-cell">Added</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                <tr v-for="d in devices.data" :key="d.public_id">
                    <td class="td"><div class="font-medium text-slate-900">{{ d.name }}</div><div class="text-xs text-slate-500">{{ d.app_version || '' }}<span class="sm:hidden">{{ d.access_code ? ` ${d.access_code.label}` : '' }}</span></div></td>
                    <td class="td hidden md:table-cell">{{ platform(d.platform) }}</td>
                    <td class="td hidden sm:table-cell"><Link v-if="d.access_code" :href="`/admin/codes/${d.access_code.id}`" class="hover:underline">{{ d.access_code.label }}</Link>
                        <span v-if="d.access_code" class="ml-1 font-mono text-xs text-slate-500">••••{{ d.access_code.code_hint }}</span></td>
                    <td class="td">
                        <span :class="['mr-1.5 inline-block h-2 w-2 rounded-full', d.connections_active ? 'bg-emerald-500' : 'bg-slate-300']" aria-hidden="true" />{{ d.connections_active ? 'Yes' : 'No' }}
                    </td>
                    <td class="td hidden md:table-cell text-slate-500">{{ ago(d.last_seen_at) }}</td>
                    <td class="td hidden lg:table-cell text-slate-500">{{ date(d.created_at) }}</td>
                    <td class="td text-right"><button v-if="d.status === 'active'" class="text-sm text-red-600 hover:underline" @click="removing = d">Sign out</button></td>
                </tr>
                <tr v-if="!devices.data.length"><td colspan="7" class="td py-10 text-center text-slate-500">No devices found.</td></tr>
            </tbody>
        </table>
        <Pagination :paginator="devices" />
    </div>

    <ConfirmDialog :open="!!removing" title="Sign out device" :message="removing ? `Sign out “${removing.name}”? Its VPN connections are closed. The holder can sign in again with the code.` : ''"
        confirm-label="Sign out" danger @close="removing = null" @confirm="revoke" />
</template>
