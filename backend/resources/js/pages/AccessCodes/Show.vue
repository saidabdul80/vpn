<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import ConfirmDialog from '../../components/ConfirmDialog.vue';
import BarChart from '../../components/BarChart.vue';
import { SERIES } from '../../lib/colors';
import { ago, bytes, date, dateTime, platform } from '../../lib/format';

const props = defineProps({ code: Object, devices: Array, usage: Array, history: Array, features: Object, dedicated_servers: Array, billing: Object });

// Billing (Phase 8)
const planId = ref(c.value.plan_id ?? '');
const changePlan = () => router.post(`/admin/codes/${c.value.id}/billing/plan`, { plan_id: planId.value || null }, { preserveScroll: true });
const comping = ref(false);
const comp = () => router.post(`/admin/codes/${c.value.id}/billing/comp`, {}, { preserveScroll: true, onFinish: () => (comping.value = false) });
const c = computed(() => props.code);

const edit = ref(false);
const form = useForm({ label: c.value.label, device_limit: c.value.device_limit, expires_at: c.value.expires_at ? c.value.expires_at.slice(0, 10) : '' });
const save = () => form.transform((d) => ({ ...d, expires_at: d.expires_at ? new Date(d.expires_at + 'T23:59:59').toISOString() : null }))
    .patch(`/admin/codes/${c.value.id}`, { preserveScroll: true, onSuccess: () => (edit.value = false) });

const actions = computed(() => {
    const st = c.value.status;
    if (st === 'revoked') return [];
    return [
        st === 'suspended' ? 'unsuspend' : 'suspend',
        'regenerate',
        'revoke',
    ];
});
const meta = {
    suspend: { label: 'Suspend', cls: 'btn-secondary', msg: 'Signs out all devices and blocks sign-in until you reactivate the code.' },
    unsuspend: { label: 'Reactivate', cls: 'btn-primary', msg: 'Lets the holder sign in again.' },
    regenerate: { label: 'Issue new code', cls: 'btn-secondary', msg: 'Replaces the code (e.g. if it leaked). The old code stops working and all devices are signed out. Settings and usage are kept.' },
    revoke: { label: 'Revoke', cls: 'btn-danger', msg: 'Permanent. The code stops working and all devices are signed out. This cannot be undone.' },
};
const confirming = ref(null);
const busy = ref(false);
const act = (a) => {
    busy.value = true;
    router.post(`/admin/codes/${c.value.id}/${a}`, {}, { preserveScroll: true, onFinish: () => { busy.value = false; confirming.value = null; } });
};
const removing = ref(null);
const removeDevice = () => router.delete(`/admin/codes/${c.value.id}/devices/${removing.value.public_id}`, {
    preserveScroll: true, onFinish: () => (removing.value = null),
});

// Features: "default" follows the plan/defaults; "custom" stores an explicit list on the code.
const editFeatures = ref(false);
const featForm = useForm({ mode: props.features.custom ? 'custom' : 'default', list: [...props.features.effective] });
const saveFeatures = () => featForm.transform((d) => ({ features: d.mode === 'default' ? null : d.list }))
    .patch(`/admin/codes/${c.value.id}`, { preserveScroll: true, onSuccess: () => (editFeatures.value = false) });

