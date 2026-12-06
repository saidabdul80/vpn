<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AuthLayout from '../../layouts/AuthLayout.vue';

const form = useForm({ email: '', password: '' });
const submit = () => form.post('/admin/login', { onFinish: () => form.reset('password') });
</script>

<template>
    <Head title="Sign in" />
    <AuthLayout title="Sign in" subtitle="Administrators only. Two-factor authentication is required.">
        <form class="space-y-4" @submit.prevent="submit">
            <div>
                <label class="label" for="email">Email</label>
                <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required autofocus>
                <p v-if="form.errors.email" class="field-error">{{ form.errors.email }}</p>
            </div>
            <div>
                <label class="label" for="password">Password</label>
                <input id="password" v-model="form.password" type="password" class="input" autocomplete="current-password" required>
                <p v-if="form.errors.password" class="field-error">{{ form.errors.password }}</p>
            </div>
            <button class="btn-primary w-full" :disabled="form.processing">Continue</button>
        </form>
    </AuthLayout>
</template>
