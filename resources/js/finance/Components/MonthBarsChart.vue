<script setup>
import { computed, ref } from 'vue';
import { useChartWidth } from '../composables/useChartWidth';
import { moneyShort } from '../lib/format';
import { niceScale } from '../lib/scale';

/**
 * Bars side by side for each month — income beside expenses — with what
 * actually happened marked across each bar and an outlook's figures as a
 * dashed line over them.
 *
 * Drawn by hand in SVG like the other charts here; everything computed is
 * geometry, never a financial figure.
 *
 * Each of `series` is `{ label, color, values, actual?, compare? }`, every
 * array one entry per label. An `actual` or `compare` entry may be null: a
 * month with nothing recorded, or no outlook chosen.
 */
const props = defineProps({
    labels: { type: Array, required: true },
    series: { type: Array, required: true },
    height: { type: Number, default: 280 },
    formatY: { type: Function, default: moneyShort },
});

const pad = { top: 12, right: 16, bottom: 28, left: 60 };

const { frame, width } = useChartWidth(280);

const hasActual = computed(() => props.series.some((line) => line.actual?.some((value) => value !== null)));
const hasCompare = computed(() => props.series.some((line) => line.compare?.some((value) => value !== null)));

const yScale = computed(() => {
    const ys = props.series.flatMap((line) => [...line.values, ...(line.actual ?? []), ...(line.compare ?? [])]).filter((value) => value !== null);

    return niceScale(0, Math.max(0, ...ys));
});

const plotWidth = computed(() => width.value - pad.left - pad.right);
const plotHeight = computed(() => props.height - pad.top - pad.bottom);

// One band per month, split between the series with a gap either side.
const band = computed(() => plotWidth.value / Math.max(1, props.labels.length));
const barWidth = computed(() => Math.max(2, (band.value * 0.72) / props.series.length));

const barLeft = (monthIndex, seriesIndex) => pad.left + monthIndex * band.value + band.value * 0.14 + seriesIndex * barWidth.value;
const barCenter = (monthIndex, seriesIndex) => barLeft(monthIndex, seriesIndex) + barWidth.value / 2;
const py = (y) => pad.top + (1 - (y - yScale.value.low) / (yScale.value.high - yScale.value.low)) * plotHeight.value;

// A bar from zero up, its top corners rounded.
const barPath = (value, monthIndex, seriesIndex) => {
    if (!value) return '';

    const left = barLeft(monthIndex, seriesIndex) + 1;
    const right = left + barWidth.value - 2;
    const base = py(0);
    const top = py(value);
    const r = Math.min(3, (right - left) / 2, base - top);

    return `M${left},${base} L${left},${top + r} Q${left},${top} ${left + r},${top} L${right - r},${top} Q${right},${top} ${right},${top + r} L${right},${base} Z`;
};

// The outlook's figures, joined month to month through the middle of each bar.
const comparePath = (line, seriesIndex) => (line.compare ?? [])
    .map((value, index) => (value === null ? null : `${barCenter(index, seriesIndex).toFixed(1)},${py(value).toFixed(1)}`))
    .filter(Boolean)
    .map((point, index) => `${index ? 'L' : 'M'}${point}`)
    .join(' ');

const hoverIndex = ref(null);

const onMove = (event) => {
    const at = event.clientX - frame.value.getBoundingClientRect().left - pad.left;

    hoverIndex.value = Math.min(props.labels.length - 1, Math.max(0, Math.floor(at / band.value)));
};

const hovered = computed(() => {
    if (hoverIndex.value === null) return null;

    const left = pad.left + (hoverIndex.value + 0.5) * band.value;

    return {
        label: props.labels[hoverIndex.value],
        rows: props.series.map((line) => ({
            line,
            value: line.values[hoverIndex.value],
            actual: line.actual?.[hoverIndex.value] ?? null,
            compare: line.compare?.[hoverIndex.value] ?? null,
        })),
        left,
        flip: left > width.value * 0.6,
    };
});
</script>

