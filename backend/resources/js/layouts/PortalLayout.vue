<script setup>
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import FlashToasts from '../components/FlashToasts.vue';

const page = usePage();
const signedIn = computed(() => page.url.startsWith('/account'));
</script>

<template>
    <div class="flex min-h-screen flex-col bg-slate-50">
        <header class="border-b border-slate-200 bg-white">
            <div class="mx-auto flex h-16 max-w-5xl items-center justify-between px-4 sm:px-6">
                <Link href="/" class="flex items-center gap-2.5">
                    <svg class="h-7 w-7 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z" /><path d="M9 12l2 2 4-4" />
                    </svg>
                    <span class="text-lg font-semibold">Ashlab VPN</span>
                </Link>
                <div class="flex items-center gap-2">
                    <Link v-if="page.props.billing_enabled" href="/pricing" class="btn-ghost">Pricing</Link>
                    <button v-if="signedIn" class="btn-ghost" @click="router.post('/account/logout')">Sign out</button>
                </div>
            </div>
        </header>
        <main class="mx-auto w-full max-w-5xl flex-1 px-4 py-8 sm:px-6 sm:py-12"><slot /></main>
        <footer class="border-t border-slate-200 bg-white py-6 text-center text-xs text-slate-500">
            Ashlab VPN · No logs of the sites you visit · Ashlab Technologies
        </footer>
        <FlashToasts />
    </div>
</template>
