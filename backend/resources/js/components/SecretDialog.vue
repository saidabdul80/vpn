<script setup>
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import Modal from './Modal.vue';
import CopyButton from './CopyButton.vue';

// Shows one-time secrets (new access codes, enrollment tokens, recovery codes) flashed by the server.
const page = usePage();
const secret = ref(null);
const acknowledged = ref(false);
watch(() => page.props.flash?.secret, (s) => { if (s) { secret.value = s; acknowledged.value = false; } }, { immediate: true });

const title = computed(() => ({
    access_codes: secret.value?.items?.length > 1 ? `${secret.value.items.length} new access codes` : 'New access code',
    enrollment_token: 'Node enrollment token',
    recovery_codes: 'Recovery codes',
}[secret.value?.type] || 'Secret'));
const lines = computed(() => (secret.value?.items || []).map((i) => (typeof i === 'string' ? i : i.code)));
const allText = computed(() => {
    if (secret.value?.type === 'access_codes') return secret.value.items.map((i) => `${i.label}\t${i.code}`).join('\n');
    return lines.value.join('\n');
});

function download() {
    const rows = secret.value.type === 'access_codes'
        ? [['label', 'code', 'device_limit', 'expires_at'], ...secret.value.items.map((i) => [i.label, i.code, i.device_limit ?? '', i.expires_at ?? ''])]
        : [['value'], ...lines.value.map((l) => [l])];
    const csv = rows.map((r) => r.map((c) => `"${String(c).replaceAll('"', '""')}"`).join(',')).join('\n');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
    a.download = `ashlab-${secret.value.type.replace('_', '-')}-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
}
</script>

<template>
    <Modal :open="!!secret" :title="title" wide :dismissable="false">
        <p class="mb-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
            <strong>Shown only once.</strong>
            <template v-if="secret?.type === 'access_codes'"> Only a hash is stored. Copy or download the codes now and send them to their holders securely.</template>
            <template v-else-if="secret?.type === 'enrollment_token'"> Single use, valid for 60 minutes. Pass it to the provisioning command as <code>ASHLAB_ENROLL_TOKEN</code>.</template>
            <template v-else> Keep these somewhere safe. Each one signs you in once if you lose your authenticator.</template>
        </p>
        <ul class="max-h-80 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
            <li v-for="(item, i) in secret?.items" :key="i" class="flex items-center gap-3 px-3 py-2">
                <span v-if="item.label" class="min-w-0 flex-1 truncate text-sm text-slate-600">{{ item.label }}</span>
                <code class="font-mono text-sm break-all select-all" :class="item.label ? '' : 'flex-1'">{{ typeof item === 'string' ? item : item.code }}</code>
                <CopyButton :text="typeof item === 'string' ? item : item.code" />
            </li>
        </ul>
        <label class="mt-4 flex items-center gap-2 text-sm text-slate-700">
            <input v-model="acknowledged" type="checkbox" class="rounded border-slate-300"> I have saved {{ lines.length > 1 ? 'these' : 'this' }}
        </label>
        <template #footer>
            <CopyButton :text="allText" label="Copy all" class="btn-secondary" />
            <button class="btn-secondary" @click="download">Download CSV</button>
            <button class="btn-primary" :disabled="!acknowledged" @click="secret = null">Done</button>
        </template>
    </Modal>
</template>
