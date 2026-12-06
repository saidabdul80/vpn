<script setup>
import { ref } from 'vue';

const props = defineProps({ text: { type: String, required: true }, label: { type: String, default: '' } });
const done = ref(false);
async function copy() {
    try {
        await navigator.clipboard.writeText(props.text);
    } catch {
        const t = document.createElement('textarea');
        t.value = props.text; document.body.appendChild(t); t.select(); document.execCommand('copy'); t.remove();
    }
    done.value = true;
    setTimeout(() => (done.value = false), 1500);
}
</script>

<template>
    <button type="button" :class="label ? '' : 'btn-ghost px-2 py-1 text-xs'" :aria-label="label || 'Copy'" @click="copy">
        {{ done ? 'Copied' : label || 'Copy' }}
    </button>
</template>