<template>
    <div>
        <ul class="mb-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-fin-grey-600">
            <li v-for="line in series" :key="line.label" class="flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-sm" :style="{ backgroundColor: line.color }" aria-hidden="true" />
                {{ line.label }}
            </li>
            <li v-if="hasActual" class="flex items-center gap-1.5">
                <span class="h-0.5 w-4 rounded bg-fin-black" aria-hidden="true" />
                Actual
            </li>
            <li v-if="hasCompare" class="flex items-center gap-1.5">
                <svg width="18" height="6" aria-hidden="true"><line x1="0" y1="3" x2="18" y2="3" stroke="var(--color-fin-grey-600)" stroke-width="2" stroke-dasharray="4 3" /></svg>
                Outlook
            </li>
        </ul>

        <div ref="frame" class="relative" @mousemove="onMove" @mouseleave="hoverIndex = null">
            <svg v-if="labels.length" :width="width" :height="height" role="img" :aria-label="series.map((line) => line.label).join(', ')">
                <g v-for="tick in yScale.ticks" :key="tick">
                    <line :x1="pad.left" :x2="width - pad.right" :y1="py(tick)" :y2="py(tick)" stroke="var(--color-fin-grey-200)" stroke-width="1" />
                    <text :x="pad.left - 8" :y="py(tick) + 4" text-anchor="end" class="fill-fin-grey-500 text-[11px] tabular-nums">{{ formatY(tick) }}</text>
                </g>

                <text v-for="(label, index) in labels" :key="label" :x="pad.left + (index + 0.5) * band" :y="height - 8" text-anchor="middle" class="fill-fin-grey-500 text-[11px]">
                    {{ label }}
                </text>

                <template v-for="(line, seriesIndex) in series" :key="line.label">
                    <path
                        v-for="(value, index) in line.values" :key="index"
                        :d="barPath(value, index, seriesIndex)" :fill="line.color"
                        :fill-opacity="hoverIndex === null || hoverIndex === index ? 0.85 : 0.4"
                    />
                    <!-- What was recorded, as a bar across the planned one. -->
                    <template v-for="(value, index) in line.actual ?? []" :key="`actual-${index}`">
                        <line
                            v-if="value !== null"
                            :x1="barLeft(index, seriesIndex)" :x2="barLeft(index, seriesIndex) + barWidth"
                            :y1="py(value)" :y2="py(value)"
                            stroke="var(--color-fin-black)" stroke-width="2.5" stroke-linecap="round"
                        />
                    </template>
                    <path :d="comparePath(line, seriesIndex)" fill="none" :stroke="line.color" stroke-width="2" stroke-dasharray="4 3" stroke-linejoin="round" />
                </template>
            </svg>

            <div
                v-if="hovered"
                class="pointer-events-none absolute top-2 z-10 min-w-48 rounded-lg border border-fin-grey-200 bg-fin-white px-3 py-2 text-xs shadow-lg"
                :style="hovered.flip ? { right: `${width - hovered.left + 12}px` } : { left: `${hovered.left + 12}px` }"
            >
                <p class="mb-1 font-medium text-fin-black">{{ hovered.label }}</p>
                <div v-for="row in hovered.rows" :key="row.line.label" class="mb-1 last:mb-0">
                    <p class="flex items-center justify-between gap-4 text-fin-grey-600">
                        <span class="flex items-center gap-1.5"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: row.line.color }" />{{ row.line.label }}</span>
                        <span class="font-medium tabular-nums text-fin-black">{{ formatY(row.value) }}</span>
                    </p>
                    <p v-if="row.actual !== null" class="flex justify-between gap-4 pl-3.5 text-fin-grey-500"><span>Actual</span><span class="tabular-nums">{{ formatY(row.actual) }}</span></p>
                    <p v-if="row.compare !== null" class="flex justify-between gap-4 pl-3.5 text-fin-grey-500"><span>Outlook</span><span class="tabular-nums">{{ formatY(row.compare) }}</span></p>
                </div>
            </div>
        </div>
    </div>
</template>