const usageRows = computed(() => props.usage.map((u) => ({
    label: new Date(u.date + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' }), rx: u.rx_bytes, tx: u.tx_bytes,
})));
const total = computed(() => props.usage.reduce((s, u) => s + Number(u.rx_bytes) + Number(u.tx_bytes), 0));
const activeDevices = computed(() => props.devices.filter((d) => d.status === 'active'));
</script>

<template>
    <Head :title="c.label" />
    <PageHeader :title="c.label" :subtitle="`Code ending ${c.code_hint} · created ${date(c.created_at)}`">
        <template #breadcrumb><Link href="/admin/codes" class="text-sm text-slate-500 hover:underline">← Access codes</Link></template>
        <StatusBadge :status="c.status" class="self-center" />
        <button v-for="a in actions" :key="a" :class="meta[a].cls" @click="confirming = a">{{ meta[a].label }}</button>
    </PageHeader>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <section class="card">
                <div class="flex items-center justify-between px-5 pt-5 pb-3">
                    <h2 class="font-semibold">Devices</h2>
                    <span class="text-sm text-slate-500 tabular-nums">{{ activeDevices.length }} of {{ c.device_limit }} in use</span>
                </div>
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50"><tr><th class="th">Device</th><th class="th">Platform</th><th class="th">Last seen</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="d in devices" :key="d.public_id" :class="d.status !== 'active' ? 'opacity-60' : ''">
                            <td class="td"><div class="font-medium text-slate-900">{{ d.name }}</div><div class="text-xs text-slate-500">{{ d.app_version || '' }}</div></td>
                            <td class="td">{{ platform(d.platform) }}</td>
                            <td class="td text-slate-500">{{ d.status === 'active' ? ago(d.last_seen_at) : `Signed out ${ago(d.revoked_at)}` }}</td>
                            <td class="td text-right"><button v-if="d.status === 'active'" class="text-sm text-red-600 hover:underline" @click="removing = d">Sign out</button></td>
                        </tr>
                        <tr v-if="!devices.length"><td colspan="4" class="td py-8 text-center text-slate-500">No devices have signed in with this code.</td></tr>
                    </tbody>
                </table>
            </section>

            <section class="card p-5">
                <div class="mb-1 flex items-baseline justify-between">
                    <h2 class="font-semibold">Usage, last 30 days</h2>
                    <span class="text-sm text-slate-500">{{ bytes(total) }}</span>
                </div>
                <p class="mb-3 text-xs text-slate-500">Daily byte totals only. No destinations or content are recorded.</p>
                <BarChart v-if="usageRows.length" title="Daily usage" :rows="usageRows" :format="bytes" :height="160"
                    :series="[{ key: 'rx', label: 'Download', color: SERIES[0] }, { key: 'tx', label: 'Upload', color: SERIES[1] }]" />
                <p v-else class="text-sm text-slate-500">No usage recorded.</p>
            </section>
        </div>

        <div class="space-y-6">
            <section class="card p-5">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Settings</h2>
                    <button v-if="!edit && c.status !== 'revoked'" class="text-sm text-brand-600 hover:underline" @click="edit = true">Edit</button>
                </div>
                <dl v-if="!edit" class="space-y-2.5 text-sm">
                    <div class="flex justify-between"><dt class="text-slate-500">Device limit</dt><dd class="tabular-nums">{{ c.device_limit }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Expires</dt><dd>{{ c.expires_at ? dateTime(c.expires_at) : 'Never' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Source</dt><dd class="capitalize">{{ c.source }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Last used</dt><dd>{{ ago(c.last_used_at) }}</dd></div>
                </dl>
                <form v-else class="space-y-3" @submit.prevent="save">
                    <div><label class="label" for="e-label">Label</label><input id="e-label" v-model="form.label" class="input"><p v-if="form.errors.label" class="field-error">{{ form.errors.label }}</p></div>
                    <div><label class="label" for="e-limit">Device limit</label><input id="e-limit" v-model.number="form.device_limit" type="number" min="1" max="50" class="input">
                        <p class="mt-1 text-xs text-slate-500">Lowering it does not sign out existing devices.</p><p v-if="form.errors.device_limit" class="field-error">{{ form.errors.device_limit }}</p></div>
                    <div><label class="label" for="e-exp">Expires</label><input id="e-exp" v-model="form.expires_at" type="date" class="input">
                        <p class="mt-1 text-xs text-slate-500">Leave empty for no expiry. Extending an expired code reactivates it.</p><p v-if="form.errors.expires_at" class="field-error">{{ form.errors.expires_at }}</p></div>
                    <div class="flex justify-end gap-2"><button type="button" class="btn-secondary" @click="edit = false">Cancel</button><button class="btn-primary" :disabled="form.processing">Save</button></div>
                </form>
            </section>

            <section class="card p-5">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Features</h2>
                    <button v-if="!editFeatures && c.status !== 'revoked'" class="text-sm text-brand-600 hover:underline" @click="editFeatures = true">Edit</button>
                </div>
                <template v-if="!editFeatures">
                    <ul class="space-y-1.5 text-sm">
                        <li v-for="(label, id) in features.catalogue" :key="id" class="flex justify-between">
                            <span>{{ label }}</span>
                            <span :class="features.effective.includes(id) ? 'text-emerald-700' : 'text-slate-400'">{{ features.effective.includes(id) ? 'Included' : 'Not included' }}</span>
                        </li>
                    </ul>
                    <p class="mt-2 text-xs text-slate-500">{{ features.custom ? 'Set for this code.' : 'Follows the default features.' }}
                        <template v-if="features.threat_protection.length">Threat Protection on for: {{ features.threat_protection.map((x) => features.categories[x]).join(', ') }}.</template></p>
                    <div class="mt-3 border-t border-slate-100 pt-3 text-sm">
                        <div class="text-slate-500">Dedicated IP</div>
                        <div v-for="s in dedicated_servers" :key="s.id"><Link :href="`/admin/servers/${s.id}`" class="font-mono text-brand-600 hover:underline">{{ s.ipv4 || s.hostname }}</Link> <span class="text-xs text-slate-500">{{ s.hostname }}</span></div>
                        <div v-if="!dedicated_servers.length" class="text-slate-400">None. Assign one from a dedicated server's page.</div>
                    </div>
                </template>
                <form v-else class="space-y-3 text-sm" @submit.prevent="saveFeatures">
                    <label class="flex items-center gap-2"><input v-model="featForm.mode" type="radio" value="default"> Use defaults ({{ features.defaults.map((f) => features.catalogue[f]).join(', ') || 'none' }})</label>
                    <label class="flex items-center gap-2"><input v-model="featForm.mode" type="radio" value="custom"> Choose for this code</label>
                    <div v-if="featForm.mode === 'custom'" class="space-y-1.5 pl-6">
                        <label v-for="(label, id) in features.catalogue" :key="id" class="flex items-center gap-2"><input v-model="featForm.list" type="checkbox" :value="id" class="rounded border-slate-300"> {{ label }}</label>
                    </div>
                    <p v-if="featForm.errors.features" class="field-error">{{ featForm.errors.features }}</p>
                    <p class="text-xs text-slate-500">Changes apply to new browser connections (within an hour for connected browsers).</p>
                    <div class="flex justify-end gap-2"><button type="button" class="btn-secondary" @click="editFeatures = false">Cancel</button><button class="btn-primary" :disabled="featForm.processing">Save</button></div>
                </form>
            </section>

            <section class="card p-5">
                <h2 class="mb-3 font-semibold">Billing</h2>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-slate-500">Billed</dt><dd>{{ c.is_complimentary ? 'No (free)' : 'Yes' }}</dd></div>
                    <template v-if="billing.subscription">
                        <div class="flex justify-between"><dt class="text-slate-500">Subscription</dt><dd class="capitalize">{{ billing.subscription.status.replace('_', ' ') }}</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">Period ends</dt><dd>{{ dateTime(billing.subscription.current_period_end) }}</dd></div>
                        <div class="flex justify-between"><dt class="text-slate-500">Auto-renew</dt><dd>{{ billing.subscription.auto_renew ? `On · ${billing.subscription.card_summary || 'card'}` : 'Off' }}</dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-slate-500">Buyer</dt><dd class="truncate">{{ billing.subscription.buyer_email }}</dd></div>
                    </template>
                </dl>
                <div class="mt-3 flex gap-2">
                    <select v-model="planId" class="input flex-1 text-sm" aria-label="Plan">
                        <option value="">No plan (default features)</option>
                        <option v-for="p in billing.plans" :key="p.id" :value="p.id">{{ p.name }}{{ p.active ? '' : ' (inactive)' }}</option>
                    </select>
                    <button class="btn-secondary text-sm" :disabled="String(planId) === String(c.plan_id ?? '')" @click="changePlan">Set</button>
                </div>
                <button v-if="!c.is_complimentary" class="btn-ghost mt-2 w-full text-sm" @click="comping = true">Make free (stop billing)</button>
            </section>

            <section class="card p-5">
                <h2 class="mb-3 font-semibold">History</h2>
                <ul class="space-y-2.5 text-sm">
                    <li v-for="h in history" :key="h.id">
                        <div class="font-mono text-xs">{{ h.action.replace('access_code.', '') }}</div>
                        <div class="text-xs text-slate-500">{{ h.admin?.name || 'System' }} · {{ dateTime(h.created_at) }}</div>
                    </li>
                    <li v-if="!history.length" class="text-slate-500">No history.</li>
                </ul>
            </section>
        </div>
    </div>

    <ConfirmDialog :open="!!confirming" :title="confirming ? `${meta[confirming].label}: ${c.label}` : ''" :message="confirming ? meta[confirming].msg : ''"
        :confirm-label="confirming ? meta[confirming].label : ''" :danger="confirming === 'revoke'" :processing="busy"
        @close="confirming = null" @confirm="act(confirming)" />
    <ConfirmDialog :open="comping" title="Make this code free?" confirm-label="Make free"
        message="Billing stops: automatic renewal is cancelled and the code no longer expires (you can still set an expiry date)." @close="comping = false" @confirm="comp" />
    <ConfirmDialog :open="!!removing" title="Sign out device" :message="removing ? `Sign out “${removing.name}”? It frees a device slot; the holder can sign in again with the code.` : ''"
        confirm-label="Sign out" danger @close="removing = null" @confirm="removeDevice" />
</template>
