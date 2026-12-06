<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import ConfirmDialog from './ConfirmDialog.vue';
import { dateTime } from '../lib/format';

// Dedicated IP controls for one server (Phase 7).
const props = defineProps({ server: Object, dedicated: Object });
const d = computed(() => props.dedicated);
const busy = ref(false);
const confirming = ref(null); // 'mark-on' | 'mark-off' | 'release'

const post = (op, data = {}) => {
    busy.value = true;
    router.post(`/admin/servers/${props.server.id}/dedicated/${op}`, data, {
        preserveScroll: true,
        onFinish: () => { busy.value = false; confirming.value = null; },
    });
};

// Code picker
const query = ref('');
const results = ref([]);
const picked = ref(null);
const force = ref(false);
let timer;
watch(query, (q) => {
    clearTimeout(timer);
    picked.value = null;
    timer = setTimeout(async () => {
        const r = await fetch(`/admin/codes-lookup?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        results.value = r.ok ? (await r.json()).data : [];
    }, 250);
});
const inCooldown = computed(() => d.value.cooldown_until && new Date(d.value.cooldown_until) > new Date());
const assign = () => post('assign', { access_code_id: picked.value.id, force: force.value });
</script>

<template>
    <section class="card p-5">
        <div class="mb-3 flex items-center justify-between">
            <h2 class="font-semibold">Dedicated IP</h2>
            <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', d.enabled ? 'bg-violet-100 text-violet-800' : 'bg-slate-100 text-slate-600']">{{ d.enabled ? 'Dedicated' : 'Shared' }}</span>
        </div>

        <template v-if="!d.enabled">
            <p class="text-sm text-slate-600">A dedicated server serves one access code only; its public IP becomes that customer's dedicated IP.</p>
            <button v-if="server.status !== 'decommissioned'" class="btn-secondary mt-3 w-full" :disabled="busy" @click="confirming = 'mark-on'">Make dedicated</button>
        </template>

        <template v-else>
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-3"><dt class="text-slate-500">IP</dt><dd class="font-mono">{{ server.ipv4 || 'not set' }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-slate-500">Customer</dt>
                    <dd v-if="d.owner"><Link :href="`/admin/codes/${d.owner.id}`" class="text-brand-600 hover:underline">{{ d.owner.label }}</Link> <span class="text-xs text-slate-500">…{{ d.owner.code_hint }}</span></dd>
                    <dd v-else class="text-slate-500">Unassigned</dd></div>
                <div v-if="d.owner" class="flex justify-between gap-3"><dt class="text-slate-500">Since</dt><dd>{{ dateTime(d.assigned_at) }}</dd></div>
                <div v-if="!d.owner && d.released_at" class="flex justify-between gap-3"><dt class="text-slate-500">Released</dt><dd>{{ dateTime(d.released_at) }}</dd></div>
            </dl>

            <div v-if="d.owner" class="mt-4 flex gap-2">
                <button class="btn-secondary flex-1" :disabled="busy" @click="confirming = 'release'">Release</button>
            </div>
            <div v-else class="mt-4 space-y-2">
                <label class="label" for="ded-code">Assign to access code</label>
                <input id="ded-code" v-model="query" class="input" placeholder="Label, last 4 characters or id" autocomplete="off">
                <ul v-if="results.length && !picked" class="max-h-48 overflow-auto rounded-lg border border-slate-200 text-sm">
                    <li v-for="r in results" :key="r.id">
                        <button type="button" class="flex w-full justify-between px-3 py-1.5 text-left hover:bg-slate-50" @click="picked = r">
                            <span>{{ r.label }}</span><span class="font-mono text-xs text-slate-500">…{{ r.code_hint }}</span>
                        </button>
                    </li>
                </ul>
                <p v-if="picked" class="text-sm">Selected: <strong>{{ picked.label }}</strong> <span class="font-mono text-xs text-slate-500">…{{ picked.code_hint }}</span></p>
                <p v-if="inCooldown" class="text-xs text-amber-700">Released recently: reassigning before {{ dateTime(d.cooldown_until) }} means the new customer may inherit reputation (logins, blocks) tied to the previous one.</p>
                <label v-if="inCooldown" class="flex items-center gap-2 text-sm"><input v-model="force" type="checkbox" class="rounded border-slate-300"> Assign anyway</label>
                <button class="btn-primary w-full" :disabled="busy || !picked || (inCooldown && !force)" @click="assign">Assign</button>
                <button class="btn-ghost w-full text-sm" :disabled="busy" @click="confirming = 'mark-off'">Make shared again</button>
            </div>
        </template>

        <ConfirmDialog :open="!!confirming" :processing="busy"
            :title="{ 'mark-on': 'Make this server dedicated?', 'mark-off': 'Make this server shared?', release: 'Release dedicated IP?' }[confirming] || ''"
            :message="{
                'mark-on': 'Everyone currently connected is disconnected, the server disappears from customers\' location lists, and Double VPN routes through it are switched off.',
                'mark-off': 'The server becomes visible to all customers again.',
                release: 'The customer is disconnected from this server immediately and loses the IP.',
            }[confirming] || ''"
            :confirm-label="{ 'mark-on': 'Make dedicated', 'mark-off': 'Make shared', release: 'Release' }[confirming] || ''"
            :danger="confirming === 'release'"
            @close="confirming = null"
            @confirm="confirming === 'release' ? post('release') : post('mark', { dedicated: confirming === 'mark-on' })" />
    </section>
</template>
