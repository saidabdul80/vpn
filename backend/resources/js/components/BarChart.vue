<script setup>
import { computed, ref } from 'vue';

// Stacked bars over time. series: [{ key, label, color }]; rows: [{ label, [key]: number }].
const props = defineProps({
    rows: { type: Array, required: true },
    series: { type: Array, required: true },
    format: { type: Function, default: (v) => String(v) },
    height: { type: Number, default: 200 },
    title: String,
});
const W = 640;
const pad = { l: 56, r: 8, t: 8, b: 24 };
const hover = ref(null);

const totals = computed(() => props.rows.map((r) => props.series.reduce((s, x) => s + Number(r[x.key] || 0), 0)));
const max = computed(() => niceMax(Math.max(1, ...totals.value)));
const plotH = computed(() => props.height - pad.t - pad.b);
const step = computed(() => (W - pad.l - pad.r) / Math.max(1, props.rows.length));
const barW = computed(() => Math.max(4, Math.min(28, step.value * 0.6)));
const y = (v) => pad.t + plotH.value - (v / max.value) * plotH.value;
const ticks = computed(() => [0, 0.5, 1].map((f) => f * max.value));

function niceMax(v) {
    const p = 10 ** Math.floor(Math.log10(v));
    for (const m of [1, 2, 2.5, 5, 10]) if (m * p >= v) return m * p;
    return 10 * p;
}
// Stacked segments with a 2px surface gap between them; only the top segment gets rounded ends.
const bars = computed(() => props.rows.map((r, i) => {
    let acc = 0;
    const x = pad.l + i * step.value + (step.value - barW.value) / 2;
    const segs = [];
    props.series.forEach((s) => {
        const v = Number(r[s.key] || 0);
        if (v <= 0) return;
        const y0 = y(acc), y1 = y(acc + v);
        segs.push({ key: s.key, color: s.color, x, y: y1, h: Math.max(1, y0 - y1 - (acc > 0 ? 2 : 0)) });
        acc += v;
    });
    return { i, x, segs, label: r.label };
}));
const tip = computed(() => {
    if (hover.value === null) return null;
    const r = props.rows[hover.value];
    const b = bars.value[hover.value];
    return { r, left: ((b.x + barW.value / 2) / W) * 100, total: totals.value[hover.value] };
});
</script>

<template>
    <figure class="relative">
        <figcaption v-if="series.length > 1" class="mb-2 flex flex-wrap gap-4 text-xs text-slate-600">
            <span v-for="s in series" :key="s.key" class="inline-flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-sm" :style="{ background: s.color }" aria-hidden="true" />{{ s.label }}
            </span>
        </figcaption>
        <svg :viewBox="`0 0 ${W} ${height}`" class="w-full" role="img" :aria-label="title" @mouseleave="hover = null">
            <g class="text-[11px]" fill="#64748b">
                <template v-for="t in ticks" :key="t">
                    <line :x1="pad.l" :x2="W - pad.r" :y1="y(t)" :y2="y(t)" stroke="#e2e8f0" :stroke-dasharray="t ? '3 3' : ''" />
                    <text :x="pad.l - 8" :y="y(t) + 4" text-anchor="end">{{ format(t) }}</text>
                </template>
                <template v-for="b in bars" :key="b.i">
                    <text v-if="b.i % Math.ceil(rows.length / 7) === 0" :x="b.x + barW / 2" :y="height - 6" text-anchor="middle">{{ b.label }}</text>
                </template>
            </g>
            <g v-for="b in bars" :key="'b' + b.i" :opacity="hover === null || hover === b.i ? 1 : 0.45">
                <rect v-for="(s, j) in b.segs" :key="s.key" :x="s.x" :y="s.y" :width="barW" :height="s.h" :fill="s.color"
                    :rx="j === b.segs.length - 1 ? 4 : 0" />
                <!-- Hit target wider/taller than the mark -->
                <rect :x="pad.l + b.i * step" :y="pad.t" :width="step" :height="plotH" fill="transparent" @mouseenter="hover = b.i" />
            </g>
        </svg>
        <div v-if="tip" class="pointer-events-none absolute top-0 z-10 -translate-x-1/2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg"
            :style="{ left: `${tip.left}%` }">
            <div class="mb-1 font-medium text-slate-900">{{ tip.r.label }}</div>
            <div v-for="s in series" :key="s.key" class="flex items-center gap-2 text-slate-600">
                <span class="h-2 w-2 rounded-sm" :style="{ background: s.color }" />{{ s.label }}
                <span class="ml-auto pl-3 font-medium text-slate-900 tabular-nums">{{ format(tip.r[s.key] || 0) }}</span>
            </div>
            <div v-if="series.length > 1" class="mt-1 border-t border-slate-100 pt-1 text-slate-600">Total <span class="float-right font-medium text-slate-900">{{ format(tip.total) }}</span></div>
        </div>
        <details class="mt-2 text-xs text-slate-500">
            <summary class="cursor-pointer">Show as table</summary>
            <table class="mt-2 w-full">
                <thead><tr><th class="text-left">Date</th><th v-for="s in series" :key="s.key" class="text-right">{{ s.label }}</th></tr></thead>
                <tbody><tr v-for="r in rows" :key="r.label"><td>{{ r.label }}</td><td v-for="s in series" :key="s.key" class="text-right tabular-nums">{{ format(r[s.key] || 0) }}</td></tr></tbody>
            </table>
        </details>
    </figure>
</template>
