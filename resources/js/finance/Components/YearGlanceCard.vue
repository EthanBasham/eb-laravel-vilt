<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Card from './Card.vue';
import LineChart from './LineChart.vue';
import MonthBarsChart from './MonthBarsChart.vue';
import StatTile from './StatTile.vue';
import { asDate, money, moneySigned, percent } from '../lib/format';

/**
 * The year half of the glance page: the year's numbers, net worth and cash
 * flow month by month, and the month tabs that choose the month shown below
 * it. An outlook can be laid over the charts to compare against. Every
 * figure arrives finished from the server (YearGlanceBoard), as the page's
 * `year_glance`.
 *
 * A tab reloads only the month (`only: ['month_glance']`), so the year is
 * not worked out again for it.
 */
const props = defineProps({
    year: Number,
    previous: Number,
    next: Number,
    is_current: Boolean,
    current_month: String,
    outlooks: Array,
    compare: Object,
    summary: Object,
    months: Array,
    baseline: Object,
    // The month shown below, "Y-m".
    selected: { type: String, required: true },
});

const labels = computed(() => props.months.map((month) => month.label));

// A month of this year, keeping the outlook compared with.
const monthHref = (month) => `/finance/glance/${props.year}/${Number(month.month.slice(5))}${props.compare ? `?outlook=${props.compare.id}` : ''}`;

// One line per figure, drawn only through the months that have it.
const line = (key) => props.months
    .map((month, index) => ({ x: index + 1, y: month[key] }))
    .filter((point) => point.y !== null);

const netWorthSeries = computed(() => [
    { key: 'actual', label: 'Actual', color: 'var(--color-fin-black)', points: line('net_worth') },
    { key: 'projected', label: 'Projected now', color: 'var(--color-fin-chart-1)', points: line('net_worth_projected'), dashed: true },
    ...(props.baseline ? [{ key: 'planned', label: `As projected ${asDate(props.baseline.taken_on)}`, color: 'var(--color-fin-grey-400)', points: line('net_worth_planned'), dashed: true }] : []),
    ...(props.compare ? [{ key: 'compare', label: props.compare.name, color: 'var(--color-fin-chart-4)', points: line('net_worth_compare'), dashed: true }] : []),
]);

const hasNetWorth = computed(() => netWorthSeries.value.some((series) => series.points.length));

const cashflowSeries = computed(() => [
    {
        label: 'Income',
        color: 'var(--color-fin-chart-1)',
        values: props.months.map((month) => month.income),
        actual: props.months.map((month) => month.actual_income),
        compare: props.months.map((month) => month.compare_income),
    },
    {
        label: 'Expenses',
        color: 'var(--color-fin-chart-5)',
        values: props.months.map((month) => month.expenses),
        actual: props.months.map((month) => month.actual_expenses),
        compare: props.months.map((month) => month.compare_expenses),
    },
]);

const netWorthChange = computed(() => (props.summary.net_worth_start !== null && props.summary.net_worth_end !== null
    ? props.summary.net_worth_end - props.summary.net_worth_start
    : null));
</script>

<template>
    <Card :title="`${year} in numbers`" :subtitle="compare ? `Planned, with ${compare.name} beside it.` : 'As planned. Actual figures appear as you record them.'">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <StatTile
                label="Income" :value="money(summary.income)"
                :hint="[summary.actual_income !== null ? `${money(summary.actual_income)} recorded` : '', summary.compare ? `Outlook ${money(summary.compare.income)}` : ''].filter(Boolean).join(' · ')"
            />
            <StatTile
                label="Expenses" :value="money(summary.expenses)"
                :hint="[summary.actual_expenses !== null ? `${money(summary.actual_expenses)} recorded` : '', summary.unreviewed_expenses ? `${money(summary.unreviewed_expenses)} of it unreviewed` : '', summary.compare ? `Outlook ${money(summary.compare.expenses)}` : ''].filter(Boolean).join(' · ')"
            />
            <StatTile label="Income tax" :value="summary.taxes === null ? '—' : money(summary.taxes)" :hint="summary.taxes === null ? 'Not estimated for past years' : (summary.compare ? `Outlook ${money(summary.compare.taxes)}` : 'Estimated')" />
            <StatTile feature label="Left over" :value="moneySigned(summary.net)" :hint="`${percent(summary.savings_rate, 1)} of income`" />
            <StatTile
                accent label="Net worth by year end" :value="summary.net_worth_end === null ? '—' : money(summary.net_worth_end)"
                :hint="netWorthChange !== null ? `${moneySigned(netWorthChange)} on ${money(summary.net_worth_start)} at the start` : (summary.net_worth_now !== null ? `${money(summary.net_worth_now)} today` : '')"
            />
        </div>

        <div class="mt-4 grid items-start gap-5 border-t border-fin-grey-100 pt-4 xl:grid-cols-2">
            <section>
                <h3 class="text-sm font-semibold text-fin-black">Net worth</h3>
                <p class="mb-3 text-xs text-fin-grey-500">Month-end. Actual is each month's last balance update.</p>
                <LineChart v-if="hasNetWorth" :series="netWorthSeries" :x-ticks="12" :from-zero="false" :format-x="(x) => labels[x - 1]" />
                <p v-else class="py-10 text-center text-sm text-fin-grey-500">Nothing to draw for {{ year }} yet. Update your balances to start the line.</p>
            </section>

            <section>
                <h3 class="text-sm font-semibold text-fin-black">Cash flow</h3>
                <p class="mb-3 text-xs text-fin-grey-500">What comes in and goes out each month, when it lands.</p>
                <MonthBarsChart :labels="labels" :series="cashflowSeries" />
            </section>
        </div>

        <nav class="mt-4 flex flex-wrap gap-1.5 border-t border-fin-grey-100 pt-4" aria-label="Months">
            <Link
                v-for="month in months" :key="month.month" :href="monthHref(month)"
                :only="['month_glance']" preserve-scroll preserve-state
                class="rounded-full border px-3 py-1 text-xs"
                :class="month.month === selected ? 'border-fin-green-600 bg-fin-green-600 font-medium text-white' : (month.month === current_month ? 'border-fin-green-500 bg-fin-green-50 text-fin-green-700' : 'border-fin-grey-200 text-fin-grey-600 hover:border-fin-grey-300')"
                :aria-current="month.month === selected ? 'page' : undefined"
                :title="month.unrecorded ? `${month.unrecorded} ${month.unrecorded === 1 ? 'line' : 'lines'} with no actual recorded` : undefined"
            >
                <span class="inline-flex items-center gap-1.5">
                    {{ month.label }}
                    <span v-if="month.unrecorded" class="size-1.5 rounded-full bg-fin-red-600 ring-1 ring-white" aria-hidden="true" />
                    <span v-if="month.unrecorded" class="sr-only">({{ month.unrecorded }} not recorded)</span>
                </span>
            </Link>
        </nav>
    </Card>
</template>
