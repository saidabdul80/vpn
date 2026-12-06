<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import CodeReveal from '../../components/CodeReveal.vue';

const props = defineProps({ plan: Object, action: String, code: String, claimed: Boolean });
const busy = ref(false);
const claim = () => { busy.value = true; router.post(props.action, {}, { onFinish: () => (busy.value = false) }); };
</script>

<template>
    <Head title="Free trial" />
    <div class="mx-auto max-w-lg card p-6 sm:p-8">
        <h1 class="text-2xl font-semibold">Free trial: {{ plan.name }}</h1>
        <template v-if="code">
            <p class="mt-2 text-slate-600">Your code works for {{ plan.trial_days }} days.</p>
            <div class="mt-6"><CodeReveal :code="code" /></div>
            <Link href="/" class="btn-primary mt-6">Sign in with this code</Link>
        </template>
        <template v-else-if="claimed">
            <p class="mt-2 text-slate-600">This email address has already used its free trial. You can buy a plan instead.</p>
            <Link href="/pricing" class="btn-primary mt-6">See plans</Link>
        </template>
        <template v-else>
            <p class="mt-2 text-slate-600">Get your access code for a {{ plan.trial_days }}-day trial. No card needed.</p>
            <button class="btn-primary mt-6" :disabled="busy" @click="claim">Get my code</button>
        </template>
    </div>
</template>
