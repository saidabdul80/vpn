<script setup>
import { ref, watch } from 'vue';
import Modal from './Modal.vue';

// Generic confirmation; when `typeToConfirm` is set the user must type that value.
const props = defineProps({
    open: Boolean, title: String, message: String, confirmLabel: { type: String, default: 'Confirm' },
    danger: Boolean, typeToConfirm: String, processing: Boolean, error: String,
});
const emit = defineEmits(['confirm', 'close']);
const typed = ref('');
watch(() => props.open, () => (typed.value = ''));
</script>

<template>
    <Modal :open="open" :title="title" @close="emit('close')">
        <p class="text-sm text-slate-600">{{ message }}</p>
        <slot />
        <div v-if="typeToConfirm" class="mt-4">
            <label class="label" for="confirm-input">Type <code class="font-mono">{{ typeToConfirm }}</code> to confirm</label>
            <input id="confirm-input" v-model="typed" class="input font-mono" autocomplete="off">
        </div>
        <p v-if="error" class="field-error">{{ error }}</p>
        <template #footer>
            <button class="btn-secondary" @click="emit('close')">Cancel</button>
            <button :class="danger ? 'btn-danger' : 'btn-primary'" :disabled="processing || (typeToConfirm && typed !== typeToConfirm)"
                @click="emit('confirm', typed)">{{ confirmLabel }}</button>
        </template>
    </Modal>
</template>
