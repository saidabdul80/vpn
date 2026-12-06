<script setup>
import { onMounted } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import CodeReveal from '../../components/CodeReveal.vue';
import { date } from '../../lib/format';

const props = defineProps({
    status: String, purpose: String, reference: String, plan: String, amount: String, valid_until: String,
    email: String, code: String, code_already_shown: Boolean,
});
// Card payments sometimes settle a few seconds after the redirect.
onMounted(() => { if (props.status === 'pending') setTimeout(() => router.reload(), 4000); });
</script>

<template>
    <Head title="Payment" />
    <div class="mx-auto max-w-lg">
        <div class="card p-6 sm:p-8">
            <template v-if="status === 'success'">
                <h1 class="text-2xl font-semibold">Payment received</h1>
                <p class="mt-2 text-slate-600">{{ plan }} · {{ amount }}<span v-if="valid_until"> · valid until {{ date(valid_until) }}</span></p>
                <div v-if="code" class="mt-6"><CodeReveal :code="code" /></div>
                <p v-else-if="purpose === 'new' && code_already_shown" class="mt-4 text-sm text-slate-600">
                    Your code was shown when you paid and emailed{{ email ? ` to ${email}` : '' }}. Lost it?
                    <Link href="/billing/recover" class="text-brand-600 hover:underline">Get a new one</Link>.
                </p>
                <p v-else class="mt-4 text-sm text-slate-600">Your access code is unchanged and now runs for longer. A receipt is on its way{{ email ? ` to ${email}` : '' }}.</p>
                <div class="mt-6 flex gap-3">
                    <Link href="/" class="btn-primary">{{ code ? 'Sign in with this code' : 'Go to your account' }}</Link>
                </div>
            </template>
            <template v-else-if="status === 'pending'">
                <h1 class="text-2xl font-semibold">Confirming your payment…</h1>
                <p class="mt-2 text-slate-600">This usually takes a few seconds. Keep this page open.</p>
                <div class="mt-6 h-1.5 w-full overflow-hidden rounded bg-slate-100"><div class="h-full w-1/3 animate-pulse rounded bg-brand-500" /></div>
            </template>
            <template v-else>
                <h1 class="text-2xl font-semibold">Payment not completed</h1>
                <p class="mt-2 text-slate-600">{{ status === 'abandoned' ? 'The payment was cancelled.' : 'The payment did not go through.' }} You have not been charged for this attempt.</p>
                <Link href="/pricing" class="btn-primary mt-6">Try again</Link>
            </template>
            <p class="mt-6 text-xs text-slate-400">Reference {{ reference }}</p>
        </div>
    </div>
</template>
