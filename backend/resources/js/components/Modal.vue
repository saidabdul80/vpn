<script setup>
import { onBeforeUnmount, watch } from 'vue';

const props = defineProps({ open: Boolean, title: String, wide: Boolean, dismissable: { type: Boolean, default: true } });
const emit = defineEmits(['close']);
const onKey = (e) => { if (e.key === 'Escape' && props.dismissable) emit('close'); };
watch(() => props.open, (o) => (o ? window.addEventListener('keydown', onKey) : window.removeEventListener('keydown', onKey)), { immediate: true });
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" role="dialog" aria-modal="true" :aria-label="title">
            <div class="absolute inset-0 bg-slate-900/50" @click="dismissable && emit('close')" />
            <div :class="['relative max-h-[90vh] w-full overflow-y-auto rounded-xl bg-white shadow-xl', wide ? 'max-w-2xl' : 'max-w-md']">
                <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                    <h2 class="text-base font-semibold">{{ title }}</h2>
                    <button v-if="dismissable" class="text-slate-400 hover:text-slate-600" aria-label="Close" @click="emit('close')">✕</button>
                </div>
                <div class="px-5 py-4"><slot /></div>
                <div v-if="$slots.footer" class="flex justify-end gap-2 border-t border-slate-100 bg-slate-50 px-5 py-3"><slot name="footer" /></div>
            </div>
        </div>
    </Teleport>
</template>
