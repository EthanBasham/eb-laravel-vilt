<script setup>
import { computed, ref } from 'vue';
import { useChartWidth } from '../composables/useChartWidth';
import { asDate, money, moneyShort } from '../lib/format';
import { niceScale } from '../lib/scale';

/**
 * A whole and the parts it is made of, over a few months either side of
 * today: the parts as coloured areas stacked from the bottom, the whole as a
 * dark line over them. Past points are recorded figures; those after today are
 * a projection, drawn paler with the line dashed, and a rule marks today.
 *
 * Drawn by hand in SVG, as LineChart is. The figures arrive finished from the
 * server; everything here is geometry.
 *
 * Each point is `{ offset, month: 'Y-m', kind, taken_on, [part.key]: value,
 * [total.key]: value }`, `offset` being months from today. A part at or below
 * zero adds no height to the stack, as the breakdown ring draws no arc for
 * one; the total line is the true figure, so it sits under the stack's top
 * by whatever the parts leave out (unsecured debt).
 */
const props = defineProps({
    points: { type: Array, required: true },
    // [{ key, label, color }], bottom of the stack first.
    parts: { type: Array, required: true },
    // { key, label, color }
    total: { type: Object, required: true },
    // { key, label }: what comes off the parts to make the total, if any,
    // listed in the tooltip so its figures add up.
    less: { type: Object, default: null },
    height: { type: Number, default: 220 },
});

const pad = { top: 12, right: 16, bottom: 28, left: 52 };

const { frame, width } = useChartWidth(260);

const plotWidth = computed(() => width.value - pad.left - pad.right);
const plotHeight = computed(() => props.height - pad.top - pad.bottom);

// Each point's stack: where every part starts and stops.
const stacks = computed(() => props.points.map((point) => {
    let floor = 0;

    return props.parts.map((part) => {
        const band = { low: floor, high: floor + Math.max(0, point[part.key]) };

        floor = band.high;

        return band;
    });
}));

const yScale = computed(() => {
    const tops = stacks.value.map((stack) => stack[stack.length - 1]?.high ?? 0);
    const totals = props.points.map((point) => point[props.total.key]);

    return niceScale(Math.min(0, ...totals), Math.max(0, ...tops, ...totals));
});

const xRange = computed(() => {
    const offsets = props.points.map((point) => point.offset);

    return { min: Math.min(...offsets), max: Math.max(...offsets) };
});

const px = (offset) => {
    const span = xRange.value.max - xRange.value.min;

    return pad.left + (span === 0 ? plotWidth.value / 2 : ((offset - xRange.value.min) / span) * plotWidth.value);
};

const py = (y) => pad.top + (1 - (y - yScale.value.low) / (yScale.value.high - yScale.value.low)) * plotHeight.value;

const at = (offset, y) => `${px(offset).toFixed(1)},${py(y).toFixed(1)}`;

/*
 * The indices of the points on either side of today, today in both: the
 * recorded stretch and the projected one are drawn apart so the projection
 * can be paler and its line dashed.
 */
const stretches = computed(() => {
    const today = props.points.findIndex((point) => point.offset === 0);
    const indices = props.points.map((point, index) => index);

    return [
        { key: 'recorded', indices: indices.filter((index) => index <= today), projected: false },
        { key: 'projected', indices: indices.filter((index) => index >= today), projected: true },
    ].filter((stretch) => stretch.indices.length > 1);
});

// One part's band over a stretch: along its top, then back along its bottom.
const bandPath = (partIndex, indices) => {
    const top = indices.map((index) => at(props.points[index].offset, stacks.value[index][partIndex].high));
    const bottom = [...indices].reverse().map((index) => at(props.points[index].offset, stacks.value[index][partIndex].low));

    return `M${top.join(' L')} L${bottom.join(' L')} Z`;
};

const totalPath = (indices) => `M${indices.map((index) => at(props.points[index].offset, props.points[index][props.total.key])).join(' L')}`;

/*
 * The points whose months are named: every one where there is room, else
 * every second or third, and so on, counted from today so it always is.
 */
const labelled = computed(() => {
    const spacing = plotWidth.value / Math.max(1, xRange.value.max - xRange.value.min);
    const step = Math.max(1, Math.ceil(36 / spacing));

    return props.points.filter((point) => point.offset % step === 0);
});

const monthLabel = (point) => (point.offset === 0 ? 'Today' : asDate(`${point.month}-15`, { month: 'short' }));

const hovered = ref(null);

const onMove = (event) => {
    const left = event.clientX - frame.value.getBoundingClientRect().left;

    hovered.value = props.points.reduce((nearest, point, index) => (
        Math.abs(px(point.offset) - left) < Math.abs(px(props.points[nearest].offset) - left) ? index : nearest
    ), 0);
};

