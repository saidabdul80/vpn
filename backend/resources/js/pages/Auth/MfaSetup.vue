<script setup>
import { onMounted, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import QRCode from 'qrcode';
import AuthLayout from '../../layouts/AuthLayout.vue';
import CopyButton from '../../components/CopyButton.vue';

const props = defineProps({ secret: String, otpauth_uri: String, email: String });
const qr = ref('');
onMounted(async () => { qr.value = await QRCode.toDataURL(props.otpauth_uri, { margin: 1, width: 200 }); });
const form = useForm({ otp: '' });
const submit = () => form.post('/admin/mfa/setup', { onError: () => form.reset('otp') });
const grouped = props.secret.match(/.{1,4}/g).join(' ');
</script>

<template>
    <Head title="Set up two-factor authentication" />
    <AuthLayout title="Set up two-factor authentication" :subtitle="`Required for every admin. Account: ${email}`">
        <ol class="space-y-4 text-sm text-slate-700">
            <li>
                <p class="font-medium">1. Scan this QR code with an authenticator app</p>
                <p class="text-slate-500">e.g. Google Authenticator, 1Password, Authy, Aegis.</p>
                <img v-if="qr" :src="qr" alt="QR code for your authenticator app" class="mx-auto mt-3 h-48 w-48 rounded border border-slate-200">
                <details class="mt-2">
                    <summary class="cursor-pointer text-brand-600">Can't scan? Enter the key manually</summary>
                    <div class="mt-2 flex items-center gap-2 rounded bg-slate-50 px-3 py-2">
                        <code class="flex-1 font-mono text-xs break-all">{{ grouped }}</code><CopyButton :text="secret" />
                    </div>
                </details>
            </li>
            <li>
                <p class="font-medium">2. Enter the 6-digit code it shows</p>
                <form class="mt-2 space-y-3" @submit.prevent="submit">
                    <input v-model="form.otp" class="input text-center font-mono text-lg tracking-[0.4em]" inputmode="numeric"
                        autocomplete="one-time-code" pattern="\d{6}" maxlength="6" aria-label="6-digit code" required>
                    <p v-if="form.errors.otp" class="field-error">{{ form.errors.otp }}</p>
                    <button class="btn-primary w-full" :disabled="form.processing">Turn on and continue</button>
                </form>
            </li>
        </ol>
    </AuthLayout>
</template>
