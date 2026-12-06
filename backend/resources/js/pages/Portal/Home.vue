<script setup>
import { computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { flag } from '../../lib/format';


const form = useForm({ code: '' });
const billing = usePage().props.billing_enabled;
const format = (e) => {
    const raw = e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 32);
    form.code = raw.match(/.{1,5}/g)?.join('-') || '';
};
const submit = () => form.post('/login', { onError: () => form.reset() });
const focusSignIn = () => { document.getElementById('sign-in')?.scrollIntoView({ behavior: 'smooth', block: 'center' }); document.getElementById('code')?.focus({ preventScroll: true }); };
const props = defineProps({ locations: { type: Array, default: () => [] } });
const preview = computed(() => {
    const l = props.locations[0];
    return l ? `${flag(l.code)} ${l.cities[0]}, ${l.name} · your IP is hidden` : 'Your IP is hidden from the sites you visit';
});

const features = [
    { t: 'Hide your IP address', d: 'Sites see the address of an Ashlab server, not your home or office connection.', i: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z' },
    { t: 'No activity logs', d: 'We don\'t record the sites you visit, your DNS lookups or what you do. Only daily data totals per account.', i: 'M3 3l18 18M10.6 5.1A9.8 9.8 0 0112 5c5 0 9 4.5 10 7a12 12 0 01-2.6 3.8M6.6 6.6A12.4 12.4 0 002 12c1 2.5 5 7 10 7a9.9 9.9 0 005.4-1.6' },
    { t: 'Leak protection', d: 'WebRTC and DNS leak protection. If the server becomes unreachable, Chrome stops loading pages rather than exposing you.', i: 'M12 2v6m0 8v6M4.9 4.9l4.2 4.2m5.8 5.8l4.2 4.2M2 12h6m8 0h6' },
    { t: 'Switch on from anywhere', d: 'Turn the VPN on or off from the toolbar icon or from your account page here.', i: 'M7 12h10M12 7l5 5-5 5' },
    { t: 'Choose your location', d: 'Pick a country or city, or let Ashlab choose the fastest, least busy server.', i: 'M12 21s-7-6.2-7-11a7 7 0 0114 0c0 4.8-7 11-7 11zM12 12.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z' },
    { t: 'Your sites, your rules', d: 'Exclude sites such as your bank so they always use your normal connection.', i: 'M4 6h16M4 12h10M4 18h6' },
];
const steps = [
    ['Sign in', 'Enter the access code you were given. No email or password needed.'],
    ['Add the extension', 'Download Ashlab VPN for Chrome from your account page and add it to Chrome.'],
    ['Switch it on', 'Connect the extension to your account with one click, then switch the VPN on.'],
];
const faqs = [
    ['Does it protect my whole computer?', 'No. The Chrome extension protects traffic from Chrome only. Other apps keep using your normal connection.'],
    ['What do you log?', 'Your devices (name and type), when they were last active, and how much data your account used each day. Never the sites you visit, your DNS lookups or the content of your traffic.'],
    ['How many devices can I use?', 'Each access code has a device limit set by your administrator. Your account page shows your devices and lets you sign one out to free a slot.'],
    ['Will streaming services work?', 'Not reliably. Many streaming services block VPN and cloud server addresses, and we don\'t try to get around that.'],
    ['I lost my access code', billing
        ? 'If you bought it, use "Lost your code?" to get a new one by email. Otherwise ask your Ashlab administrator. The old code stops working; your plan is kept.'
        : 'Ask your Ashlab administrator. They can issue a new code; the old one stops working and your settings are kept.'],
];
</script>

<template>
    <Head title="Private browsing for Chrome" />

    <!-- Hero + sign-in -->
    <section class="relative -mx-4 overflow-hidden px-4 py-10 sm:-mx-6 sm:rounded-3xl sm:px-10 sm:py-14 lg:px-14"
        style="background: radial-gradient(120% 120% at 0% 0%, #1f57cf 0%, #0f172a 55%, #0b1120 100%)">
        <div class="pointer-events-none absolute -top-24 -right-24 h-72 w-72 rounded-full bg-brand-500/30 blur-3xl" aria-hidden="true" />
        <div class="relative grid items-center gap-10 lg:grid-cols-2 lg:gap-14">
            <div class="text-white">
                <p class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold tracking-wide text-brand-100 uppercase ring-1 ring-white/15">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-400" aria-hidden="true" /> Ashlab VPN for Chrome
                </p>
                <h1 class="mt-5 text-4xl font-semibold tracking-tight sm:text-5xl">Browse privately, from any network.</h1>
                <p class="mt-5 text-lg text-slate-300">Your browser's traffic goes through our own servers. Sites see our address, not yours, and we keep no record of what you do.</p>
                <div class="mt-7 flex flex-wrap gap-3">
                    <button class="btn bg-white px-5 py-2.5 text-base text-slate-900 hover:bg-brand-50" @click="focusSignIn">Sign in with your code</button>
                    <Link v-if="billing" href="/pricing" class="btn px-5 py-2.5 text-base text-white ring-1 ring-white/30 hover:bg-white/10">See plans</Link>
                    <a v-else href="#how" class="btn px-5 py-2.5 text-base text-white ring-1 ring-white/30 hover:bg-white/10">How it works</a>
                </div>
                <ul class="mt-8 flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-300">
                    <li class="flex items-center gap-2"><svg class="h-4 w-4 text-emerald-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M5 12l5 5L20 7" /></svg>No activity logs</li>
                    <li class="flex items-center gap-2"><svg class="h-4 w-4 text-emerald-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M5 12l5 5L20 7" /></svg>Leak protection</li>
                    <li v-if="locations.length" class="flex items-center gap-2"><svg class="h-4 w-4 text-emerald-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M5 12l5 5L20 7" /></svg>Servers in {{ locations.length }} {{ locations.length === 1 ? 'country' : 'countries' }}</li>
                </ul>
            </div>

            <div id="sign-in" class="rounded-2xl bg-white p-6 shadow-2xl shadow-black/30 sm:p-8">
                <div class="mb-6 flex items-center gap-3 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200" aria-hidden="true">
                    <span class="relative flex h-10 w-10 items-center justify-center rounded-full bg-emerald-100">
                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-300 opacity-40" />
                        <svg class="relative h-5 w-5 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z" /><path d="M9 12l2 2 4-4" /></svg>
                    </span>
                    <div class="min-w-0 text-sm">
                        <div class="font-semibold text-slate-900">Protected</div>
                        <div class="truncate text-slate-500">{{ preview }}</div>
                    </div>
                </div>
                <h2 class="text-xl font-semibold">Sign in</h2>
                <p class="mt-1 text-sm text-slate-500">Use your access code. Signing in here doesn't use one of your device slots.</p>
                <form class="mt-5 space-y-4" @submit.prevent="submit">
                    <div>
                        <label class="label" for="code">Access code</label>
                        <input id="code" :value="form.code" class="input py-2.5 text-center font-mono tracking-wider uppercase" autocomplete="off" spellcheck="false"
                            placeholder="XXXXX-XXXXX-XXXXX-XXXXX" required @input="format">
                        <p v-if="form.errors.code" class="field-error">{{ form.errors.code }}</p>
                    </div>
                    <button class="btn-primary w-full py-2.5 text-base" :disabled="form.processing">{{ form.processing ? 'Signing in…' : 'Sign in' }}</button>
                </form>
                <p v-if="billing" class="mt-5 text-sm text-slate-500">No code yet? <Link href="/pricing" class="font-medium text-brand-600 hover:underline">Buy a plan</Link> · <Link href="/billing/recover" class="text-brand-600 hover:underline">Lost your code?</Link></p>
                <p v-else class="mt-5 text-sm text-slate-500">No code yet? Ask your Ashlab administrator.</p>
            </div>
        </div>
    </section>

    <!-- Features -->
    <section class="mt-20" aria-labelledby="features-title">
        <h2 id="features-title" class="text-2xl font-semibold tracking-tight">What you get</h2>
        <div class="mt-6 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="f in features" :key="f.t" class="card p-5 transition hover:-translate-y-0.5 hover:shadow-md">
                <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-brand-50 ring-1 ring-brand-100"><svg class="h-5 w-5 text-brand-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="f.i" /></svg></span>
                <h3 class="mt-4 font-semibold text-slate-900">{{ f.t }}</h3>
                <p class="mt-1 text-sm text-slate-600">{{ f.d }}</p>
            </div>
        </div>
    </section>

    <!-- How it works -->
    <section id="how" class="mt-20 scroll-mt-8" aria-labelledby="how-title">
        <h2 id="how-title" class="text-2xl font-semibold tracking-tight">How it works</h2>
        <ol class="mt-6 grid gap-5 sm:grid-cols-3">
            <li v-for="([t, d], i) in steps" :key="t" class="card p-5">
                <span class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-600 text-sm font-semibold text-white">{{ i + 1 }}</span>
                <h3 class="mt-3 font-semibold text-slate-900">{{ t }}</h3>
                <p class="mt-1 text-sm text-slate-600">{{ d }}</p>
            </li>
        </ol>
    </section>

    <!-- Locations -->
    <section v-if="locations.length" class="mt-20" aria-labelledby="loc-title">
        <h2 id="loc-title" class="text-2xl font-semibold tracking-tight">Server locations</h2>
        <ul class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <li v-for="l in locations" :key="l.code" class="card flex items-center gap-3 px-4 py-3">
                <span class="text-2xl" aria-hidden="true">{{ flag(l.code) }}</span>
                <div class="min-w-0">
                    <div class="font-medium text-slate-900">{{ l.name }}</div>
                    <div class="truncate text-xs text-slate-500">{{ l.cities.join(', ') }}</div>
                </div>
            </li>
        </ul>
    </section>

    <!-- FAQ -->
    <section class="mt-20" aria-labelledby="faq-title">
        <h2 id="faq-title" class="text-2xl font-semibold tracking-tight">Questions</h2>
        <div class="mt-6 divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
            <details v-for="[q, a] in faqs" :key="q" class="group px-5 py-4">
                <summary class="flex cursor-pointer list-none items-center justify-between font-medium text-slate-900">
                    {{ q }}<span class="ml-4 text-slate-400 transition group-open:rotate-45" aria-hidden="true">+</span>
                </summary>
                <p class="mt-2 text-sm text-slate-600">{{ a }}</p>
            </details>
        </div>
    </section>

    <section class="mt-20 rounded-3xl px-6 py-12 text-center text-white sm:px-10" style="background: radial-gradient(120% 140% at 100% 0%, #1f57cf 0%, #0f172a 60%)">
        <h2 class="text-2xl font-semibold">Ready to browse privately?</h2>
        <p class="mt-2 text-slate-300">{{ billing ? 'Buy a plan in a minute with Paystack, or sign in with your access code.' : 'Sign in with your access code to get the extension.' }}</p>
        <div class="mt-6 flex flex-wrap justify-center gap-3">
            <a href="#sign-in" class="btn bg-white px-6 py-2.5 text-base text-slate-900 hover:bg-brand-50" @click.prevent="focusSignIn">Sign in</a>
            <Link v-if="billing" href="/pricing" class="btn px-6 py-2.5 text-base text-white ring-1 ring-white/30 hover:bg-white/10">See plans</Link>
        </div>
    </section>
</template>
