<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthLayout from '../../layouts/AuthLayout.vue';

const recovery = ref(false);
const form = useForm({ otp: '' });
const submit = () => form.post('/admin/login/code', { onError: () => form.reset('otp') });
</script>

<template>
    <Head title="Verification code" />
    <AuthLayout title="Verification code" :subtitle="recovery ? 'Enter one of your recovery codes. Each works once.' : 'Enter the 6-digit code from your authenticator app.'">
        <form class="space-y-4" @submit.prevent="submit">
            <div>
                <label class="label" for="otp">{{ recovery ? 'Recovery code' : 'Code' }}</label>
                <input v-if="!recovery" id="otp" v-model="form.otp" class="input text-center font-mono text-lg tracking-[0.4em]" inputmode="numeric"
                    autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required autofocus>
                <input v-else id="otp" v-model="form.otp" class="input font-mono uppercase" autocomplete="off" placeholder="XXXXX-XXXXX" required autofocus>
                <p v-if="form.errors.otp" class="field-error">{{ form.errors.otp }}</p>
            </div>
            <button class="btn-primary w-full" :disabled="form.processing">Sign in</button>
        </form>
        <div class="mt-4 flex justify-between text-sm">
            <button class="text-brand-600 hover:underline" @click="recovery = !recovery; form.reset()">{{ recovery ? 'Use authenticator code' : 'Use a recovery code' }}</button>
            <Link href="/admin/login" class="text-slate-500 hover:underline">Start over</Link>
        </div>
    </AuthLayout>
</template>
