<script setup>
import { Deferred, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Card from './Card.vue';
import FanChart from './FanChart.vue';
import StrategyPicker from './StrategyPicker.vue';
import { age } from '../composables/useStrategyBoard';
import { colorOf, money, moneyBrief } from '../lib/format';
import { oddsTone } from '../lib/odds';

/**
 * Every plan through the same random markets: how often its money lasts, what
 * it leaves in a bad, a typical and a good one, and a crash as work ends.
 *
 * `markets` is OperationPlanBoard::acrossMarkets(), by plan id. Deferred, so
 * it is undefined until it arrives.
 */
const props = defineProps({
    plans: { type: Array, required: true },
    markets: { type: Object, default: undefined },
    lastAge: { type: Number, required: true },
});

const selectedId = defineModel({ type: Number, default: null });

const selectedIndex = computed(() => Math.max(0, props.plans.findIndex((plan) => plan.id === selectedId.value)));
const selected = computed(() => props.plans[selectedIndex.value]);

const resultFor = (plan) => props.markets?.[plan.id];
const any = computed(() => Object.values(props.markets ?? {})[0]);
// The answers of a plan just added come with the next request.
const covered = computed(() => props.plans.filter(resultFor));
const sharesSome = computed(() => covered.value.some((plan) => resultFor(plan).spends_share));

const outcomes = [
    { key: 'p10', label: 'Left at the end, in a bad market' },
    { key: 'p50', label: 'In a typical one' },
    { key: 'p90', label: 'In a good one' },
];

const band = computed(() => resultFor(selected.value)?.balances.map(({ age: x, ...point }) => ({ x, ...point })) ?? []);
const steady = computed(() => selected.value.rows.map((row) => ({ x: row.age, y: row.money })));
</script>

<template>
    <Card title="Through good and bad markets" subtitle="Every plan run through the same random markets, with returns and inflation changing from year to year around its averages.">
        <template v-if="plans.length > 1" #actions>
            <StrategyPicker v-model="selectedId" :strategies="plans" :color-of="colorOf" />
        </template>

        <Deferred data="markets">
            <template #fallback>
                <div class="h-64 animate-pulse rounded-xl bg-fin-cream-200"><span class="sr-only">Running each plan through its markets</span></div>
            </template>

            <div v-if="covered.length" class="flex flex-col gap-6">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-fin-grey-200 text-xs text-fin-grey-500">
                                <th class="py-2 pr-3 text-left font-medium">Across {{ any.markets }} markets</th>
                                <th v-for="plan in covered" :key="plan.id" class="min-w-36 px-3 py-2 text-right font-semibold text-fin-black">{{ plan.name }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="border-b border-fin-grey-100">
                                <th scope="row" class="py-2.5 pr-3 text-left font-semibold text-fin-black">Money lasts to {{ lastAge }}</th>
                                <td v-for="plan in covered" :key="plan.id" class="px-3 py-2.5 text-right">
                                    <template v-if="resultFor(plan).spends_share">Always<span class="block text-xs text-fin-grey-500">It spends a share of what is left</span></template>
                                    <template v-else>
                                        <span class="font-semibold" :class="oddsTone(resultFor(plan).success_rate)">{{ resultFor(plan).success_rate }}%</span>
                                        <span v-if="resultFor(plan).typical_short_age" class="block text-xs text-fin-grey-500">of markets; if not, out around {{ resultFor(plan).typical_short_age }}</span>
                                        <span v-else class="block text-xs text-fin-grey-500">of markets</span>
                                    </template>
                                </td>
                            </tr>
                            <tr v-if="sharesSome" class="border-b border-fin-grey-100">
                                <th scope="row" class="py-2.5 pr-3 text-left font-medium text-fin-charcoal" title="The leanest retired year, in a bad market">Leanest year, in a bad market</th>
                                <td v-for="plan in covered" :key="plan.id" class="px-3 py-2.5 text-right text-fin-black">{{ resultFor(plan).leanest ? money(resultFor(plan).leanest.p10) : '—' }}</td>
                            </tr>
                            <tr v-for="outcome in outcomes" :key="outcome.key" class="border-b border-fin-grey-100">
                                <th scope="row" class="py-2.5 pr-3 text-left font-medium text-fin-charcoal">{{ outcome.label }}</th>
                                <td v-for="plan in covered" :key="plan.id" class="px-3 py-2.5 text-right text-fin-black" :title="money(resultFor(plan).ending[outcome.key])">{{ moneyBrief(resultFor(plan).ending[outcome.key]) }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="py-2.5 pr-3 text-left font-medium text-fin-charcoal">If markets crash as you retire</th>
                                <td v-for="plan in covered" :key="plan.id" class="px-3 py-2.5 text-right text-fin-black">
                                    <template v-if="!resultFor(plan).crash">—</template>
                                    <template v-else-if="resultFor(plan).crash.short_at_age"><span class="text-fin-red-600">Runs out at {{ resultFor(plan).crash.short_at_age }}</span></template>
                                    <template v-else>Lasts, {{ moneyBrief(resultFor(plan).crash.ending) }} left</template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <section v-if="band.length">
                    <h3 class="text-sm font-semibold text-fin-black">{{ selected.name }}: accounts and cash</h3>
                    <p class="mb-3 mt-0.5 text-xs text-fin-grey-500">In today's dollars. Eight markets in ten land inside the band.</p>
                    <FanChart :band="band" :line="steady" :color="colorOf(selectedIndex)" :format-x="age" />
                </section>

                <p class="text-xs leading-relaxed text-fin-grey-500">
                    A bad market is worse than nine in ten, and a good one better than nine in ten. The odds are good to within 3 or 4 points. Returns swing {{ any.return_volatility }} points a year either way, typically, as set on the <Link href="/finance/retirement" class="underline">retirement strategizer</Link>, and every account swings together, a savings account as much as a stock fund.
                    A crash takes 40 points off every account's return in the year you retire (next year, if you already have), and the years after are ordinary ones. Real crashes can last longer, and bad years come together more than these do.
                    Pay, rent and property values do not move with the market, and a plan that buys rentals buys the same ones in every market, out of retirement money if its savings fall short.
                </p>
            </div>
        </Deferred>
    </Card>
</template>
