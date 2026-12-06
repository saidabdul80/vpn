<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import L from 'leaflet';

// Server locations on OpenStreetMap tiles. Marker colour = state, always paired with the legend label.
const props = defineProps({ servers: { type: Array, required: true }, height: { type: Number, default: 320 } });
const el = ref(null);
let map;
let layer;

const STATE = {
    online: { color: '#16a34a', label: 'Live' },
    attention: { color: '#d97706', label: 'Needs attention' },
    offline: { color: '#dc2626', label: 'Offline' },
    idle: { color: '#64748b', label: 'Not live' },
};
function state(s) {
    if (s.status === 'active') return s.online ? 'online' : 'offline';
    if (['degraded', 'maintenance'].includes(s.status)) return 'attention';
    return 'idle';
}

function draw() {
    layer.clearLayers();
    const pts = [];
    props.servers.filter((s) => s.lat !== null && s.lng !== null).forEach((s) => {
        const st = STATE[state(s)];
        const m = L.circleMarker([s.lat, s.lng], { radius: 8, color: '#fff', weight: 2, fillColor: st.color, fillOpacity: 1 })
            .bindTooltip(`<strong>${s.hostname}</strong><br>${s.city}, ${s.country} · ${st.label}<br>${s.peers_active} / ${s.capacity_peers} peers`)
            .on('click', () => router.visit(`/admin/servers/${s.id}`));
        m.addTo(layer);
        pts.push([s.lat, s.lng]);
    });
    if (pts.length) map.fitBounds(pts, { padding: [40, 40], maxZoom: 5 });
}

onMounted(() => {
    map = L.map(el.value, { worldCopyJump: true, scrollWheelZoom: false, attributionControl: true }).setView([30, 10], 2);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 8, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    }).addTo(map);
    layer = L.layerGroup().addTo(map);
    draw();
});
watch(() => props.servers, () => map && draw(), { deep: true });
onBeforeUnmount(() => map?.remove());
</script>

<template>
    <div>
        <div ref="el" class="z-0 w-full rounded-lg" :style="{ height: height + 'px' }" role="region" aria-label="Server map" />
        <div class="mt-3 flex flex-wrap gap-4 text-xs text-slate-600">
            <span v-for="(s, k) in STATE" :key="k" class="inline-flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-full" :style="{ background: s.color }" aria-hidden="true" />{{ s.label }}
            </span>
        </div>
    </div>
</template>
