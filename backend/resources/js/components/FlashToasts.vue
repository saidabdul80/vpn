<script setup>
import { ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

const page = usePage();
const toasts = ref([]);
let id = 0;

function push(kind, text) {
    if (!text) return;
    const t = { id: ++id, kind, text };
    toasts.value.push(t);
    setTimeout(() => (toasts.value = toasts.value.filter((x) => x.id !== t.id)), kind === 'error' ? 8000 : 4000);
}
watch(() => page.props.flash, (f) => { push('success', f?.success); push('error', f?.error); }, { immediate: true });
</script>

<template>
    <div class="pointer-events-none fixed right-4 bottom-4 z-50 flex w-full max-w-sm flex-col gap-2" aria-live="polite">
        <div v-for="t in toasts" :key="t.id" role="status"
            :class="['pointer-events-auto flex items-start gap-3 rounded-lg border px-4 py-3 text-sm shadow-lg', t.kind === 'error' ? 'border-red-200 bg-red-50 text-red-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800']">
            <span class="flex-1">{{ t.text }}</span>
            <button class="opacity-60 hover:opacity-100" aria-label="Dismiss" @click="toasts = toasts.filter((x) => x.id !== t.id)">✕</button>
        </div>
    </div>
</template>
