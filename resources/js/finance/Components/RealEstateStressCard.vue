<script setup>
import { Deferred } from '@inertiajs/vue3';
import { computed } from 'vue';
import Card from './Card.vue';
import { asMonth, colorOf, money, moneyBrief } from '../lib/format';

/**
 * Every real estate strategy on a worse market, on whichever measure they
 * are judged on: a row to a test, with the best in each marked.
 *
 * Nothing here is worked out but the change from the plan. The figures come
 * after the page does (RealEstateStrategizerBoard::stressTests), so they are
 * missing at first.
 */
const props = defineProps({
    strategies: { type: Array, required: true },
    metric: { type: String, required: true },
    metricLabel: { type: String, required: true },
    stressTests: { type: Object, default: null },
});

const rows = computed(() => (props.stressTests?.tests ?? []).map((test) => {
    // A strategy added since these were worked out has no figures yet.
    const cells = props.strategies.map((strategy) => {
        const planned = props.stressTests.results[strategy.id]?.planned;
        const result = props.stressTests.results[strategy.id]?.[test.key];

        return result && { ...result, value: result[props.metric], change: result[props.metric] - planned[props.metric], plannedBuys: planned.bought };
    });
    const best = Math.max(...cells.filter(Boolean).map((cell) => cell.value));

    return { ...test, cells, best, leader: props.strategies[cells.findIndex((cell) => cell?.value === best)] };
}));

const verdict = computed(() => {
    const [planned, ...tests] = rows.value;

    if (!planned?.leader || props.strategies.length < 2) return 'Each run again on a worse market, for the whole run.';

    const held = tests.filter((test) => test.leader?.id === planned.leader.id).length;

    if (held === tests.length) return `${planned.leader.name} leads as planned, and still does in every test.`;

    const lost = tests.filter((test) => test.leader && test.leader.id !== planned.leader.id).map((test) => `${test.leader.name} when ${test.label.toLowerCase()}`);

    return `${planned.leader.name} leads as planned, but not in every test: ${lost.join('; ').replace(/when all three/g, 'with all three')}.`;
});

const signed = (value) => `${value < 0 ? '−' : '+'}${moneyBrief(Math.abs(value))}`;
</script>

<template>
    <Card title="Stress tests" :subtitle="stressTests ? `${metricLabel}. ${verdict}` : metricLabel" flush>
        <Deferred data="stress_tests">
            <template #fallback>
                <div class="flex flex-col gap-3 px-5 pb-5" role="status" aria-label="Running the stress tests">
                    <div v-for="line in 5" :key="line" class="h-6 animate-pulse rounded bg-fin-cream-200" />
                </div>
            </template>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-xs text-fin-grey-500">
                            <th class="sticky left-0 bg-fin-cream-50 px-5 py-2.5 text-left font-medium">If…</th>
                            <th v-for="(strategy, index) in strategies" :key="strategy.id" class="min-w-44 px-3 py-2.5 text-right font-semibold text-fin-black">
                                <span class="inline-flex items-center gap-1.5">
                                    <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(index) }" aria-hidden="true" />
                                    {{ strategy.name }}
                                </span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.key" class="border-b border-fin-grey-100 align-top last:border-b-0">
                            <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal">
                                {{ row.label }}
                                <span class="block text-[11px] font-normal text-fin-grey-500">{{ row.detail }}</span>
                            </th>
                            <td v-for="(cell, index) in row.cells" :key="strategies[index].id" class="whitespace-nowrap px-3 py-2.5 text-right">
                                <template v-if="cell">
                                    <span :class="strategies.length > 1 && cell.value === row.best ? 'text-fin-green-600' : 'text-fin-black'" :title="money(cell.value)">{{ moneyBrief(cell.value) }}</span>
                                    <span v-if="row.key !== 'planned'" class="block text-[11px] text-fin-grey-500">{{ Math.abs(cell.change) < 1 ? 'No change' : `${signed(cell.change)} from the plan` }}</span>
                                    <span v-if="cell.bought !== cell.plannedBuys" class="block text-[11px] text-fin-grey-500">Buys {{ cell.bought }}, not {{ cell.plannedBuys }}</span>
                                    <span v-if="cell.covered_total > 0" class="block text-[11px] text-fin-red-600" :title="`The cash first runs out ${asMonth(`${cell.short_on}-01`)}`">You cover {{ moneyBrief(cell.covered_total) }}</span>
                                </template>
                                <span v-else class="text-fin-grey-400">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Deferred>
    </Card>
</template>
