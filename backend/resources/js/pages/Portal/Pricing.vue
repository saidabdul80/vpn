<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import Modal from '../../components/Modal.vue';

const props = defineProps({ plans: Array, signed_in: Boolean });

const currencies = computed(() => [...new Set(props.plans.flatMap((p) => p.prices.map((x) => x.currency)))]);
const currency = ref(currencies.value.includes('NGN') ? 'NGN' : currencies.value[0]);
const priceOf = (plan) => plan.prices.find((p) => p.currency === currency.value);
const fmt = (minor) => {
    const sym = { NGN: '₦', USD: '$', GHS: 'GH₵', ZAR: 'R', KES: 'KSh' }[currency.value] ?? `${currency.value} `;
    return sym + (minor / 100).toLocaleString('en', { maximumFractionDigits: minor % 100 ? 2 : 0, minimumFractionDigits: minor % 100 ? 2 : 0 });
};
// Price per 30 days, shown under plans longer than a month.
const perMonth = (plan) => {
    const p = priceOf(plan);
    return p && plan.duration_days > 31 ? `about ${fmt(Math.round((p.amount_minor * 30) / plan.duration_days / 100) * 100)} a month` : '';
};
// Longest plan that is cheaper per day than the shortest one gets a "Best value" badge.
const best = computed(() => {
    const priced = props.plans.map((pl) => ({ pl, p: priceOf(pl) })).filter((x) => x.p);
    if (priced.length < 2) return null;
    const daily = (x) => x.p.amount_minor / x.pl.duration_days;
    const shortest = priced.reduce((a, b) => (b.pl.duration_days < a.pl.duration_days ? b : a));
    const longest = priced.reduce((a, b) => (b.pl.duration_days > a.pl.duration_days ? b : a));
    const save = Math.round((1 - daily(longest) / daily(shortest)) * 100);
    return longest !== shortest && save >= 5 ? { id: longest.pl.id, save } : null;
});
const period = (d) => (d % 365 === 0 ? (d === 365 ? 'year' : `${d / 365} years`) : d % 30 === 0 ? (d === 30 ? 'month' : `${d / 30} months`) : `${d} days`);

const buying = ref(null);
const buy = useForm({ plan_price_id: '', email: '' });
const openBuy = (plan) => {
    buying.value = plan;
    buy.plan_price_id = priceOf(plan)?.id || '';
    buy.clearErrors();
};
const pay = () => buy.post('/billing/checkout');

const trialPlan = ref(null);
const trial = useForm({ plan_id: '', email: '' });
const openTrial = (plan) => { trialPlan.value = plan; trial.plan_id = plan.id; trial.clearErrors(); };
const startTrial = () => trial.post('/billing/trial', { preserveScroll: true, onSuccess: () => { trialPlan.value = null; trial.reset('email'); } });
</script>

