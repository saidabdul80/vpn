<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '../../components/PageHeader.vue';
import Modal from '../../components/Modal.vue';
import ConfirmDialog from '../../components/ConfirmDialog.vue';
import CopyButton from '../../components/CopyButton.vue';
import Pagination from '../../components/Pagination.vue';
import StatCard from '../../components/StatCard.vue';
import { dateTime } from '../../lib/format';

const props = defineProps({
    settings: Object, paystack: Object, live: Boolean, plans: Array, feature_catalogue: Object, currencies: Array,
    payments: Object, filters: Object, stats: Object,
});

// ---- Settings
const sform = useForm({ ...props.settings, enabled: !!props.settings.enabled });
const saveSettings = () => sform.put('/admin/billing/settings', { preserveScroll: true });

// ---- Plans
const planModal = ref(false);
const editing = ref(null);
const blank = () => ({ code: '', name: '', description: '', duration_days: 30, device_limit: 5, trial_days: 0, is_public: true, active: true,
    sort_order: 0, features: Object.keys(props.feature_catalogue), prices: [{ currency: 'NGN', amount: '', active: true }] });
const pform = useForm(blank());
const openPlan = (p = null) => {
    editing.value = p;
    pform.defaults(p ? {
        code: p.code, name: p.name, description: p.description || '', duration_days: p.duration_days, device_limit: p.device_limit,
        trial_days: p.trial_days, is_public: p.is_public, active: p.active, sort_order: p.sort_order, features: [...p.features],
        prices: p.prices.map((x) => ({ currency: x.currency, amount: (x.amount_minor / 100).toFixed(2), active: x.active })),
    } : blank());
    pform.reset();
    pform.clearErrors();
    planModal.value = true;
};
const addPrice = () => pform.prices.push({ currency: props.currencies.find((c) => !pform.prices.some((p) => p.currency === c)) || 'USD', amount: '', active: true });
const savePlan = () => {
    const opts = { preserveScroll: true, onSuccess: () => (planModal.value = false) };
    editing.value ? pform.patch(`/admin/billing/plans/${editing.value.id}`, opts) : pform.post('/admin/billing/plans', opts);
};
const money = (minor, cur) => `${cur} ${(minor / 100).toLocaleString(undefined, { minimumFractionDigits: 2 })}`;
const planErrors = computed(() => Object.entries(pform.errors).filter(([k]) => k.startsWith('prices')).map(([, v]) => v));

// ---- Payments
const filter = (status) => router.get('/admin/billing', status ? { status } : {}, { preserveState: true, preserveScroll: true });
const refunding = ref(null);
const busy = ref(false);
const refund = () => { busy.value = true; router.post(`/admin/billing/payments/${refunding.value.id}/refund`, {}, { preserveScroll: true, onFinish: () => { busy.value = false; refunding.value = null; } }); };
const reverify = (p) => router.post(`/admin/billing/payments/${p.id}/reverify`, {}, { preserveScroll: true });
const statusCls = (s) => ({ success: 'bg-emerald-100 text-emerald-800', pending: 'bg-slate-100 text-slate-700', refunded: 'bg-amber-100 text-amber-800' }[s] || 'bg-red-100 text-red-800');
const subs = computed(() => props.stats.subscriptions || {});
</script>

