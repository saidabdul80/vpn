<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import CodeReveal from '../../components/CodeReveal.vue';

const props = defineProps({ stage: String, action: String, code: String });
const form = useForm({ email: '' });
const busy = ref(false);
const confirm = () => { busy.value = true; router.post(props.action, {}, { onFinish: () => (busy.value = false) }); };
</script>

<template>
    <Head title="Recover your access code" />
    <div class="mx-auto max-w-lg card p-6 sm:p-8">
        <h1 class="text-2xl font-semibold">Recover your access code</h1>
        <template v-if="stage === 'request'">
            <p class="mt-2 text-slate-600">Enter the email you used to buy your plan. We'll send a link that issues a new code. Codes given to you by an administrator can only be replaced by them.</p>
            <form class="mt-6 space-y-3" @submit.prevent="form.post('/billing/recover', { preserveScroll: true })">
                <div><label class="label" for="rec-email">Email</label><input id="rec-email" v-model="form.email" type="email" required autocomplete="email" class="input">
                    <p v-if="form.errors.email" class="field-error">{{ form.errors.email }}</p></div>
                <button class="btn-primary w-full" :disabled="form.processing">Send link</button>
            </form>
        </template>
        <template v-else-if="stage === 'confirm'">
            <p class="mt-2 text-slate-600">Get a new code now? Your old code stops working and all your devices are signed out. Your plan and its end date stay the same.</p>
            <button class="btn-primary mt-6" :disabled="busy" @click="confirm">Issue a new code</button>
        </template>
        <template v-else-if="stage === 'done'">
            <div class="mt-6"><CodeReveal :code="code" /></div>
            <Link href="/" class="btn-primary mt-6">Sign in with your new code</Link>
        </template>
        <template v-else>
            <p class="mt-2 text-slate-600">This link has expired or was already used.</p>
            <Link href="/billing/recover" class="btn-primary mt-6">Send a new link</Link>
        </template>
    </div>
</template>
