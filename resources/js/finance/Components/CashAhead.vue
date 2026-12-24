<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import LineChart from './LineChart.vue';
import { asDate, chartColors, money, moneyExact } from '../lib/format';

/**
 * A cash account's balance over the next month, its lowest day marked, and
 * the next few things to land. Every figure is CashAccountBoard's.
 */
const props = defineProps({
    ahead: { type: Object, required: true },
    // The names of transfers another account's balance decides.
    leftOut: { type: Array, default: () => [] },
});

const day = (value) => asDate(value, { month: 'short', day: 'numeric' });
const dayAt = (index) => (index === 0 ? 'Today' : day(props.ahead.days[index]?.date));

const series = computed(() => [{ label: 'Balance', color: chartColors[0], area: true, points: props.ahead.days.map(({ balance }, index) => ({ x: index, y: balance })) }]);
const mark = computed(() => ({ x: props.ahead.days.findIndex(({ date }) => date === props.ahead.low.date), y: props.ahead.low.balance, label: `Lowest: ${money(props.ahead.low.balance)}` }));
</script>

<template>
    <div>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-xs font-medium text-fin-grey-500">Next 30 days</h3>
            <Link href="/finance/glance" class="text-xs font-medium text-fin-green-600 hover:underline">Month at a Glance</Link>
        </div>

        <LineChart class="mt-2" :series="series" :mark="mark" :height="190" stepped :format-x="dayAt" :format-tip="moneyExact" />

        <ul v-if="ahead.upcoming.length" class="mt-3 grid grid-cols-[repeat(auto-fit,minmax(min(100%,13rem),1fr))] gap-2.5">
            <li v-for="next in ahead.upcoming" :key="`${next.on} ${next.key}`" class="rounded-lg bg-fin-cream-50 px-3 py-2 text-sm">
                <span class="block text-xs text-fin-grey-500">{{ day(next.on) }}</span>
                <span class="flex justify-between gap-2">
                    <span class="min-w-0 truncate font-medium text-fin-black" :title="next.name">{{ next.name }}</span>
                    <span class="shrink-0 font-semibold" :class="next.amount > 0 ? 'text-fin-green-600' : 'text-fin-black'">{{ next.amount > 0 ? '+' : '−' }}{{ money(Math.abs(next.amount)) }}</span>
                </span>
            </li>
        </ul>

        <p class="mt-3 text-xs text-fin-grey-500">
            Worked out from {{ ahead.from }} and what you have planned.<template v-if="ahead.has_spread"> Anything with no set day is spread evenly over its month.</template>
            <template v-if="leftOut.length"> Not counted, as the other account's balance decides it: {{ leftOut.join(', ') }}.</template>
        </p>
    </div>
</template>
