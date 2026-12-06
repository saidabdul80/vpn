<script setup>
import { ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import Pagination from '../../components/Pagination.vue';
import Modal from '../../components/Modal.vue';
import { ago, date } from '../../lib/format';

const props = defineProps({ codes: Object, filters: Object, default_device_limit: Number });

const search = ref(props.filters.search || '');
let t;
watch(search, (v) => {
    clearTimeout(t);
    t = setTimeout(() => router.get('/admin/codes', { ...props.filters, search: v || undefined }, { preserveState: true, replace: true }), 300);
});
const setStatus = (status) => router.get('/admin/codes', { ...props.filters, status: status || undefined }, { preserveState: true });

const creating = ref(false);
const form = useForm({ label: '', count: 1, device_limit: props.default_device_limit, expires_at: '' });
const expiryPresets = [['', 'Never'], [30, '30 days'], [90, '90 days'], [365, '1 year']];
const setExpiry = (days) => {
    if (!days) return (form.expires_at = '');
    const d = new Date(Date.now() + days * 86400000);
    form.expires_at = d.toISOString().slice(0, 10);
};
const submit = () => form.transform((d) => ({ ...d, expires_at: d.expires_at ? new Date(d.expires_at + 'T23:59:59').toISOString() : null }))
    .post('/admin/codes', { onSuccess: () => { creating.value = false; form.reset(); } });
const expired = (c) => c.expires_at && new Date(c.expires_at) < new Date();
</script>

<template>
    <Head title="Access codes" />
    <PageHeader title="Access codes" subtitle="Users sign in with a code. Only a hash is stored, so a code is shown once when it is created.">
        <button class="btn-primary" @click="creating = true">Create codes</button>
    </PageHeader>

    <div class="mb-4 flex flex-wrap items-center gap-3">
        <input v-model="search" type="search" class="input max-w-xs" placeholder="Search label or last 4 characters" aria-label="Search codes">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter by status">
            <button v-for="st in [null, 'active', 'suspended', 'expired', 'revoked']" :key="st || 'all'"
                :class="(filters.status || null) === st ? 'btn-primary py-1 capitalize' : 'btn-secondary py-1 capitalize'" @click="setStatus(st)">{{ st || 'All' }}</button>
        </div>
    </div>

    <div class="card overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr><th class="th">Label</th><th class="th hidden sm:table-cell">Code</th><th class="th">Status</th><th class="th">Devices</th><th class="th hidden md:table-cell">Expires</th><th class="th hidden md:table-cell">Last used</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <tr v-for="c in codes.data" :key="c.id" class="cursor-pointer hover:bg-slate-50" @click="router.visit(`/admin/codes/${c.id}`)">
                    <td class="td"><Link :href="`/admin/codes/${c.id}`" class="font-medium text-slate-900 hover:underline" @click.stop>{{ c.label }}</Link>
                        <div class="text-xs text-slate-500"><span class="font-mono sm:hidden">••••{{ c.code_hint }}</span><span v-if="c.source === 'purchase'"><span class="sm:hidden"> · </span>Purchased</span></div></td>
                    <td class="td hidden sm:table-cell font-mono text-xs text-slate-500">••••{{ c.code_hint }}</td>
                    <td class="td"><StatusBadge :status="c.status" /></td>
                    <td class="td tabular-nums">{{ c.devices_in_use }} / {{ c.device_limit }}</td>
                    <td class="td hidden md:table-cell" :class="expired(c) ? 'text-red-600' : ''">{{ c.expires_at ? date(c.expires_at) : 'Never' }}</td>
                    <td class="td hidden md:table-cell text-slate-500">{{ ago(c.last_used_at) }}</td>
                </tr>
                <tr v-if="!codes.data.length"><td colspan="6" class="td py-10 text-center text-slate-500">No access codes found.</td></tr>
            </tbody>
        </table>
        <Pagination :paginator="codes" />
    </div>

    <Modal :open="creating" title="Create access codes" @close="creating = false">
        <form id="create-codes" class="space-y-4" @submit.prevent="submit">
            <div>
                <label class="label" for="label">Label</label>
                <input id="label" v-model="form.label" class="input" placeholder="e.g. Family, Acme Ltd, Beta testers" required autofocus>
                <p class="mt-1 text-xs text-slate-500">For your reference. Bulk codes are numbered: “Label #1”, “Label #2”…</p>
                <p v-if="form.errors.label" class="field-error">{{ form.errors.label }}</p>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="label" for="count">How many</label>
                    <input id="count" v-model.number="form.count" type="number" min="1" max="200" class="input">
                    <p v-if="form.errors.count" class="field-error">{{ form.errors.count }}</p>
                </div>
                <div>
                    <label class="label" for="limit">Devices per code</label>
                    <input id="limit" v-model.number="form.device_limit" type="number" min="1" max="50" class="input">
                    <p v-if="form.errors.device_limit" class="field-error">{{ form.errors.device_limit }}</p>
                </div>
            </div>
            <div>
                <label class="label" for="expires">Expires</label>
                <div class="mb-2 flex flex-wrap gap-2">
                    <button v-for="[d, l] in expiryPresets" :key="l" type="button" class="btn-secondary px-2.5 py-1 text-xs" @click="setExpiry(d)">{{ l }}</button>
                </div>
                <input id="expires" v-model="form.expires_at" type="date" class="input" :min="new Date(Date.now() + 86400000).toISOString().slice(0, 10)">
                <p class="mt-1 text-xs text-slate-500">{{ form.expires_at ? 'Valid until the end of that day.' : 'Never expires.' }}</p>
                <p v-if="form.errors.expires_at" class="field-error">{{ form.errors.expires_at }}</p>
            </div>
        </form>
        <template #footer>
            <button class="btn-secondary" @click="creating = false">Cancel</button>
            <button form="create-codes" class="btn-primary" :disabled="form.processing">Create {{ form.count > 1 ? `${form.count} codes` : 'code' }}</button>
        </template>
    </Modal>
</template>
