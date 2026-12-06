<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import FlashToasts from '../components/FlashToasts.vue';
import SecretDialog from '../components/SecretDialog.vue';

const page = usePage();
const auth = computed(() => page.props.auth);
const menuOpen = ref(false);

const nav = [
    { href: '/admin', label: 'Overview', perm: 'stats.view', icon: 'M3 12l9-9 9 9M5 10v10h5v-6h4v6h5V10' },
    { href: '/admin/servers', label: 'Servers', perm: 'servers.manage', icon: 'M4 5h16v5H4zM4 14h16v5H4zM8 7.5h.01M8 16.5h.01' },
    { href: '/admin/privacy', label: 'Privacy features', perm: 'servers.manage', icon: 'M3 5h18l-7 8v6l-4 2v-8z' },
    { href: '/admin/codes', label: 'Access codes', perm: 'codes.manage', icon: 'M15 7a3 3 0 11-6 0 3 3 0 016 0zM12 10v11m0-4h3m-3-3h2' },
    { href: '/admin/billing', label: 'Access & billing', perm: 'codes.manage', icon: 'M3 7h18v10H3zM3 10h18M7 14h3' },
    { href: '/admin/devices', label: 'Devices', perm: 'codes.manage', icon: 'M7 3h10a1 1 0 011 1v16a1 1 0 01-1 1H7a1 1 0 01-1-1V4a1 1 0 011-1zM11 18h2' },
    { href: '/admin/security', label: 'Security events', perm: 'audit.view', icon: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z' },
    { href: '/admin/audit', label: 'Audit log', perm: 'audit.view', icon: 'M8 4h8l4 4v12a1 1 0 01-1 1H5a1 1 0 01-1-1V5a1 1 0 011-1h3M9 13h6M9 17h6' },
];
const items = computed(() => nav.filter((n) => (auth.value?.can || []).includes(n.perm)));
const active = (href) => (href === '/admin' ? page.url === '/admin' || page.url.startsWith('/admin?') : page.url.startsWith(href));

watch(() => page.url, () => (menuOpen.value = false));
const logout = () => router.post('/admin/logout');
</script>

<template>
    <div class="min-h-screen bg-slate-50">
        <!-- Sidebar -->
        <aside :class="['fixed inset-y-0 left-0 z-40 flex w-64 flex-col bg-ink text-slate-300 transition-transform lg:translate-x-0', menuOpen ? 'translate-x-0' : '-translate-x-full']">
            <div class="flex h-16 items-center gap-2.5 px-5">
                <svg class="h-7 w-7 text-brand-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z" /><path d="M9 12l2 2 4-4" />
                </svg>
                <div>
                    <div class="text-sm font-semibold text-white">Ashlab VPN</div>
                    <div class="text-xs text-slate-400">Admin</div>
                </div>
            </div>
            <nav class="flex-1 space-y-1 px-3 py-4" aria-label="Main">
                <Link v-for="item in items" :key="item.href" :href="item.href"
                    :class="['flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium', active(item.href) ? 'bg-white/10 text-white' : 'hover:bg-white/5 hover:text-white']"
                    :aria-current="active(item.href) ? 'page' : undefined">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="item.icon" /></svg>
                    {{ item.label }}
                </Link>
            </nav>
            <div class="border-t border-white/10 p-4">
                <div class="truncate text-sm font-medium text-white">{{ auth?.name }}</div>
                <div class="truncate text-xs text-slate-400">{{ auth?.email }}</div>
                <div class="mt-1 text-xs text-slate-500">{{ (auth?.roles || []).join(', ').replaceAll('_', ' ') }}</div>
                <button class="mt-3 w-full rounded-lg border border-white/15 px-3 py-1.5 text-sm hover:bg-white/5" @click="logout">Sign out</button>
            </div>
        </aside>
        <div v-if="menuOpen" class="fixed inset-0 z-30 bg-black/40 lg:hidden" @click="menuOpen = false" />

        <div class="lg:pl-64">
            <header class="sticky top-0 z-20 flex h-14 items-center border-b border-slate-200 bg-white/90 px-4 backdrop-blur lg:hidden">
                <button class="btn-ghost -ml-2" aria-label="Open menu" @click="menuOpen = true">
                    <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16" /></svg>
                </button>
                <span class="ml-2 font-semibold">Ashlab VPN Admin</span>
            </header>
            <main class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
                <slot />
            </main>
        </div>
        <FlashToasts />
        <SecretDialog />
    </div>
</template>
