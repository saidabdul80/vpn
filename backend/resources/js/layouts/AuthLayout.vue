<script setup>
import FlashToasts from '../components/FlashToasts.vue';
import SecretDialog from '../components/SecretDialog.vue';

defineProps({ title: String, subtitle: String });
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-slate-100 px-4 py-12">
        <div class="w-full max-w-sm">
            <div class="mb-6 flex items-center justify-center gap-2.5">
                <svg class="h-8 w-8 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z" /><path d="M9 12l2 2 4-4" />
                </svg>
                <span class="text-lg font-semibold">Ashlab VPN Admin</span>
            </div>
            <div class="card p-6">
                <h1 class="text-lg font-semibold">{{ title }}</h1>
                <p v-if="subtitle" class="mt-1 text-sm text-slate-500">{{ subtitle }}</p>
                <div class="mt-5"><slot /></div>
            </div>
        </div>
        <FlashToasts />
        <SecretDialog />
    </div>
</template>
