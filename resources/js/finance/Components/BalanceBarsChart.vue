<script setup>
import { computed, ref } from 'vue';
import { useChartWidth } from '../composables/useChartWidth';
import { moneyShort } from '../lib/format';
import { niceScale } from '../lib/scale';

/**
 * A balance year by year as bars, with lines drawn over them on the same
 * dollar axis — what was put in, what was earned — so the bars read as how
 * much of each balance is money contributed and how much is growth.
 *
 * Drawn by hand in SVG like the other charts here; everything computed is
 * geometry, never a financial figure.
 *
 * `bars` is `{ label, color, points: [{ x, y }] }`; each of `lines` is the
 * same, every series on the same x values.
 */
const props = defineProps({
    bars: { type: Object, required: true },
    lines: { type: Array, default: () => [] },
    height: { type: Number, default: 300 },
    formatY: { type: Function, default: moneyShort },
    formatX: { type: Function, default: (x) => String(x) },
    xTicks: { type: Number, default: 8 },
});

const pad = { top: 12, right: 16, bottom: 28, left: 60 };

const { frame, width } = useChartWidth(280);

const xs = computed(() => props.bars.points.map((point) => point.x));
const series = computed(() => [props.bars, ...props.lines]);

const yScale = computed(() => {
    const ys = series.value.flatMap((line) => line.points.map((point) => point.y));

    return niceScale(Math.min(0, ...ys), Math.max(0, ...ys));
});

const plotWidth = computed(() => width.value - pad.left - pad.right);
const plotHeight = computed(() => props.height - pad.top - pad.bottom);

// One band per year; a bar fills its band less a 2px gap to the next.
const band = computed(() => plotWidth.value / Math.max(1, xs.value.length));
const barWidth = computed(() => Math.max(1, band.value - 2));

const center = (index) => pad.left + (index + 0.5) * band.value;
const py = (y) => pad.top + (1 - (y - yScale.value.low) / (yScale.value.high - yScale.value.low)) * plotHeight.value;

/*
 * A bar from zero to its value, the end away from zero rounded (4px, or
 * less on a bar too thin or short for it) and the end on the axis square.
 */
const barPath = (point, index) => {
    const left = center(index) - barWidth.value / 2;
    const right = left + barWidth.value;
    const base = py(0);
    const end = py(point.y);
    const length = Math.abs(base - end);
    const r = Math.min(4, barWidth.value / 2, length);
    const dir = end < base ? 1 : -1;

    if (length === 0) return '';

    return [
        `M${left},${base}`,
        `L${left},${end + dir * r}`,
        `Q${left},${end} ${left + r},${end}`,
        `L${right - r},${end}`,
        `Q${right},${end} ${right},${end + dir * r}`,
        `L${right},${base}`,
        'Z',
    ].join(' ');
};

const linePath = (line) => line.points.map((point, index) => `${index ? 'L' : 'M'}${center(index).toFixed(1)},${py(point.y).toFixed(1)}`).join(' ');

const xLabels = computed(() => {
    const every = Math.max(1, Math.ceil(xs.value.length / props.xTicks));

    return xs.value.map((x, index) => ({ x, index })).filter(({ index }) => index % every === 0);
});

const hoverIndex = ref(null);

const onMove = (event) => {
    const at = event.clientX - frame.value.getBoundingClientRect().left - pad.left;

    hoverIndex.value = Math.min(xs.value.length - 1, Math.max(0, Math.floor(at / band.value)));
};

const hovered = computed(() => {
    if (hoverIndex.value === null) return null;

    const left = center(hoverIndex.value);

    return {
        x: xs.value[hoverIndex.value],
        rows: series.value.map((line) => ({ line, y: line.points[hoverIndex.value].y })),
        left,
        flip: left > width.value * 0.6,
    };
});
</script>

<template>
    <div>
        <ul class="mb-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-fin-grey-600">
            <li class="flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-sm" :style="{ backgroundColor: bars.color }" aria-hidden="true" />
                {{ bars.label }}
            </li>
            <li v-for="line in lines" :key="line.label" class="flex items-center gap-1.5">
                <svg width="18" height="6" aria-hidden="true">
                    <line x1="0" y1="3" x2="18" y2="3" :stroke="line.color" stroke-width="2" stroke-linecap="round" />
                </svg>
                {{ line.label }}
            </li>
        </ul>

        <div ref="frame" class="relative" @mousemove="onMove" @mouseleave="hoverIndex = null">
            <svg v-if="xs.length" :width="width" :height="height" role="img" :aria-label="series.map((line) => line.label).join(', ')">
                <g v-for="tick in yScale.ticks" :key="tick">
                    <line :x1="pad.left" :x2="width - pad.right" :y1="py(tick)" :y2="py(tick)" stroke="var(--color-fin-grey-200)" stroke-width="1" />
                    <text :x="pad.left - 8" :y="py(tick) + 4" text-anchor="end" class="fill-fin-grey-500 text-[11px] tabular-nums">{{ formatY(tick) }}</text>
                </g>

                <text v-for="label in xLabels" :key="label.x" :x="center(label.index)" :y="height - 8" text-anchor="middle" class="fill-fin-grey-500 text-[11px] tabular-nums">
                    {{ formatX(label.x) }}
                </text>

                <path
                    v-for="(point, index) in bars.points" :key="point.x"
                    :d="barPath(point, index)" :fill="bars.color"
                    :fill-opacity="hoverIndex === null || hoverIndex === index ? 0.85 : 0.45"
                />

                <template v-for="line in lines" :key="line.label">
                    <path :d="linePath(line)" fill="none" :stroke="line.color" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
                </template>

                <template v-if="hovered">
                    <circle
                        v-for="row in hovered.rows.slice(1)" :key="`hover-${row.line.label}`"
                        :cx="hovered.left" :cy="py(row.y)"
                        r="4.5" :fill="row.line.color" stroke="var(--color-fin-white)" stroke-width="2"
                    />
                </template>
            </svg>

            <div
                v-if="hovered"
                class="pointer-events-none absolute top-2 z-10 min-w-40 rounded-lg border border-fin-grey-200 bg-fin-white px-3 py-2 text-xs shadow-lg"
                :style="hovered.flip ? { right: `${width - hovered.left + 12}px` } : { left: `${hovered.left + 12}px` }"
            >
                <p class="mb-1 font-medium text-fin-black">{{ formatX(hovered.x) }}</p>
                <p v-for="row in hovered.rows" :key="row.line.label" class="flex items-center justify-between gap-4 text-fin-grey-600">
                    <span class="flex items-center gap-1.5">
                        <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: row.line.color }" />
                        {{ row.line.label }}
                    </span>
                    <span class="font-medium tabular-nums text-fin-black">{{ formatY(row.y) }}</span>
                </p>
            </div>
        </div>
    </div>
</template>
