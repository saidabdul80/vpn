<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({ paginator: { type: Object, required: true } });
</script>

<template>
    <div v-if="paginator.last_page > 1" class="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm">
        <span class="text-slate-500">{{ paginator.from }}–{{ paginator.to }} of {{ paginator.total }}</span>
        <div class="flex gap-2">
            <Link v-if="paginator.prev_page_url" :href="paginator.prev_page_url" class="btn-secondary py-1" preserve-scroll>Previous</Link>
            <Link v-if="paginator.next_page_url" :href="paginator.next_page_url" class="btn-secondary py-1" preserve-scroll>Next</Link>
        </div>
    </div>
</template>
