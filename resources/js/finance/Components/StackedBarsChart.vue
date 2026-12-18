<script setup>
import { computed, ref } from 'vue';
import { useChartWidth } from '../composables/useChartWidth';
import { moneyShort } from '../lib/format';
import { niceScale } from '../lib/scale';

/**
 * A whole made of parts, one bar per period: the parts stacked up from zero,
 * those that are positive above the axis and those that are negative below
 * it, with a dot for the net of them all. A year whose cash flow was negative
 * still shows how much its equity grew, and the dot says where it came out.
 *
 * Drawn by hand in SVG like the other charts here; everything computed is
 * geometry, never a financial figure.
 *
 * `points` is `[{ x, [part.key]: value }]`; `parts` is `[{ key, label, color }]`,
 * bottom of the stack first; `total` is `{ label, color }` for the dot.
 */
const props = defineProps({
    points: { type: Array, required: true },
    parts: { type: Array, required: true },
    total: { type: Object, required: true },
    height: { type: Number, default: 280 },
    formatY: { type: Function, default: moneyShort },
    formatX: { type: Function, default: (x) => String(x) },
    xTicks: { type: Number, default: 10 },
});

const pad = { top: 12, right: 16, bottom: 28, left: 60 };

const { frame, width } = useChartWidth(280);

const net = (point) => props.parts.reduce((sum, part) => sum + (point[part.key] ?? 0), 0);

// Each point's stack: every part's band, positives up from zero and negatives down.
const stacks = computed(() => props.points.map((point) => {
    let up = 0;
    let down = 0;

    return props.parts.map((part) => {
        const value = point[part.key] ?? 0;

        if (value >= 0) {
            const band = { low: up, high: up + value };
            up = band.high;

            return band;
        }

        const band = { low: down + value, high: down };
        down = band.low;

        return band;
    });
}));

const yScale = computed(() => {
    const lows = stacks.value.flatMap((stack) => stack.map((band) => band.low));
    const highs = stacks.value.flatMap((stack) => stack.map((band) => band.high));

    return niceScale(Math.min(0, ...lows), Math.max(0, ...highs));
});

const plotWidth = computed(() => width.value - pad.left - pad.right);
const plotHeight = computed(() => props.height - pad.top - pad.bottom);
const band = computed(() => plotWidth.value / Math.max(1, props.points.length));
const barWidth = computed(() => Math.max(1, band.value - 2));

const center = (index) => pad.left + (index + 0.5) * band.value;
const py = (y) => pad.top + (1 - (y - yScale.value.low) / (yScale.value.high - yScale.value.low)) * plotHeight.value;

const xLabels = computed(() => {
    const every = Math.max(1, Math.ceil(props.points.length / props.xTicks));

    return props.points.map((point, index) => ({ x: point.x, index })).filter(({ index }) => index % every === 0);
});

const hoverIndex = ref(null);

const onMove = (event) => {
    const at = event.clientX - frame.value.getBoundingClientRect().left - pad.left;

    hoverIndex.value = Math.min(props.points.length - 1, Math.max(0, Math.floor(at / band.value)));
};

const hovered = computed(() => {
    if (hoverIndex.value === null) return null;

    const point = props.points[hoverIndex.value];
    const left = center(hoverIndex.value);

    return {
        x: point.x,
        rows: [...props.parts].reverse().map((part) => ({ part, y: point[part.key] ?? 0 })),
        net: net(point),
        left,
        flip: left > width.value * 0.6,
    };
});
</script>

<template>
    <div>
        <ul class="mb-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-fin-grey-600">
            <li v-for="part in parts" :key="part.key" class="flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-sm" :style="{ backgroundColor: part.color }" aria-hidden="true" />
                {{ part.label }}
            </li>
            <li class="flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-full border-2 border-fin-white" :style="{ backgroundColor: total.color }" aria-hidden="true" />
                {{ total.label }}
            </li>
        </ul>

        <div ref="frame" class="relative" @mousemove="onMove" @mouseleave="hoverIndex = null">
            <svg v-if="points.length" :width="width" :height="height" role="img" :aria-label="parts.map((part) => part.label).join(', ')">
                <g v-for="tick in yScale.ticks" :key="tick">
                    <line :x1="pad.left" :x2="width - pad.right" :y1="py(tick)" :y2="py(tick)" :stroke="tick === 0 ? 'var(--color-fin-grey-400)' : 'var(--color-fin-grey-200)'" stroke-width="1" />
                    <text :x="pad.left - 8" :y="py(tick) + 4" text-anchor="end" class="fill-fin-grey-500 text-[11px] tabular-nums">{{ formatY(tick) }}</text>
                </g>

                <text v-for="label in xLabels" :key="label.x" :x="center(label.index)" :y="height - 8" text-anchor="middle" class="fill-fin-grey-500 text-[11px] tabular-nums">
                    {{ formatX(label.x) }}
                </text>

                <g v-for="(stack, index) in stacks" :key="points[index].x" :opacity="hoverIndex === null || hoverIndex === index ? 0.9 : 0.45">
                    <rect
                        v-for="(segment, partIndex) in stack" :key="parts[partIndex].key"
                        :x="center(index) - barWidth / 2" :width="barWidth"
                        :y="py(segment.high)" :height="Math.max(0, py(segment.low) - py(segment.high))"
                        :fill="parts[partIndex].color"
                    />
                </g>

                <circle
                    v-for="(point, index) in points" :key="`net-${point.x}`"
                    :cx="center(index)" :cy="py(net(point))" :r="Math.min(4, Math.max(2, barWidth / 3))"
                    :fill="total.color" stroke="var(--color-fin-white)" stroke-width="1.5"
                />
            </svg>

            <div
                v-if="hovered"
                class="pointer-events-none absolute top-2 z-10 min-w-48 rounded-lg border border-fin-grey-200 bg-fin-white px-3 py-2 text-xs shadow-lg"
                :style="hovered.flip ? { right: `${width - hovered.left + 12}px` } : { left: `${hovered.left + 12}px` }"
            >
                <p class="mb-1 font-medium text-fin-black">{{ formatX(hovered.x) }}</p>
                <p v-for="row in hovered.rows" :key="row.part.key" class="flex items-center justify-between gap-4 text-fin-grey-600">
                    <span class="flex items-center gap-1.5">
                        <span class="h-2 w-2 rounded-sm" :style="{ backgroundColor: row.part.color }" />
                        {{ row.part.label }}
                    </span>
                    <span class="tabular-nums" :class="row.y < 0 ? 'text-fin-red-600' : 'text-fin-black'">{{ formatY(row.y) }}</span>
                </p>
                <p class="mt-1 flex items-center justify-between gap-4 border-t border-fin-grey-100 pt-1 font-medium text-fin-black">
                    <span>{{ total.label }}</span>
                    <span class="tabular-nums">{{ formatY(hovered.net) }}</span>
                </p>
            </div>
        </div>
    </div>
</template>
