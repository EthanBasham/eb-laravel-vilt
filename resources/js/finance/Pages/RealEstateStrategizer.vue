<script setup>
import { router } from '@inertiajs/vue3';
import { IconAdjustments, IconCopy, IconPencil, IconPlus, IconSparkles, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import LineChart from '../Components/LineChart.vue';
import RealEstatePlanForm from '../Components/RealEstatePlanForm.vue';
import RealEstateStressCard from '../Components/RealEstateStressCard.vue';
import RealEstateStrategyForm from '../Components/RealEstateStrategyForm.vue';
import StatTile from '../Components/StatTile.vue';
import StrategyPicker from '../Components/StrategyPicker.vue';
import { useStrategyBoard } from '../composables/useStrategyBoard';
import { asMonth, colorOf, money, moneyBrief } from '../lib/format';
import { plansWarning } from '../lib/plans';

/**
 * The Real Estate Strategizer: ways of building a rental portfolio, each
 * run by the server on the same plan from the same start, and set side by
 * side on whichever measure is chosen.
 *
 * Nothing here calculates. Each strategy arrives with its years, its events
 * and its summary already worked out (RealEstateStrategizerBoard).
 */
const props = defineProps({
    plan: Object,
    defaults: Object,
    metrics: Object,
    financing: Object,
    equity_sources: Object,
    exchange_triggers: Object,
    exchange_targets: Object,
    max_strategies: Number,
    assumptions: Object,
    outlooks: Array,
    profile_inflation: Number,
    fleet: Object,
    strategies: Array,
    // Deferred: undefined until it arrives.
    stress_tests: Object,
});

const { form, build, edit, selectedId, selected } = useStrategyBoard(() => props.strategies);

const planOpen = ref(false);

const addStarters = () => router.post('/finance/real-estate/strategies/starters', {}, { preserveScroll: true });
const duplicate = (strategy) => router.post(`/finance/real-estate/strategies/${strategy.id}/duplicate`, {}, { preserveScroll: true });

const remove = (strategy) => {
    if (window.confirm(`Remove ${strategy.name}?${plansWarning(strategy.plans)}`)) {
        router.delete(`/finance/real-estate/strategies/${strategy.id}`, { preserveScroll: true });
    }
};

// The measure the strategies are judged on: saved, so it is there next time.
const metric = computed(() => props.plan.metric);
const chooseMetric = (key) => {
    if (key !== metric.value) {
        router.put('/finance/real-estate/metric', { metric: key }, { preserveScroll: true, preserveState: true });
    }
};

const lines = (field) => props.strategies.map((strategy, index) => ({
    key: strategy.id,
    label: strategy.name,
    color: colorOf(index),
    points: strategy.years.map((year) => ({ x: year.year, y: year[field] })),
}));

/*
 * The comparison, a row to a figure. `best` names which end of the row is the
 * one to want, and marks whichever strategies reach it. `format` is money
 * unless it says otherwise.
 */
const figures = computed(() => [
    { key: 'doors', label: 'Properties at the end', format: (value) => String(value) },
    { key: 'value', label: 'What they are worth' },
    { key: 'debt', label: 'Owed on them', best: 'low' },
    { key: 'equity', label: 'Equity' },
    { key: 'cash', label: 'Cash set aside' },
    { key: 'net_worth', label: props.metrics.net_worth.label, best: 'high', strong: metric.value === 'net_worth' },
    { key: 'net_worth_sold', label: props.metrics.net_worth_sold.label, best: 'high', strong: metric.value === 'net_worth_sold', note: (summary) => `${moneyBrief(summary.selling_costs)} to sell, ${moneyBrief(summary.sale_tax)} in tax` },
    { key: 'after_tax_cash_flow', label: `${props.metrics.after_tax_cash_flow.label}, last year`, best: 'high', strong: metric.value === 'after_tax_cash_flow', note: (summary) => `${moneyBrief(summary.cash_flow)} before tax` },
    { key: 'contributed_total', label: 'Put in along the way', best: 'low', note: (summary) => (summary.covered_total > 0 ? `${moneyBrief(summary.covered_total)} of it to cover shortfalls` : null) },
    // Only once a strategy does either.
    ...(props.strategies.some((strategy) => strategy.summary.borrowed_total > 0) ? [{ key: 'borrowed_total', label: 'Borrowed against equity' }] : []),
    ...(props.strategies.some((strategy) => strategy.summary.exchanged > 0) ? [{ key: 'tax_deferred_total', label: 'Tax deferred by exchanges', note: (summary) => `${summary.exchanged} exchanged` }] : []),
]);

const bestOf = (figure) => {
    if (!figure.best || props.strategies.length < 2) return null;

    const values = props.strategies.map((strategy) => strategy.summary[figure.key]);

    return figure.best === 'low' ? Math.min(...values) : Math.max(...values);
};

const leader = computed(() => {
    if (!props.strategies.length) return null;

    return props.strategies.reduce((best, strategy) => (strategy.summary[metric.value] > best.summary[metric.value] ? strategy : best));
});

const lastYear = computed(() => props.strategies[0]?.years.at(-1)?.year);
const percentOrDash = (value) => (value === null || value === undefined ? '—' : `${value}%`);
</script>

<template>
    <FinShell title="Real estate strategizer" subtitle="Ways of building a rental portfolio, run on the same plan from the same start and set side by side.">
        <template #actions>
            <button type="button" class="fin-btn fin-btn-quiet" @click="planOpen = true"><IconAdjustments :size="16" /> The plan</button>
            <button type="button" class="fin-btn fin-btn-primary" :disabled="strategies.length >= max_strategies" @click="build"><IconPlus :size="16" /> Strategy</button>
        </template>

        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile accent label="Starting with" :value="money(assumptions.opening_cash)" :hint="`Cash, plus ${money(fleet.owned_equity)} of equity in ${fleet.flotillas.filter((flotilla) => flotilla.is_included).length} rental(s) owned`" />
                <StatTile label="Put in each month" :value="money(plan.monthly_contribution)" :hint="`Rising ${assumptions.inflation}% a year · cash earns ${plan.cash_yield}%`" />
                <StatTile label="Buying" :value="money(plan.price)" :hint="`Today's price · ${money(plan.monthly_rent)} a month in rent`" />
                <StatTile label="The market" :value="`${assumptions.appreciation}% / yr`" :hint="`${assumptions.outlook_name ?? 'As entered'} · appreciation · rent ${assumptions.rent_growth}% · loans at ${plan.mortgage_rate}% for ${plan.term_years} years`" />
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <span class="text-xs font-medium text-fin-grey-600">Judge them on</span>
                <div class="flex flex-wrap gap-1.5" role="group" aria-label="What the strategies are judged on">
                    <button v-for="(option, key) in metrics" :key="key" type="button" class="fin-pill" :aria-pressed="key === metric" :title="option.hint" @click="chooseMetric(key)">
                        {{ option.label }}
                    </button>
                </div>
                <span class="text-xs text-fin-grey-500">{{ metrics[metric].hint }}</span>
            </div>

            <EmptyState v-if="!strategies.length" title="No strategies yet" body="A strategy is how each property is paid for, how many to buy, whether to borrow against what you own, and when to exchange a rental for another. Every strategy runs on the plan above, so the comparison is of what each decides.">
                <button type="button" class="fin-btn fin-btn-primary" @click="addStarters"><IconSparkles :size="16" /> Start with cash only and 25% down</button>
                <button type="button" class="fin-btn fin-btn-quiet" @click="build"><IconPlus :size="16" /> Build one</button>
            </EmptyState>

            <template v-else>
                <Card title="Side by side" :subtitle="`Where each stands at the end of ${lastYear}, in each year's own dollars. A green figure is the best in its row.`" flush>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left align-top text-xs text-fin-grey-500">
                                    <th class="sticky left-0 bg-fin-cream-50 px-5 py-2.5 font-medium">&nbsp;</th>
                                    <th v-for="(strategy, index) in strategies" :key="strategy.id" class="min-w-44 px-3 py-2.5 text-right font-normal">
                                        <span class="flex items-center justify-end gap-1.5 text-sm font-semibold text-fin-black">
                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(index) }" aria-hidden="true" />
                                            {{ strategy.name }}
                                        </span>
                                        <span class="mt-0.5 block">{{ strategy.description }}</span>
                                        <span class="mt-1 flex justify-end">
                                            <button type="button" class="fin-icon-btn" :aria-label="`Edit ${strategy.name}`" @click="edit(strategy)"><IconPencil :size="15" /></button>
                                            <button type="button" class="fin-icon-btn" :aria-label="`Copy ${strategy.name}`" :disabled="strategies.length >= max_strategies" @click="duplicate(strategy)"><IconCopy :size="15" /></button>
                                            <button type="button" class="fin-icon-btn" :aria-label="`Remove ${strategy.name}`" @click="remove(strategy)"><IconTrash :size="15" /></button>
                                        </span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="figure in figures" :key="figure.key" class="border-b border-fin-grey-100" :class="{ 'bg-fin-cream-50/60': figure.strong }">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left" :class="figure.strong ? 'font-semibold text-fin-black' : 'font-medium text-fin-charcoal'">{{ figure.label }}</th>
                                    <td
                                        v-for="strategy in strategies" :key="strategy.id" class="whitespace-nowrap px-3 py-2.5 text-right"
                                        :class="[figure.strong ? 'font-semibold' : '', strategy.summary[figure.key] === bestOf(figure) ? 'text-fin-green-600' : 'text-fin-black']"
                                        :title="figure.format ? undefined : money(strategy.summary[figure.key])"
                                    >
                                        {{ figure.format ? figure.format(strategy.summary[figure.key]) : moneyBrief(strategy.summary[figure.key]) }}
                                        <span v-if="figure.note?.(strategy.summary)" class="block text-[11px] font-normal text-fin-grey-500">{{ figure.note(strategy.summary) }}</span>
                                    </td>
                                </tr>
                                <tr class="border-b border-fin-grey-100">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal">First purchase</th>
                                    <td v-for="strategy in strategies" :key="strategy.id" class="whitespace-nowrap px-3 py-2.5 text-right text-fin-black">
                                        {{ strategy.summary.first_purchase ? asMonth(`${strategy.summary.first_purchase}-01`) : 'Never' }}
                                        <span class="block text-[11px] text-fin-grey-500">{{ strategy.summary.bought }} bought in all</span>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal">Risk along the way</th>
                                    <td v-for="strategy in strategies" :key="strategy.id" class="whitespace-nowrap px-3 py-2.5 text-right text-fin-black">
                                        <span title="The most owed against what everything is worth, in any year">{{ percentOrDash(strategy.summary.peak_ltv) }} loan-to-value at most</span>
                                        <span class="block text-[11px] text-fin-grey-500" title="Net operating income over loan payments, in the leanest year: under 1 means the rent does not cover the loans">
                                            {{ strategy.summary.lowest_dscr === null ? 'No loans' : `Rent covers the loans ${strategy.summary.lowest_dscr}× at worst` }}
                                        </span>
                                        <span v-if="strategy.summary.short_on" class="block text-[11px] font-semibold text-fin-red-600">Cash runs out {{ asMonth(`${strategy.summary.short_on}-01`) }}</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>

                <div class="grid gap-5 xl:grid-cols-2">
                    <Card :title="metrics[metric].label" :subtitle="leader && strategies.length > 1 ? `${leader.name} leads by the end.` : metrics[metric].hint">
                        <LineChart :series="lines(metric)" :height="240" :x-ticks="6" />
                    </Card>
                    <Card title="Properties owned" subtitle="How many each strategy holds, year by year.">
                        <LineChart :series="lines('doors')" :height="240" :x-ticks="6" :format-y="(value) => String(Math.round(value))" />
                    </Card>
                </div>

                <RealEstateStressCard :strategies="strategies" :metric="metric" :metric-label="metrics[metric].label" :stress-tests="stress_tests" />

                <Card v-if="selected" title="A closer look" subtitle="One strategy: what it bought, borrowed and exchanged, and each year's figures.">
                    <template v-if="strategies.length > 1" #actions>
                        <StrategyPicker v-model="selectedId" :strategies="strategies" :color-of="colorOf" />
                    </template>

                    <div class="flex flex-col gap-7">
                        <section v-if="selected.events.length">
                            <h3 class="mb-3 text-sm font-semibold text-fin-black">What happens</h3>
                            <ol class="flex flex-col gap-2">
                                <li v-for="(event, index) in selected.events" :key="index" class="flex gap-4 text-sm">
                                    <span class="w-20 shrink-0 font-medium text-fin-black">{{ asMonth(`${event.month}-01`) }}</span>
                                    <span>
                                        <span class="font-medium" :class="['short', 'refused', 'blocked'].includes(event.kind) ? 'text-fin-red-600' : 'text-fin-black'">{{ event.label }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ event.detail }}</span>
                                    </span>
                                </li>
                            </ol>
                        </section>

                        <section>
                            <h3 class="mb-3 text-sm font-semibold text-fin-black">Year by year</h3>
                            <div class="max-h-[26rem] overflow-auto rounded-xl border border-fin-grey-200">
                                <table class="w-full text-sm">
                                    <thead class="sticky top-0">
                                        <tr class="bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                            <th class="px-4 py-2.5 font-medium">Year</th>
                                            <th class="px-3 py-2.5 text-right font-medium">Owned</th>
                                            <th class="px-3 py-2.5 text-right font-medium" title="Collected, after vacancy">Rent</th>
                                            <th class="px-3 py-2.5 text-right font-medium" title="Taxes, insurance, HOA, management and upkeep">Costs</th>
                                            <th class="px-3 py-2.5 text-right font-medium">Loan payments</th>
                                            <th class="px-3 py-2.5 text-right font-medium" title="Rent less costs and loan payments">Cash flow</th>
                                            <th class="px-3 py-2.5 text-right font-medium" title="What the rentals save in tax (or cost), depreciation included">Tax effect</th>
                                            <th class="px-3 py-2.5 text-right font-medium">Value</th>
                                            <th class="px-3 py-2.5 text-right font-medium">Owed</th>
                                            <th class="px-3 py-2.5 text-right font-medium" title="Cash flow, principal paid and appreciation over the equity the year started with, before tax">Return on equity</th>
                                            <th class="px-3 py-2.5 text-right font-medium">Cash</th>
                                            <th class="px-3 py-2.5 text-right font-medium" title="What you had to add because the cash ran out">Shortfall</th>
                                            <th class="px-3 py-2.5 text-right font-medium">Net worth</th>
                                            <th class="px-4 py-2.5 text-right font-medium" title="After selling costs and the tax on the sale">If sold</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="year in selected.years" :key="year.year" class="border-t border-fin-grey-100">
                                            <td class="whitespace-nowrap px-4 py-2 font-medium text-fin-black">{{ year.year }}<span v-if="year.months < 12" class="font-normal text-fin-grey-500"> · {{ year.months }} mo</span></td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ year.doors }}<span v-if="year.bought" class="text-fin-green-600"> +{{ year.bought }}</span><span v-if="year.exchanged" class="text-fin-grey-500" title="Exchanged"> ⇄{{ year.exchanged }}</span></td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(year.rent) }}</td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(year.operating) }}</td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(year.payment) }}</td>
                                            <td class="px-3 py-2 text-right" :class="year.cash_flow < 0 ? 'text-fin-red-600' : 'text-fin-charcoal'">{{ money(year.cash_flow) }}</td>
                                            <td class="px-3 py-2 text-right" :class="year.tax_effect < 0 ? 'text-fin-red-600' : 'text-fin-charcoal'">{{ money(year.tax_effect) }}</td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(year.value) }}</td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(year.debt) }}</td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ percentOrDash(year.return_on_equity) }}</td>
                                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(year.cash) }}</td>
                                            <td class="px-3 py-2 text-right" :class="year.covered > 0 ? 'text-fin-red-600' : 'text-fin-charcoal'">{{ year.covered > 0 ? money(year.covered) : '—' }}</td>
                                            <td class="px-3 py-2 text-right font-medium text-fin-black">{{ money(year.net_worth) }}</td>
                                            <td class="px-4 py-2 text-right text-fin-charcoal">{{ money(year.net_worth_sold) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </div>
                </Card>

                <p class="text-xs text-fin-grey-500">
                    A planning model, not tax advice. Each month every rental is carried forward as the Real Estate Projector carries one, and its cash flow, the month's contribution and the cash's interest land in the cash set aside.
                    A strategy buys when that cash covers the price (or the down payment) and the closing costs and still leaves the reserve; at most one a month, earning from the month after.
                    The rentals' tax is settled each December as one — rent less costs, deductible interest and depreciation (27.5 years, the price and closing costs less the land), at your household's marginal rate, with losses deducted as {{ assumptions.rental_losses?.toLowerCase() }} allows and the rest carried forward.
                    "If sold" takes off {{ plan.selling_percent }}% selling costs and the tax on the sale: depreciation recaptured as ordinary income (at most 25% federally), the rest of the gain at capital gains rates, and any suspended losses freed. It leaves out the net investment income tax.
                </p>
                <p class="text-xs text-fin-grey-500">
                    When the cash runs out you are taken to cover it: that counts as money put in, and comes off net worth with the interest it would have earned.
                    A strategy that uses equity borrows only what completes a purchase, and not within a year of buying or borrowing against the same property. It also stops borrowing, and stops exchanges triggered by a low return, for a year after any month you had to cover. Loan costs are paid out of the loan and not deducted from tax.
                    A 1031 exchange sells a rental each December its rule is met, never a home. Everything the sale leaves goes into the replacement; cash beyond the reserve is added if it is needed to match the price sold for, and whatever still falls short is taxed.
                    The old basis and depreciation carry over, so the deferred gain is taxed in "If sold". It leaves out the intermediary's fee and any rent lost while a replacement is found.
                    The stress tests change only what each row says, from the first month to the last; everything else stays as planned.
                    When prices rise more slowly, what is bought later costs less too while its rent doesn't, so a strategy that keeps buying can come out ahead. A sudden crash is not modelled.
                </p>
            </template>
        </div>

        <RealEstateStrategyForm :open="form.open" :strategy="form.strategy" :financing="financing" :equity-sources="equity_sources" :exchange-triggers="exchange_triggers" :exchange-targets="exchange_targets" @close="form.open = false" />
        <RealEstatePlanForm :open="planOpen" :plan="plan" :fleet="fleet" :assumptions="assumptions" :outlooks="outlooks" :profile-inflation="profile_inflation" @close="planOpen = false" />
    </FinShell>
</template>
