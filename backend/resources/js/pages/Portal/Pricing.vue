<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import Modal from '../../components/Modal.vue';

const props = defineProps({ plans: Array, signed_in: Boolean });

const currencies = computed(() => [...new Set(props.plans.flatMap((p) => p.prices.map((x) => x.currency)))]);
const currency = ref(currencies.value.includes('NGN') ? 'NGN' : currencies.value[0]);
const priceOf = (plan) => plan.prices.find((p) => p.currency === currency.value);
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
    <div class="text-center">
        <h1 class="text-3xl font-semibold tracking-tight sm:text-4xl">Simple plans</h1>
        <p class="mt-3 text-slate-600">Pay once with Paystack and get an access code right away. No account or password needed.</p>
        <div v-if="currencies.length > 1" class="mt-5 inline-flex rounded-lg border border-slate-200 bg-white p-1" role="radiogroup" aria-label="Currency">
            <button v-for="c in currencies" :key="c" role="radio" :aria-checked="currency === c"
                :class="['rounded-md px-3 py-1 text-sm font-medium', currency === c ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-50']"
                @click="currency = c">{{ c }}</button>
        </div>
    </div>

    <div class="mt-10 grid gap-6 md:grid-cols-2 lg:grid-cols-3">
        <section v-for="plan in plans" :key="plan.id" class="card flex flex-col p-6">
            <h2 class="text-lg font-semibold">{{ plan.name }}</h2>
            <p v-if="plan.description" class="mt-1 text-sm text-slate-500">{{ plan.description }}</p>
            <p class="mt-4">
                <span class="text-3xl font-semibold tabular-nums">{{ priceOf(plan)?.amount || '—' }}</span>
                <span class="text-sm text-slate-500"> / {{ period(plan.duration_days) }}</span>
            </p>
            <ul class="mt-4 flex-1 space-y-2 text-sm text-slate-600">
                <li>✓ Up to {{ plan.device_limit }} {{ plan.device_limit === 1 ? 'device' : 'devices' }}</li>
                <li v-for="f in plan.features" :key="f">✓ {{ f }}</li>
                <li>✓ No activity logs</li>
            </ul>
            <button class="btn-primary mt-6 w-full" :disabled="!priceOf(plan)" @click="openBuy(plan)">{{ priceOf(plan) ? 'Buy' : `Not available in ${currency}` }}</button>
            <button v-if="plan.trial_days" class="btn-ghost mt-2 w-full text-sm" @click="openTrial(plan)">Try free for {{ plan.trial_days }} days</button>
        </section>
    </div>

    <p class="mt-10 text-center text-sm text-slate-500">
        Already have a code? <Link :href="signed_in ? '/account' : '/'" class="text-brand-600 hover:underline">{{ signed_in ? 'Go to your account' : 'Sign in' }}</Link>
        · <Link href="/billing/recover" class="text-brand-600 hover:underline">Lost your code?</Link>
    </p>
    <p class="mt-2 text-center text-xs text-slate-400">Protects Chrome traffic. Streaming services often block VPNs.</p>

    <Modal :open="!!buying" :title="buying ? `Buy ${buying.name}` : ''" @close="buying = null">
        <form id="buy-form" class="space-y-3" @submit.prevent="pay">
            <p class="text-sm text-slate-600">{{ priceOf(buying || plans[0])?.amount }} for {{ buying ? period(buying.duration_days) : '' }}. You pay on Paystack's secure page, then come back here for your code.</p>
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