const tip = computed(() => {
    if (hovered.value === null) return null;

    const point = props.points[hovered.value];
    const left = px(point.offset);
    const note = {
        recorded: `Balance update, ${asDate(point.taken_on, { month: 'short', day: 'numeric' })}`,
        current: 'Balances today',
        projected: 'Projected',
    }[point.kind];

    return { point, left, note, flip: left > width.value * 0.55 };
});
</script>

<template>
    <div>
        <ul class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-fin-grey-600">
            <li class="flex items-center gap-1.5">
                <svg width="16" height="6" aria-hidden="true"><line x1="0" y1="3" x2="16" y2="3" :stroke="total.color" stroke-width="2" stroke-linecap="round" /></svg>
                {{ total.label }}
            </li>
            <li v-for="part in parts" :key="part.key" class="flex items-center gap-1.5">
                <span class="h-2.5 w-2.5 rounded-sm" :style="{ backgroundColor: part.color }" />
                {{ part.label }}
            </li>
        </ul>

        <div ref="frame" class="relative" @mousemove="onMove" @mouseleave="hovered = null">
            <svg :width="width" :height="height" role="img" :aria-label="`${total.label} by month, from ${-xRange.min} months back to ${xRange.max} ahead`">
                <g v-for="tick in yScale.ticks" :key="tick">
                    <line :x1="pad.left" :x2="width - pad.right" :y1="py(tick)" :y2="py(tick)" stroke="var(--color-fin-grey-200)" stroke-width="1" />
                    <text :x="pad.left - 8" :y="py(tick) + 4" text-anchor="end" class="fill-fin-grey-500 text-[11px] tabular-nums">{{ moneyShort(tick) }}</text>
                </g>

                <text
                    v-for="point in labelled" :key="point.month"
                    :x="px(point.offset)" :y="height - 8" text-anchor="middle"
                    class="text-[11px]" :class="point.offset === 0 ? 'fill-fin-black font-medium' : 'fill-fin-grey-500'"
                >{{ monthLabel(point) }}</text>

                <template v-for="stretch in stretches" :key="stretch.key">
                    <path
                        v-for="(part, partIndex) in parts" :key="part.key"
                        :d="bandPath(partIndex, stretch.indices)" :fill="part.color"
                        :fill-opacity="stretch.projected ? 0.28 : 0.7"
                    />
                </template>

                <line
                    :x1="px(0)" :x2="px(0)" :y1="pad.top" :y2="height - pad.bottom"
                    stroke="var(--color-fin-grey-400)" stroke-width="1" stroke-dasharray="3 3"
                />

                <line
                    v-if="tip"
                    :x1="tip.left" :x2="tip.left" :y1="pad.top" :y2="height - pad.bottom"
                    stroke="var(--color-fin-grey-500)" stroke-width="1"
                />

                <path
                    v-for="stretch in stretches" :key="`total-${stretch.key}`"
                    :d="totalPath(stretch.indices)" fill="none" :stroke="total.color" stroke-width="2"
                    stroke-linejoin="round" stroke-linecap="round" :stroke-dasharray="stretch.projected ? '5 4' : null"
                />

                <circle
                    v-for="(point, index) in points" :key="`dot-${point.month}`"
                    :cx="px(point.offset)" :cy="py(point[total.key])" :r="hovered === index ? 4.5 : 3"
                    :fill="point.kind === 'projected' ? 'var(--color-fin-white)' : total.color"
                    :stroke="total.color" stroke-width="2"
                />
            </svg>

            <div
                v-if="tip"
                class="pointer-events-none absolute top-2 z-10 min-w-44 rounded-lg border border-fin-grey-200 bg-fin-white px-3 py-2 text-xs shadow-lg"
                :style="tip.flip ? { right: `${width - tip.left + 12}px` } : { left: `${tip.left + 12}px` }"
            >
                <p class="font-medium text-fin-black">{{ asDate(`${tip.point.month}-15`, { month: 'long', year: 'numeric' }) }}</p>
                <p class="mb-1.5 text-fin-grey-500">{{ tip.note }}</p>
                <p class="flex justify-between gap-4 font-medium text-fin-black">
                    <span>{{ total.label }}</span>
                    <span class="tabular-nums">{{ money(tip.point[total.key]) }}</span>
                </p>
                <p v-for="part in [...parts].reverse()" :key="part.key" class="flex items-center justify-between gap-4 text-fin-grey-600">
                    <span class="flex items-center gap-1.5">
                        <span class="h-2 w-2 rounded-sm" :style="{ backgroundColor: part.color }" />
                        {{ part.label }}
                    </span>
                    <span class="tabular-nums text-fin-black">{{ money(tip.point[part.key]) }}</span>
                </p>
                <p v-if="less && tip.point[less.key]" class="flex justify-between gap-4 text-fin-grey-600">
                    <span>{{ less.label }}</span>
                    <span class="tabular-nums text-fin-red-600">−{{ money(tip.point[less.key]) }}</span>
                </p>
            </div>
        </div>
    </div>
</template>
