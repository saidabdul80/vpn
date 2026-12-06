<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import ConfirmDialog from './ConfirmDialog.vue';
import { date } from '../lib/format';

// Account page: plan, renewal, payment history (Phase 8).
const props = defineProps({ billing: Object });
const sub = computed(() => props.billing.subscription);
const statusText = computed(() => ({
    trialing: 'Free trial', active: 'Active', past_due: 'Payment overdue', cancelled: 'Cancelled', expired: 'Expired',
}[sub.value?.status] || ''));

const prices = computed(() => props.billing.plans.flatMap((p) => p.prices.map((pr) => ({ ...pr, plan: p.name, planId: p.id }))));
const renew = useForm({ plan_price_id: '', email: sub.value?.email || '', renew: true });
const startRenew = () => {
    if (!renew.plan_price_id) {
        const same = prices.value.find((p) => p.planId === sub.value?.plan_id) || prices.value[0];
        renew.plan_price_id = same?.id || '';
    }
    renew.post('/billing/checkout');
};
const confirmingCancel = ref(false);
const cancel = () => router.post('/account/billing/cancel', {}, { preserveScroll: true, onFinish: () => (confirmingCancel.value = false) });
const resume = () => router.post('/account/billing/resume', {}, { preserveScroll: true });
</script>

<template>
    <section class="card p-6" aria-labelledby="plan-title">
        <div class="flex items-baseline justify-between">
            <h2 id="plan-title" class="text-lg font-semibold">Plan</h2>
            <span v-if="sub" :class="['rounded-full px-2 py-0.5 text-xs font-medium', ['active', 'trialing'].includes(sub.status) ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800']">{{ statusText }}</span>
        </div>

        <template v-if="sub">
            <p class="mt-2 font-medium">{{ sub.plan }}</p>
            <p class="text-sm text-slate-500">
                <template v-if="['active', 'trialing', 'past_due'].includes(sub.status)">
                    {{ sub.auto_renew ? `Renews ${date(sub.current_period_end)}` : `Ends ${date(sub.current_period_end)}` }}<span v-if="sub.auto_renew && sub.card"> · {{ sub.card }}</span>
                </template>
                <template v-else>Ended {{ date(sub.current_period_end) }}</template>
            </p>
            <div class="mt-4 flex flex-wrap gap-2">
                <button v-if="sub.auto_renew" class="btn-secondary" @click="confirmingCancel = true">Turn off auto-renew</button>
                <button v-else-if="sub.can_auto_renew && ['active', 'past_due'].includes(sub.status)" class="btn-secondary" @click="resume">Turn on auto-renew</button>
            </div>
        </template>
        <p v-else-if="billing.complimentary" class="mt-2 text-sm text-slate-600">Your access was given to you and is not billed.</p>

        <form v-if="billing.enabled && prices.length && !billing.complimentary" class="mt-5 space-y-3 border-t border-slate-100 pt-4" @submit.prevent="startRenew">
            <h3 class="text-sm font-semibold">{{ sub && ['active', 'trialing', 'past_due'].includes(sub.status) ? 'Pay for more time' : 'Renew' }}</h3>
            <p class="text-xs text-slate-500">Your access code stays the same. Paid time is added after your current period.</p>
            <div>
                <label class="label" for="renew-price">Plan</label>
                <select id="renew-price" v-model="renew.plan_price_id" class="input">
                    <option value="" disabled>Choose…</option>
                    <option v-for="p in prices" :key="p.id" :value="p.id">{{ p.plan }} · {{ p.amount }}</option>
                </select>
            </div>
            <div>
                <label class="label" for="renew-email">Email for the receipt</label>
                <input id="renew-email" v-model="renew.email" type="email" class="input" required autocomplete="email">
                <p v-if="renew.errors.email" class="field-error">{{ renew.errors.email }}</p>
            </div>
            <button class="btn-primary w-full" :disabled="renew.processing || !renew.plan_price_id">Continue to payment</button>
        </form>

        <div v-if="billing.payments.length" class="mt-5 border-t border-slate-100 pt-4">
            <h3 class="mb-2 text-sm font-semibold">Payments</h3>
            <ul class="space-y-1.5 text-sm">
                <li v-for="p in billing.payments" :key="p.id" class="flex justify-between gap-3">
                    <span class="text-slate-600">{{ date(p.date) }} · {{ p.amount }}<span v-if="p.status === 'refunded'" class="text-amber-700"> · refunded</span></span>
                    <a v-if="p.invoice_id" :href="`/account/invoices/${p.invoice_id}`" class="text-brand-600 hover:underline">{{ p.invoice_number }}</a>
                </li>
            </ul>
        </div>

        <ConfirmDialog :open="confirmingCancel" title="Turn off automatic renewal?" confirm-label="Turn off"
            :message="`You keep access until ${sub ? date(sub.current_period_end) : ''}. After that the code stops working unless you renew.`"
            @close="confirmingCancel = false" @confirm="cancel" />
    </section>
</template>
