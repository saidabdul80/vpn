<script setup>
defineProps({ label: String, value: [String, Number], hint: String, tone: { type: String, default: 'default' } });
</script>

<template>
    <div class="card p-5">
        <div class="text-sm font-medium text-slate-500">{{ label }}</div>
        <div :class="['mt-2 text-3xl font-semibold tabular-nums', tone === 'warn' ? 'text-amber-600' : tone === 'bad' ? 'text-red-600' : 'text-slate-900']">{{ value }}</div>
        <div v-if="hint" class="mt-1 text-xs text-slate-500">{{ hint }}</div>
    </div>
</template>
