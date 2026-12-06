<script setup>
import { computed } from 'vue';

const props = defineProps({ status: String });
const styles = {
    active: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
    succeeded: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
    provisioning: 'bg-sky-50 text-sky-700 ring-sky-600/20',
    queued: 'bg-sky-50 text-sky-700 ring-sky-600/20',
    running: 'bg-sky-50 text-sky-700 ring-sky-600/20',
    verifying: 'bg-indigo-50 text-indigo-700 ring-indigo-600/20',
    degraded: 'bg-amber-50 text-amber-800 ring-amber-600/20',
    maintenance: 'bg-amber-50 text-amber-800 ring-amber-600/20',
    suspended: 'bg-amber-50 text-amber-800 ring-amber-600/20',
    expired: 'bg-slate-100 text-slate-600 ring-slate-500/20',
    disabled: 'bg-slate-100 text-slate-600 ring-slate-500/20',
    decommissioned: 'bg-slate-100 text-slate-500 ring-slate-500/20',
    revoked: 'bg-red-50 text-red-700 ring-red-600/20',
    failed: 'bg-red-50 text-red-700 ring-red-600/20',
    critical: 'bg-red-50 text-red-700 ring-red-600/20',
    high: 'bg-red-50 text-red-700 ring-red-600/20',
    medium: 'bg-amber-50 text-amber-800 ring-amber-600/20',
    low: 'bg-slate-100 text-slate-600 ring-slate-500/20',
};
const cls = computed(() => styles[props.status] || 'bg-slate-100 text-slate-600 ring-slate-500/20');
</script>

<template>
    <span :class="['inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium capitalize ring-1 ring-inset', cls]">{{ status }}</span>
</template>
