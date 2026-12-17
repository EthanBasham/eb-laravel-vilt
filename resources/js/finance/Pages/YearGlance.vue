<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconCalendarDue, IconChevronLeft, IconChevronRight, IconPencil, IconReceiptTax } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import LineChart from '../Components/LineChart.vue';
import MonthBarsChart from '../Components/MonthBarsChart.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, money, moneyExact, moneySigned, percent } from '../lib/format';

/**
 * Year at a Glance: the year's numbers on top, net worth and cash flow
 * month by month, and the dates that matter. An outlook can be laid over the
 * charts to compare against. Every figure arrives finished from the server.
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
    dates: Array,
    holdings: Array,
});

const labels = computed(() => props.months.map((month) => month.label));

const chooseOutlook = (event) => {
    const outlook = event.target.value;

    router.get(`/finance/glance/${props.year}`, outlook ? { outlook } : {}, { preserveScroll: true, preserveState: true });
};

// A month's own page.
const monthHref = (month) => `/finance/glance/${month.month.slice(0, 4)}/${Number(month.month.slice(5))}`;

const yearHref = (year) => `/finance/glance/${year}${props.compare ? `?outlook=${props.compare.id}` : ''}`;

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

// The dates, month by month.
const datesByMonth = computed(() => props.months
    .map((month) => ({ ...month, dates: props.dates.filter((date) => date.on.startsWith(month.month)) }))
    .filter((month) => month.dates.length));

const kindLabels = {
    tax: 'Estimated tax',
    filing: 'Tax return',
    once: 'One-time',
    annual: 'Yearly',
    quarterly: 'Quarterly',
    starts: 'Starts',
    ends: 'Ends',
    refinance: 'Refinance',
};

const isPast = (date) => date.on < new Date().toISOString().slice(0, 10);

const form = ref({ open: false, flow: null });
const edit = (flow) => { form.value = { open: true, flow }; };
</script>

<template>
    <FinShell title="Year at a glance">
        <template #title-aside>
            <Link :href="yearHref(previous)" class="fin-btn fin-btn-quiet printing:hidden" aria-label="Previous year"><IconChevronLeft :size="16" /></Link>
            <span class="min-w-16 text-center text-sm font-semibold text-fin-black">{{ year }}</span>
            <Link :href="yearHref(next)" class="fin-btn fin-btn-quiet printing:hidden" aria-label="Next year"><IconChevronRight :size="16" /></Link>
        </template>

        <template #actions>
            <label v-if="outlooks.length" class="flex items-center gap-2 text-sm text-fin-grey-600">
                Compare with
                <select class="!w-auto" :value="compare?.id ?? ''" @change="chooseOutlook">
                    <option value="">Nothing</option>
                    <option v-for="outlook in outlooks" :key="outlook.id" :value="outlook.id">{{ outlook.name }}</option>
                </select>
            </label>
        </template>

        <div class="flex flex-col gap-5">
            <Card :title="`${year} in numbers`" :subtitle="compare ? `Planned, with ${compare.name} beside it.` : 'As planned. Actual figures appear as you record them.'">
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                    <StatTile
                        label="Income" :value="money(summary.income)"
                        :hint="[summary.actual_income !== null ? `${money(summary.actual_income)} recorded` : '', summary.compare ? `Outlook ${money(summary.compare.income)}` : ''].filter(Boolean).join(' · ')"
                    />
                    <StatTile
                        label="Expenses" :value="money(summary.expenses)"
                        :hint="[summary.actual_expenses !== null ? `${money(summary.actual_expenses)} recorded` : '', summary.compare ? `Outlook ${money(summary.compare.expenses)}` : ''].filter(Boolean).join(' · ')"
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
                        class="rounded-full border px-3 py-1 text-xs"
                        :class="month.month === current_month ? 'border-fin-green-500 bg-fin-green-50 text-fin-green-700' : 'border-fin-grey-200 text-fin-grey-600 hover:border-fin-grey-300'"
                    >{{ month.label }}</Link>
                </nav>
            </Card>

            <Card title="Important dates" :subtitle="`Tax deadlines, yearly and quarterly bills, one-time amounts, and what starts or ends in ${year}.`" flush>
                <p v-if="!datesByMonth.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">Nothing dated in {{ year }}.</p>

                <div v-for="month in datesByMonth" :key="month.month" class="border-t border-fin-grey-100">
                    <h3 class="bg-fin-cream-50 px-5 py-2 text-xs font-semibold uppercase tracking-wide text-fin-grey-500" :class="{ 'text-fin-green-700': month.month === current_month }">
                        <Link :href="monthHref(month)" class="hover:text-fin-green-600 hover:underline">{{ month.label }}</Link>
                    </h3>
                    <ul>
                        <li v-for="(date, index) in month.dates" :key="`${date.on}-${index}`" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-2 text-sm first:border-0" :class="{ 'opacity-60': isPast(date) }">
                            <span class="w-20 shrink-0 text-xs tabular-nums text-fin-grey-500">{{ date.is_month ? 'In the month' : asDate(date.on, { month: 'short', day: 'numeric' }) }}</span>
                            <component :is="date.kind === 'tax' || date.kind === 'filing' ? IconReceiptTax : IconCalendarDue" :size="16" class="shrink-0 text-fin-grey-400" aria-hidden="true" />
                            <span class="min-w-0 flex-1">
                                <span class="font-medium text-fin-black">{{ date.title }}</span>
                                <span class="ml-2 whitespace-nowrap rounded-full bg-fin-grey-100 px-2 py-0.5 text-[11px] text-fin-grey-600">{{ kindLabels[date.kind] }}</span>
                            </span>
                            <span
                                v-if="date.amount !== undefined && date.amount !== null"
                                class="whitespace-nowrap font-medium tabular-nums"
                                :class="date.direction === 'income' ? 'text-fin-green-600' : 'text-fin-charcoal'"
                            >{{ date.direction === 'income' ? '+' : '−' }}{{ moneyExact(date.amount) }}</span>
                            <button v-if="date.flow" type="button" class="fin-icon-btn" :aria-label="`Edit ${date.title}`" @click="edit(date.flow)"><IconPencil :size="16" /></button>
                            <span v-else class="w-8" />
                        </li>
                    </ul>
                </div>
            </Card>
        </div>

        <FlowForm :open="form.open" :flow="form.flow" :direction="form.flow?.direction ?? 'expense'" :holdings="holdings" @close="form.open = false" />
    </FinShell>
</template>
