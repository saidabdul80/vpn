<script setup>
import { computed, ref } from 'vue';

// Lines over time sharing one y-axis. series: [{ key, label, color }]; rows: [{ t: Date|string, [key]: number }].
const props = defineProps({
    rows: { type: Array, required: true },
    series: { type: Array, required: true },
    format: { type: Function, default: (v) => String(Math.round(v)) },
    max: Number,
    height: { type: Number, default: 160 },
    title: String,
});
const W = 640;
const pad = { l: 40, r: 8, t: 8, b: 22 };
const hover = ref(null);
const plotH = computed(() => props.height - pad.t - pad.b);
const times = computed(() => props.rows.map((r) => new Date(r.t).getTime()));
const t0 = computed(() => Math.min(...times.value));
const t1 = computed(() => Math.max(t0.value + 1, ...times.value));
const yMax = computed(() => props.max ?? Math.max(1, ...props.rows.flatMap((r) => props.series.map((s) => Number(r[s.key] || 0)))) * 1.1);
const x = (t) => pad.l + ((t - t0.value) / (t1.value - t0.value)) * (W - pad.l - pad.r);
const y = (v) => pad.t + plotH.value - (Number(v || 0) / yMax.value) * plotH.value;
const paths = computed(() => props.series.map((s) => ({
    ...s,
    d: props.rows.map((r, i) => `${i ? 'L' : 'M'}${x(times.value[i]).toFixed(1)},${y(r[s.key]).toFixed(1)}`).join(''),
})));
const timeLabel = (t) => new Date(t).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });

function move(e) {
    const rect = e.currentTarget.getBoundingClientRect();
    const px = ((e.clientX - rect.left) / rect.width) * W;
    let best = 0;
    times.value.forEach((t, i) => { if (Math.abs(x(t) - px) < Math.abs(x(times.value[best]) - px)) best = i; });
    hover.value = props.rows.length ? best : null;
}
</script>

<template>
    <figure class="relative">
        <figcaption v-if="series.length > 1" class="mb-2 flex flex-wrap gap-4 text-xs text-slate-600">
            <span v-for="s in series" :key="s.key" class="inline-flex items-center gap-1.5">
                <span class="h-0.5 w-3 rounded" :style="{ background: s.color }" aria-hidden="true" />{{ s.label }}
            </span>
        </figcaption>
        <div v-if="!rows.length" class="flex items-center justify-center rounded-lg border border-dashed border-slate-200 text-sm text-slate-400" :style="{ height: height + 'px' }">No data yet</div>
        <svg v-else :viewBox="`0 0 ${W} ${height}`" class="w-full" role="img" :aria-label="title" @mousemove="move" @mouseleave="hover = null">
            <g class="text-[11px]" fill="#64748b">
                <template v-for="f in [0, 0.5, 1]" :key="f">
                    <line :x1="pad.l" :x2="W - pad.r" :y1="y(f * yMax)" :y2="y(f * yMax)" stroke="#e2e8f0" :stroke-dasharray="f ? '3 3' : ''" />
                    <text :x="pad.l - 6" :y="y(f * yMax) + 4" text-anchor="end">{{ format(f * yMax) }}</text>
                </template>
                <text :x="pad.l" :y="height - 5">{{ timeLabel(t0) }}</text>
                <text :x="W - pad.r" :y="height - 5" text-anchor="end">{{ timeLabel(t1) }}</text>
            </g>
            <path v-for="p in paths" :key="p.key" :d="p.d" fill="none" :stroke="p.color" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
            <g v-if="hover !== null">
                <line :x1="x(times[hover])" :x2="x(times[hover])" :y1="pad.t" :y2="pad.t + plotH" stroke="#94a3b8" />
                <circle v-for="s in series" :key="s.key" :cx="x(times[hover])" :cy="y(rows[hover][s.key])" r="4" :fill="s.color" stroke="#fff" stroke-width="2" />
            </g>
        </svg>
        <div v-if="hover !== null" class="pointer-events-none absolute top-0 z-10 -translate-x-1/2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg"
            :style="{ left: `${(x(times[hover]) / W) * 100}%` }">
            <div class="mb-1 font-medium text-slate-900">{{ timeLabel(times[hover]) }}</div>
            <div v-for="s in series" :key="s.key" class="flex items-center gap-2 text-slate-600">
                <span class="h-2 w-2 rounded-full" :style="{ background: s.color }" />{{ s.label }}
                <span class="ml-auto pl-3 font-medium text-slate-900 tabular-nums">{{ format(rows[hover][s.key]) }}</span>
            </div>
        </div>
    </figure>
</template>
