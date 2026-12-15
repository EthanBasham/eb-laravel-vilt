<script setup>
import { computed, ref } from 'vue';
import { chartColors, money } from '../lib/format';

/**
 * A small filled pie with its key beside it: parts of one whole, for a tile.
 *
 * Colours follow the item, not its size: each takes the next chart colour in
 * the order given, so a part keeps its colour as figures move. An item may
 * bring its own (`color`), as an "Unassigned" part does in grey. Past the
 * last chart colour the remaining items fold into "Other".
 *
 * Only parts above zero have a slice, sized against those parts alone; one
 * at or below zero is still listed in the key, its amount in red and no
 * share, so it is not lost. Every row gives the amount, then its share.
 */
const props = defineProps({
    // [{ label, value, color? }]
    items: { type: Array, required: true },
});

const coloured = computed(() => {
    const own = props.items.filter((item) => !item.color);
    const fixed = props.items.filter((item) => item.color);
    const kept = own.length > chartColors.length ? own.slice(0, chartColors.length - 1) : own;
    const rest = own.slice(kept.length);

    return [
        ...kept.map((item, index) => ({ ...item, color: chartColors[index] })),
        ...(rest.length ? [{ label: 'Other', value: rest.reduce((sum, item) => sum + item.value, 0), color: chartColors[chartColors.length - 1] }] : []),
        ...fixed,
    ];
});

const total = computed(() => coloured.value.reduce((sum, item) => sum + Math.max(0, item.value), 0));

const share = (item) => (total.value > 0 ? Math.max(0, item.value) / total.value : 0);

/*
 * Each slice is a path from the centre out to the rim and round its share of
 * the circle. A single slice that is the whole is drawn as a full circle,
 * since an arc cannot start and end at the same point.
 */
const RADIUS = 50;

const point = (fraction) => {
    const angle = fraction * 2 * Math.PI - Math.PI / 2;

    return `${50 + RADIUS * Math.cos(angle)} ${50 + RADIUS * Math.sin(angle)}`;
};

const slices = computed(() => {
    let start = 0;

    return coloured.value.filter((item) => share(item) > 0).map((item) => {
        const fraction = share(item);
        const path = fraction >= 0.9999
            ? null
            : `M 50 50 L ${point(start)} A ${RADIUS} ${RADIUS} 0 ${fraction > 0.5 ? 1 : 0} 1 ${point(start + fraction)} Z`;

        start += fraction;

        return { ...item, path, percent: Math.round(fraction * 100) };
    });
});

const active = ref(null);
</script>

<template>
    <div class="flex items-center gap-4">
        <svg viewBox="0 0 100 100" class="h-20 w-20 shrink-0" role="img" :aria-label="slices.map((slice) => `${slice.label} ${slice.percent}%`).join(', ')">
            <circle v-if="!slices.length" cx="50" cy="50" :r="RADIUS" fill="var(--color-fin-grey-100)" />
            <template v-for="slice in slices" :key="slice.label">
                <circle
                    v-if="slice.path === null" cx="50" cy="50" :r="RADIUS" :fill="slice.color"
                    @mouseenter="active = slice.label" @mouseleave="active = null"
                >
                    <title>{{ slice.label }}: {{ money(slice.value) }} ({{ slice.percent }}%)</title>
                </circle>
                <path
                    v-else :d="slice.path" :fill="slice.color" stroke="var(--color-fin-white)" stroke-width="1.5" stroke-linejoin="round"
                    :opacity="active === null || active === slice.label ? 1 : 0.45"
                    @mouseenter="active = slice.label" @mouseleave="active = null"
                >
                    <title>{{ slice.label }}: {{ money(slice.value) }} ({{ slice.percent }}%)</title>
                </path>
            </template>
        </svg>

        <ul class="flex min-w-0 flex-1 flex-col gap-1 text-xs">
            <li
                v-for="item in coloured" :key="item.label" class="flex items-center justify-between gap-3 rounded px-1"
                :class="active === item.label ? 'bg-fin-cream-100' : ''"
                @mouseenter="active = item.label" @mouseleave="active = null"
            >
                <span class="flex min-w-0 items-center gap-1.5 text-fin-charcoal">
                    <span class="h-2 w-2 shrink-0 rounded-sm" :style="{ backgroundColor: item.color }" />
                    <span class="truncate">{{ item.label }}</span>
                </span>
                <span class="whitespace-nowrap tabular-nums text-fin-grey-500">
                    <span class="font-medium" :class="item.value < 0 ? 'text-fin-red-600' : 'text-fin-black'">{{ money(item.value) }}</span>
                    <template v-if="item.value > 0"> · {{ Math.round(share(item) * 100) }}%</template>
                </span>
            </li>
        </ul>
    </div>
</template>