<template>
    <Head title="Access & billing" />
    <PageHeader title="Access & billing" subtitle="Optional. With billing off, Ashlab runs on codes you issue and customers see no prices.">
        <span :class="['self-center rounded-full px-3 py-1 text-sm font-medium', live ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700']">
            Billing {{ live ? 'on' : 'off' }}</span>
    </PageHeader>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Active subscriptions" :value="(subs.active || 0) + (subs.past_due || 0)" :hint="subs.past_due ? `${subs.past_due} overdue` : ''" />
        <StatCard label="Free trials" :value="subs.trialing || 0" />
        <StatCard label="Revenue, 30 days" :value="stats.revenue_30d.length ? stats.revenue_30d.join(' · ') : '—'" />
        <StatCard label="Failing renewals" :value="stats.renewals_failing" />
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="card p-5 lg:col-span-1">
            <h2 class="font-semibold">Settings</h2>
            <form class="mt-4 space-y-3" @submit.prevent="saveSettings">
                <label class="flex items-start gap-3">
                    <input v-model="sform.enabled" type="checkbox" class="mt-1 rounded border-slate-300">
                    <span><span class="font-medium">Sell access codes</span><br><span class="text-xs text-slate-500">Shows pricing, checkout, free trials and code recovery to customers. Turning it off hides them; existing subscriptions are not renewed while it is off.</span></span>
                </label>
                <div><label class="label" for="grace">Grace period (days)</label><input id="grace" v-model.number="sform.grace_days" type="number" min="0" max="30" class="input">
                    <p class="mt-1 text-xs text-slate-500">A code keeps working this long after its paid period while renewal is retried.</p></div>
                <div><label class="label" for="bname">Business name (invoices)</label><input id="bname" v-model="sform.business_name" class="input"><p v-if="sform.errors.business_name" class="field-error">{{ sform.errors.business_name }}</p></div>
                <div><label class="label" for="baddr">Business address</label><textarea id="baddr" v-model="sform.business_address" rows="3" class="input" /></div>
                <div><label class="label" for="bmail">Support email</label><input id="bmail" v-model="sform.support_email" type="email" class="input"><p v-if="sform.errors.support_email" class="field-error">{{ sform.errors.support_email }}</p></div>
                <button class="btn-primary w-full" :disabled="sform.processing">Save</button>
            </form>

            <div class="mt-6 border-t border-slate-100 pt-4 text-sm">
                <h3 class="font-medium">Paystack</h3>
                <p class="mt-1 text-slate-600">
                    <template v-if="paystack.configured">Secret key set ({{ paystack.live ? 'live' : 'test' }} mode).</template>
                    <template v-else><span class="text-amber-700">No key.</span> Add <code class="font-mono text-xs">PAYSTACK_SECRET_KEY</code> to the server .env.</template>
                </p>
                <p class="mt-3 text-xs text-slate-500">In the Paystack dashboard (Settings → API Keys & Webhooks) set:</p>
                <div class="mt-1 flex items-center gap-2"><span class="w-20 text-xs text-slate-500">Webhook URL</span><code class="flex-1 truncate font-mono text-xs">{{ paystack.webhook_url }}</code><CopyButton :text="paystack.webhook_url" label="Copy" class="text-xs text-brand-600" /></div>
                <div class="mt-1 flex items-center gap-2"><span class="w-20 text-xs text-slate-500">Callback URL</span><code class="flex-1 truncate font-mono text-xs">{{ paystack.callback_url }}</code><CopyButton :text="paystack.callback_url" label="Copy" class="text-xs text-brand-600" /></div>
            </div>
        </section>

        <section class="card lg:col-span-2">
            <div class="flex items-center justify-between px-5 pt-5 pb-3">
                <h2 class="font-semibold">Plans</h2>
                <button class="btn-primary" @click="openPlan()">New plan</button>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200">
                    <thead class="bg-slate-50"><tr><th class="th">Plan</th><th class="th">Period</th><th class="th">Prices</th><th class="th">Devices</th><th class="th">Subscribers</th><th class="th"><span class="sr-only">Edit</span></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="p in plans" :key="p.id" :class="p.active ? '' : 'opacity-60'">
                            <td class="td"><div class="font-medium">{{ p.name }}</div>
                                <div class="text-xs text-slate-500">{{ p.code }}<span v-if="!p.is_public"> · hidden</span><span v-if="!p.active"> · inactive</span><span v-if="p.trial_days"> · {{ p.trial_days }}-day trial</span></div></td>
                            <td class="td">{{ p.duration_days }} days</td>
                            <td class="td text-sm"><div v-for="x in p.prices" :key="x.id" :class="x.active ? '' : 'line-through text-slate-400'">{{ money(x.amount_minor, x.currency) }}</div></td>
                            <td class="td tabular-nums">{{ p.device_limit }}</td>
                            <td class="td tabular-nums">{{ p.subscribers }}</td>
                            <td class="td text-right"><button class="text-sm text-brand-600 hover:underline" @click="openPlan(p)">Edit</button></td>
                        </tr>
                        <tr v-if="!plans.length"><td colspan="6" class="td py-8 text-center text-slate-500">No plans yet. Create one before switching billing on.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="card mt-6">
        <div class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5 pb-3">
            <h2 class="font-semibold">Payments</h2>
            <div class="flex gap-1 text-sm">
                <button v-for="s in [null, 'success', 'pending', 'failed', 'refunded']" :key="s || 'all'"
                    :class="['rounded-md px-2.5 py-1', filters.status === s ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100']" @click="filter(s)">{{ s || 'All' }}</button>
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50"><tr><th class="th">Date</th><th class="th">Buyer</th><th class="th">Plan</th><th class="th">Amount</th><th class="th">Status</th><th class="th">Code</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="p in payments.data" :key="p.id">
                        <td class="td whitespace-nowrap text-sm">{{ dateTime(p.paid_at || p.created_at) }}<div class="font-mono text-xs text-slate-400">{{ p.reference }}</div></td>
                        <td class="td text-sm">{{ p.email }}<div class="text-xs text-slate-500">{{ { new: 'New code', renew: 'Renewal', auto_renew: 'Auto-renewal' }[p.purpose] }}</div></td>
                        <td class="td text-sm">{{ p.plan }}</td>
                        <td class="td tabular-nums">{{ p.amount }}</td>
                        <td class="td"><span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusCls(p.status)]">{{ p.status }}</span>
                            <div v-if="p.failure_reason" class="max-w-48 truncate text-xs text-slate-500" :title="p.failure_reason">{{ p.failure_reason }}</div></td>
                        <td class="td text-sm"><Link v-if="p.code" :href="`/admin/codes/${p.code.id}`" class="text-brand-600 hover:underline">…{{ p.code.code_hint }}</Link></td>
                        <td class="td text-right whitespace-nowrap text-sm">
                            <a v-if="p.invoice" :href="`/admin/billing/invoices/${p.invoice.id}`" class="text-brand-600 hover:underline">{{ p.invoice.number }}</a>
                            <button v-if="p.status === 'pending'" class="ml-3 text-brand-600 hover:underline" @click="reverify(p)">Check with Paystack</button>
                            <button v-if="p.status === 'success'" class="ml-3 text-red-600 hover:underline" @click="refunding = p">Refund</button>
                        </td>
                    </tr>
                    <tr v-if="!payments.data.length"><td colspan="7" class="td py-8 text-center text-slate-500">No payments.</td></tr>
                </tbody>
            </table>
        </div>
        <Pagination :paginator="payments" />
    </section>

    <Modal :open="planModal" :title="editing ? `Edit ${editing.name}` : 'New plan'" wide @close="planModal = false">
        <form id="plan-form" class="grid gap-3 sm:grid-cols-2" @submit.prevent="savePlan">
            <div><label class="label" for="p-name">Name</label><input id="p-name" v-model="pform.name" class="input"><p v-if="pform.errors.name" class="field-error">{{ pform.errors.name }}</p></div>
            <div><label class="label" for="p-code">Code</label><input id="p-code" v-model="pform.code" class="input font-mono" placeholder="monthly"><p v-if="pform.errors.code" class="field-error">{{ pform.errors.code }}</p></div>
            <div class="sm:col-span-2"><label class="label" for="p-desc">Description</label><input id="p-desc" v-model="pform.description" class="input"></div>
            <div><label class="label" for="p-dur">Period (days)</label><input id="p-dur" v-model.number="pform.duration_days" type="number" min="1" class="input"><p v-if="pform.errors.duration_days" class="field-error">{{ pform.errors.duration_days }}</p></div>
            <div><label class="label" for="p-dev">Device limit</label><input id="p-dev" v-model.number="pform.device_limit" type="number" min="1" max="50" class="input"></div>
            <div><label class="label" for="p-trial">Free trial (days, 0 = none)</label><input id="p-trial" v-model.number="pform.trial_days" type="number" min="0" max="90" class="input"></div>
            <div><label class="label" for="p-sort">Order on pricing page</label><input id="p-sort" v-model.number="pform.sort_order" type="number" min="0" class="input"></div>
            <div class="space-y-1.5 text-sm sm:col-span-2">
                <span class="label">Features</span>
                <label v-for="(label, id) in feature_catalogue" :key="id" class="mr-4 inline-flex items-center gap-2"><input v-model="pform.features" type="checkbox" :value="id" class="rounded border-slate-300"> {{ label }}</label>
            </div>
            <div class="flex gap-4 text-sm sm:col-span-2">
                <label class="inline-flex items-center gap-2"><input v-model="pform.is_public" type="checkbox" class="rounded border-slate-300"> Shown on the pricing page</label>
                <label class="inline-flex items-center gap-2"><input v-model="pform.active" type="checkbox" class="rounded border-slate-300"> Active (can be bought and renewed)</label>
            </div>
            <div class="sm:col-span-2">
                <span class="label">Prices</span>
                <div v-for="(pr, i) in pform.prices" :key="i" class="mb-2 flex items-center gap-2">
                    <select v-model="pr.currency" class="input w-28" :aria-label="`Currency ${i + 1}`"><option v-for="c in currencies" :key="c" :value="c">{{ c }}</option></select>
                    <input v-model="pr.amount" type="number" min="1" step="0.01" class="input flex-1" placeholder="Amount, e.g. 5000" :aria-label="`Amount ${i + 1}`">
                    <label class="inline-flex items-center gap-1 text-sm"><input v-model="pr.active" type="checkbox" class="rounded border-slate-300"> On</label>
                    <button type="button" class="btn-ghost text-sm text-red-600" :aria-label="`Remove price ${i + 1}`" @click="pform.prices.splice(i, 1)">✕</button>
                </div>
                <button v-if="pform.prices.length < currencies.length" type="button" class="text-sm text-brand-600 hover:underline" @click="addPrice">+ Add currency</button>
                <p class="mt-1 text-xs text-slate-500">Removed prices are switched off, not deleted (past payments refer to them). USD and other non-NGN currencies must be enabled on your Paystack account.</p>
                <p v-for="e in planErrors" :key="e" class="field-error">{{ e }}</p>
            </div>
        </form>
        <template #footer>
            <button class="btn-secondary" @click="planModal = false">Cancel</button>
            <button class="btn-primary" form="plan-form" :disabled="pform.processing">Save plan</button>
        </template>
    </Modal>

    <ConfirmDialog :open="!!refunding" title="Refund payment" confirm-label="Refund" danger :processing="busy"
        :message="refunding ? `Refund ${refunding.amount} to ${refunding.email} through Paystack? The access code keeps working until you suspend it or it expires.` : ''"
        @close="refunding = null" @confirm="refund" />
</template>