<template>
    <Head title="Pricing" />
    <div class="mx-auto max-w-2xl text-center">
        <p class="text-sm font-semibold tracking-wide text-brand-600 uppercase">Pricing</p>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight sm:text-4xl">Private browsing, one simple price</h1>
        <p class="mt-3 text-slate-600">Pay securely with Paystack and get your access code straight away. No account or password. Plans renew automatically; turn that off any time.</p>
        <div v-if="currencies.length > 1" class="mt-6 inline-flex rounded-full border border-slate-200 bg-white p-1 shadow-sm" role="radiogroup" aria-label="Currency">
            <button v-for="c in currencies" :key="c" role="radio" :aria-checked="currency === c"
                :class="['rounded-full px-4 py-1.5 text-sm font-medium transition', currency === c ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-50']"
                @click="currency = c">{{ c }}</button>
        </div>
    </div>

    <div :class="['mx-auto mt-10 grid gap-6', plans.length === 1 ? 'max-w-sm' : plans.length === 2 ? 'max-w-3xl md:grid-cols-2' : 'md:grid-cols-2 lg:grid-cols-3']">
        <section v-for="plan in plans" :key="plan.id"
            :class="['relative flex flex-col rounded-2xl bg-white p-6 sm:p-7', plan.id === best?.id ? 'shadow-xl ring-2 ring-brand-600' : 'shadow-sm ring-1 ring-slate-200']">
            <span v-if="plan.id === best?.id" class="absolute -top-3 left-6 rounded-full bg-brand-600 px-3 py-0.5 text-xs font-semibold text-white">Best value · save {{ best.save }}%</span>
            <h2 class="text-lg font-semibold">{{ plan.name }}</h2>
            <p class="mt-1 min-h-10 text-sm text-slate-500">{{ plan.description }}</p>
            <p class="mt-5 flex items-baseline gap-1">
                <span class="text-4xl font-semibold tracking-tight tabular-nums">{{ priceOf(plan)?.amount || '—' }}</span>
                <span class="text-sm text-slate-500">/ {{ period(plan.duration_days) }}</span>
            </p>
            <p class="mt-1 h-5 text-xs text-slate-500">{{ perMonth(plan) }}</p>
            <button class="btn-primary mt-6 w-full py-2.5" :disabled="!priceOf(plan)" @click="openBuy(plan)">{{ priceOf(plan) ? `Get ${plan.name}` : `Not available in ${currency}` }}</button>
            <button v-if="plan.trial_days" class="mt-2 w-full rounded-lg py-2 text-sm font-medium text-brand-700 hover:bg-brand-50" @click="openTrial(plan)">Try free for {{ plan.trial_days }} days</button>
            <ul class="mt-6 space-y-2.5 border-t border-slate-100 pt-6 text-sm text-slate-700">
                <li v-for="f in [`Up to ${plan.device_limit} ${plan.device_limit === 1 ? 'device' : 'devices'}`, ...plan.features, 'No activity logs', 'Leak protection']" :key="f" class="flex gap-2.5">
                    <svg class="mt-0.5 h-4 w-4 shrink-0 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M5 12l5 5L20 7" /></svg>{{ f }}
                </li>
            </ul>
        </section>
    </div>

    <div class="mx-auto mt-12 grid max-w-3xl gap-4 text-sm sm:grid-cols-3">
        <div class="flex items-start gap-3"><span class="text-lg" aria-hidden="true">🔒</span><p class="text-slate-600"><span class="font-medium text-slate-900">Secure payment.</span> Cards, bank transfer and USSD through Paystack. We never see your card.</p></div>
        <div class="flex items-start gap-3"><span class="text-lg" aria-hidden="true">⚡</span><p class="text-slate-600"><span class="font-medium text-slate-900">Instant access.</span> Your code appears as soon as the payment clears, and is emailed to you.</p></div>
        <div class="flex items-start gap-3"><span class="text-lg" aria-hidden="true">↺</span><p class="text-slate-600"><span class="font-medium text-slate-900">Cancel any time.</span> Turn off renewal from your account; you keep access until the period ends.</p></div>
    </div>

    <p class="mt-10 text-center text-sm text-slate-500">
        Already have a code? <Link :href="signed_in ? '/account' : '/'" class="font-medium text-brand-600 hover:underline">{{ signed_in ? 'Go to your account' : 'Sign in' }}</Link>
        · <Link href="/billing/recover" class="text-brand-600 hover:underline">Lost your code?</Link>
    </p>
    <p class="mt-2 text-center text-xs text-slate-400">Protects Chrome traffic. Streaming services often block VPNs.</p>

    <Modal :open="!!buying" :title="buying ? `Buy ${buying.name}` : ''" @close="buying = null">
        <form id="buy-form" class="space-y-3" @submit.prevent="pay">
            <p class="text-sm text-slate-600">{{ priceOf(buying || plans[0])?.amount }} for {{ buying ? period(buying.duration_days) : '' }}, renewing automatically (you can turn that off). You pay on Paystack's secure page, then come back here for your code.</p>
            <div>
                <label class="label" for="buy-email">Email</label>
                <input id="buy-email" v-model="buy.email" type="email" required autocomplete="email" class="input">
                <p class="mt-1 text-xs text-slate-500">For your receipt, your code and code recovery. Never used for marketing.</p>
                <p v-if="buy.errors.email" class="field-error">{{ buy.errors.email }}</p>
                <p v-if="buy.errors.plan_price_id" class="field-error">{{ buy.errors.plan_price_id }}</p>
            </div>
        </form>
        <template #footer>
            <button class="btn-secondary" @click="buying = null">Cancel</button>
            <button class="btn-primary" form="buy-form" :disabled="buy.processing">{{ buy.processing ? 'Opening Paystack…' : 'Continue to payment' }}</button>
        </template>
    </Modal>

    <Modal :open="!!trialPlan" :title="trialPlan ? `Free trial: ${trialPlan.name}` : ''" @close="trialPlan = null">
        <form id="trial-form" class="space-y-3" @submit.prevent="startTrial">
            <p class="text-sm text-slate-600">We'll email you a link. Open it to get a code valid for {{ trialPlan?.trial_days }} days. One trial per email address; no card needed.</p>
            <div>
                <label class="label" for="trial-email">Email</label>
                <input id="trial-email" v-model="trial.email" type="email" required autocomplete="email" class="input">
                <p v-if="trial.errors.email" class="field-error">{{ trial.errors.email }}</p>
            </div>
        </form>
        <template #footer>
            <button class="btn-secondary" @click="trialPlan = null">Cancel</button>
            <button class="btn-primary" form="trial-form" :disabled="trial.processing">Email me the link</button>
        </template>
    </Modal>
</template>
