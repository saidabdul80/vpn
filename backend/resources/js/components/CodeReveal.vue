<script setup>
import CopyButton from './CopyButton.vue';

// Shows a newly issued access code once.
defineProps({ code: String });
</script>

<template>
    <div class="rounded-xl border-2 border-dashed border-brand-200 bg-brand-50 p-5 text-center">
        <p class="text-sm font-medium text-brand-800">Your access code</p>
        <p class="mt-2 font-mono text-2xl tracking-wider break-all text-slate-900 select-all">{{ code }}</p>
        <CopyButton :text="code" label="Copy code" class="btn-secondary mt-3" />
        <p class="mt-3 text-xs text-slate-600">Save it now (a password manager is ideal). This page shows it only once. Anyone with the code can use your plan.</p>
    </div>
</template>
