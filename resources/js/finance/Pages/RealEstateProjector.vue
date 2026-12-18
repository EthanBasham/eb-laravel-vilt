<script setup>
import { Link } from '@inertiajs/vue3';
import { IconAlertTriangle, IconFlag } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import BalanceBarsChart from '../Components/BalanceBarsChart.vue';
import Card from '../Components/Card.vue';
import EmptyState from '../Components/EmptyState.vue';
import Field from '../Components/Field.vue';
import FinShell from '../Components/FinShell.vue';
import ProjectorTabs from '../Components/ProjectorTabs.vue';
import StackedBarsChart from '../Components/StackedBarsChart.vue';
import StatTile from '../Components/StatTile.vue';
import ToolNumber from '../Components/ToolNumber.vue';
import { useToolQuery } from '../composables/useToolQuery';
import { asDate, asMonth, chartColors, money, moneyShort, moneySigned, percent } from '../lib/format';

/**
 * The Real Estate Projector: one property held and never sold or
 * refinanced, year by year or month by month. Every figure comes from the
 * server (RealEstateProjectorBoard, RentalProjection); the page picks the
 * view and which year's months to list.
 */
const props = defineProps({
    options: Object,
    flotillas: Array,
    flotilla: Object,
    assumptions: Object,
    start: String,
    years: Array,
    months: Array,
    summary: Object,
    milestones: Array,
    tools: Array,
    // Which dollars every projector shows, chosen in the tab bar.
    dollars: String,
});

const params = useToolQuery(props.options);

const inTodaysDollars = computed(() => props.dollars === 'today');
const dollarsNote = computed(() => (inTodaysDollars.value ? 'In today\'s dollars.' : 'In each year\'s dollars.'));
const hasCash = computed(() => props.flotilla?.cash_invested > 0);
const last = computed(() => props.years?.[props.years.length - 1]);

// The months listed: one year's at a time.
const shownYear = ref(props.years?.[0]?.year ?? null);
watch(() => props.years, (years) => {
    if (years && !years.some((year) => year.year === shownYear.value)) shownYear.value = years[0]?.year ?? null;
});
const rows = computed(() => (params.view === 'monthly'
    ? props.months.filter((month) => Number(month.month.slice(0, 4)) === shownYear.value)
    : props.years));

const labelOf = (row) => (row.month ? asMonth(`${row.month}-01`) : String(row.year));

/*
 * The table's columns, in groups. `kind` says how a figure is written:
 * money, a signed gain, a rate, or a cost (shown as it is, but toned).
 */
const groups = computed(() => [
    {
        label: 'Rent',
        columns: [
            { key: 'rent_month', label: 'Rent a month', value: (row) => row.rent_gross / row.months },
            ...(props.assumptions?.vacancy > 0 ? [{ key: 'vacancy', label: 'Vacancy', kind: 'cost' }] : []),
            { key: 'rent', label: 'Rent collected' },
        ],
    },
    {
        label: 'Costs',
        columns: [
            { key: 'taxes_insurance', label: 'Taxes & insurance', kind: 'cost' },
            { key: 'hoa', label: 'HOA', kind: 'cost' },
            { key: 'management', label: 'Management', kind: 'cost' },
            { key: 'maintenance', label: 'Maintenance', kind: 'cost' },
            { key: 'other_costs', label: 'Other', kind: 'cost' },
        ],
    },
    {
        label: 'Loan',
        columns: [
            { key: 'payment', label: 'Payment', kind: 'cost' },
            { key: 'principal', label: 'Principal' },
            { key: 'interest', label: 'Interest', kind: 'cost' },
            { key: 'balance', label: 'Balance' },
        ],
    },
    {
        label: 'Cash',
        columns: [
            { key: 'cash_flow', label: 'Cash flow', kind: 'signed' },
        ],
    },
    {
        label: 'Value & equity',
        columns: [
            { key: 'appreciation', label: 'Appreciation', kind: 'signed' },
            { key: 'value', label: 'Value' },
            { key: 'equity_gain', label: 'Equity gain', kind: 'signed', title: 'Principal paid down + appreciation' },
            { key: 'equity', label: 'Equity' },
            { key: 'equity_percent', label: 'Equity %', kind: 'rate' },
        ],
    },
    {
        label: 'Tax',
        columns: [
            { key: 'depreciation', label: 'Depreciation' },
            { key: 'depreciation_savings', label: 'Depreciation savings', kind: 'signed' },
            { key: 'loss_savings', label: 'Passive loss savings', kind: 'signed' },
            { key: 'rental_tax', label: 'Tax on rent', kind: 'cost', title: 'What the rent less its costs and interest would owe before depreciation' },
            { key: 'marginal_rate', label: 'Marginal rate', kind: 'rate' },
        ],
    },
    {
        label: 'Returns',
        columns: [
            { key: 'after_tax_cash_flow', label: 'Cash flow + tax savings', kind: 'signed' },
            { key: 'net_worth_gain', label: 'Net worth gain', kind: 'signed', strong: true },
            { key: 'net_worth_roi', label: 'Net worth ROI', kind: 'rate', title: 'Net worth gain ÷ the equity in it at the start' },
            { key: 'cash_flow_rate', label: 'Cash flow rate', kind: 'rate', title: 'Cash flow ÷ cash put in' },
            { key: 'total_roi', label: 'Total ROI', kind: 'rate', strong: true, title: 'Net worth gain ÷ cash put in' },
        ],
    },
]);

const columns = computed(() => groups.value.flatMap((group) => group.columns.map((column, index) => ({ ...column, first: index === 0 }))));
const cell = (row, column) => (column.value ? column.value(row) : row[column.key]);
const write = (value, column) => {
    if (column.kind === 'rate') return value === null || value === undefined ? '—' : percent(value, 1);
    if (column.kind === 'signed') return moneySigned(value);

    return money(value);
};
const tone = (value, column) => {
    if (column.kind === 'signed' && value < 0) return 'text-fin-red-600';
    if (column.kind === 'signed' && value > 0) return 'text-fin-green-600';
    if (column.kind === 'cost' && value) return 'text-fin-grey-600';

    return 'text-fin-charcoal';
};

// The charts read the years, whatever the table shows.
const points = (key) => (props.years ?? []).map((year) => ({ x: year.year, y: year[key] }));
const valueBars = computed(() => ({ label: 'Value', color: chartColors[0], points: points('value') }));
const valueLines = computed(() => [
    { label: 'Equity', color: chartColors[1], points: points('equity') },
    { label: 'Owed', color: chartColors[3], points: points('balance') },
]);
const gainParts = [
    { key: 'cash_flow', label: 'Cash flow', color: chartColors[2] },
    { key: 'principal', label: 'Principal paid down', color: chartColors[1] },
    { key: 'appreciation', label: 'Appreciation', color: chartColors[0] },
    { key: 'tax_effect', label: 'Tax savings (net)', color: chartColors[4] },
];
const gainPoints = computed(() => (props.years ?? []).map((year) => ({ x: year.year, ...Object.fromEntries(gainParts.map((part) => [part.key, year[part.key]])) })));

const lossesHint = {
    active: 'Up to $25,000 of a loss comes off other income, phased out between $100,000 and $150,000 of income. The rest is carried forward.',
    professional: 'A real estate professional deducts every loss against other income.',
    passive: 'No loss comes off other income: each is carried forward against later rental income.',
};

const milestoneWhen = (on) => (on.length === 4 ? on : asMonth(`${on}-01`));
</script>

<template>
    <FinShell title="Real Estate Projector" subtitle="A property held for the long run — no sale, no refinance — with its cash flow, equity, depreciation and returns, year by year or month by month.">
        <ProjectorTabs current="real-estate" :tools="tools" />

        <EmptyState v-if="!flotilla" title="No property to project" body="Add a real estate flotilla — the property, its loan and its rent — on the Fleet page, and it can be projected here.">
            <Link href="/finance/fleet" class="fin-btn fin-btn-primary">Go to the Fleet</Link>
        </EmptyState>

        <div v-else class="flex flex-col gap-5">
            <Card title="Assumptions" :subtitle="`From ${asMonth(`${start}-01`)}. Blank fields follow the fleet; Static rents and costs rise with inflation here, and a fixed yearly change is kept.`">
                <template #actions>
                    <Field v-if="flotillas.length > 1" label="Property" class="w-full sm:w-64">
                        <select v-model="params.flotilla">
                            <option v-for="option in flotillas" :key="option.id" :value="option.id">{{ option.name }}</option>
                        </select>
                    </Field>
                    <Link :href="`/finance/flotillas/${flotilla.id}`" class="fin-btn fin-btn-quiet">Edit {{ flotilla.name }}</Link>
                </template>

                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <ToolNumber v-model="params.years" label="Years" step="1" min="1" max="40" />
                    <ToolNumber v-model="params.appreciation" label="Appreciation" suffix="% / yr" step="0.1" :hint="`Blank: its own, ${percent(flotilla.own_appreciation)}.`" />
                    <ToolNumber v-model="params.rent_growth" label="Rent rises by" suffix="% / yr" step="0.1" hint="Blank: as each rent is entered." />
                    <ToolNumber v-model="params.inflation" label="Inflation" suffix="% / yr" step="0.1" :hint="`Blank: ${percent(assumptions.inflation)}. Taxes, insurance, HOA.`" />
                    <ToolNumber v-model="params.vacancy" label="Vacancy" suffix="% of rent" step="0.5" min="0" max="100" :hint="`Blank: ${percent(flotilla.own_vacancy ?? 0, 1)}, as recorded.`" />
                    <ToolNumber v-model="params.marginal_rate" label="Marginal tax rate" suffix="%" step="1" min="0" max="70" :hint="`Blank: your projected rate, ${percent(years[0].marginal_rate, 1)} in ${years[0].year}.`" />
                    <Field label="Rental losses" :hint="lossesHint[params.losses]">
                        <select v-model="params.losses">
                            <option value="active">Actively managed</option>
                            <option value="professional">Real estate professional</option>
                            <option value="passive">Passive investor</option>
                        </select>
                    </Field>
                    <ToolNumber v-model="params.roe_target" label="Equity should earn" suffix="% / yr" step="0.5" min="0" :hint="`Blank: your market return, ${percent(assumptions.roe_target)}.`" />
                </div>

                <p v-if="!flotilla.depreciation || !hasCash" class="mt-4 flex items-start gap-2 rounded-xl bg-fin-gold-100 px-4 py-3 text-xs text-fin-charcoal">
                    <IconAlertTriangle :size="14" class="mt-0.5 shrink-0 text-fin-gold-600" aria-hidden="true" />
                    <span>
                        <template v-if="!flotilla.is_rental">{{ flotilla.name }} has no rent, so nothing is depreciated or deducted.</template>
                        <template v-else-if="!flotilla.depreciation">No depreciation without a purchase price and date.</template>
                        <template v-if="!hasCash"> Cash flow rate and Total ROI need the cash put in.</template>
                        <Link :href="`/finance/flotillas/${flotilla.id}`" class="font-medium text-fin-green-600 hover:underline">Add how it was bought</Link>
                    </span>
                </p>
            </Card>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile
                    label="Cash flow a month" :value="moneySigned(summary.monthly_cash_flow)"
                    :hint="`${summary.first_year} · ${moneySigned(summary.monthly_after_tax)} with tax savings`"
                    :tone="summary.monthly_cash_flow >= 0 ? 'good' : 'bad'"
                />
                <StatTile
                    feature :label="hasCash ? `Total ROI in ${summary.first_year}` : `Net worth ROI in ${summary.first_year}`"
                    :value="percent(hasCash ? summary.first_total_roi : summary.first_net_worth_roi, 1)"
                    :hint="hasCash ? `${percent(summary.first_net_worth_roi, 1)} on the equity in it · ${percent(summary.first_cash_flow_rate, 1)} cash flow rate` : 'On the equity in it today'"
                />
                <StatTile
                    :label="`Net worth gained by ${last.year}`" :value="money(summary.totals.net_worth_gain)"
                    :hint="`${moneyShort(summary.totals.appreciation)} appreciation · ${moneyShort(summary.totals.principal)} paid down · ${moneyShort(summary.totals.cash_flow)} cash flow`"
                    tone="good"
                />
                <StatTile
                    :label="`Equity in ${last.year}`" :value="money(last.equity)"
                    :hint="`${percent(last.equity_percent, 1)} of ${money(last.value)} · ${money(flotilla.equity)} today`"
                />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-2">
                <Card title="Value, equity and what is owed" :subtitle="`Each year's end. ${dollarsNote}`">
                    <BalanceBarsChart :bars="valueBars" :lines="valueLines" :height="280" />
                </Card>
                <Card title="Where each year's gain comes from" :subtitle="`Cash flow, principal paid down, appreciation and tax, adding up to the net worth gained. ${dollarsNote}`">
                    <StackedBarsChart :points="gainPoints" :parts="gainParts" :total="{ label: 'Net worth gain', color: 'var(--color-fin-charcoal)' }" :height="280" />
                </Card>
            </div>

            <div class="grid items-start gap-5 2xl:grid-cols-[minmax(0,1fr)_20rem]">
                <Card title="Projection" flush class="min-w-0">
                    <template #subtitle>
                        {{ params.view === 'monthly' ? 'Month by month; tax is settled by the year, so a month shows a twelfth of its year\'s. Rates are a year\'s pace.' : 'Year by year.' }}
                        {{ dollarsNote }}
                    </template>
                    <template #actions>
                        <select v-if="params.view === 'monthly'" v-model="shownYear" class="!w-auto" aria-label="Which year's months">
                            <option v-for="year in years" :key="year.year" :value="year.year">{{ year.year }}</option>
                        </select>
                        <div class="flex gap-1.5" role="group" aria-label="Annual or monthly">
                            <button type="button" class="fin-pill" :aria-pressed="params.view === 'annual'" @click="params.view = 'annual'">Annual</button>
                            <button type="button" class="fin-pill" :aria-pressed="params.view === 'monthly'" @click="params.view = 'monthly'">Monthly</button>
                        </div>
                    </template>

                    <div class="max-h-[45rem] overflow-auto">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 z-10 bg-fin-cream-50">
                                <tr class="text-xs text-fin-grey-500">
                                    <th class="sticky left-0 z-20 bg-fin-cream-50 px-5 pt-2.5" />
                                    <th v-for="group in groups" :key="group.label" :colspan="group.columns.length" class="border-l border-fin-grey-200 px-3 pt-2.5 text-left font-semibold text-fin-charcoal">{{ group.label }}</th>
                                </tr>
                                <tr class="border-b border-fin-grey-200 text-right text-xs text-fin-grey-500">
                                    <th class="sticky left-0 z-20 bg-fin-cream-50 px-5 py-2 text-left font-medium">{{ params.view === 'monthly' ? 'Month' : 'Year' }}</th>
                                    <th v-for="column in columns" :key="column.key" :title="column.title" class="whitespace-nowrap px-3 py-2 font-medium" :class="column.first ? 'border-l border-fin-grey-200' : ''">{{ column.label }}</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr v-for="row in rows" :key="row.month ?? row.year" class="group border-b border-fin-grey-100 text-right last:border-0 hover:bg-fin-cream-50">
                                    <td class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2 text-left font-medium text-fin-black group-hover:bg-fin-cream-50">
                                        <button v-if="!row.month" type="button" class="hover:text-fin-green-600 hover:underline" :title="`${row.year} month by month`" @click="shownYear = row.year; params.view = 'monthly'">{{ labelOf(row) }}</button>
                                        <template v-else>{{ labelOf(row) }}</template>
                                        <span v-if="!row.month && row.months < 12" class="ml-1 text-xs font-normal text-fin-grey-500">{{ row.months }} mo</span>
                                    </td>
                                    <td
                                        v-for="column in columns" :key="column.key"
                                        class="whitespace-nowrap px-3 py-2" :class="[tone(cell(row, column), column), column.first ? 'border-l border-fin-grey-100' : '', column.strong ? 'font-medium' : '']"
                                    >
                                        {{ write(cell(row, column), column) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>

                <div class="flex flex-col gap-5">
                    <Card title="Milestones" subtitle="When each happens, as projected.">
                        <p v-if="!milestones.length" class="text-sm text-fin-grey-500">None inside the projection.</p>
                        <ol v-else class="flex flex-col gap-3">
                            <li v-for="milestone in milestones" :key="milestone.key" class="text-sm">
                                <p class="flex items-center justify-between gap-3">
                                    <span class="flex items-center gap-2 font-medium" :class="milestone.key === 'roe' ? 'text-fin-gold-600' : 'text-fin-black'">
                                        <IconFlag v-if="milestone.key === 'roe'" :size="14" aria-hidden="true" />
                                        <span v-else class="h-2 w-2 rounded-full bg-fin-gold-400" aria-hidden="true" />
                                        {{ milestone.label }}
                                    </span>
                                    <span class="tabular-nums text-fin-grey-500">{{ milestoneWhen(milestone.on) }}</span>
                                </p>
                                <p class="mt-0.5 text-xs text-fin-grey-500">{{ milestone.detail }}</p>
                            </li>
                        </ol>
                    </Card>

                    <Card title="What goes into it">
                        <dl class="flex flex-col gap-2 text-sm">
                            <div class="flex justify-between gap-3"><dt class="text-fin-grey-500">Value today</dt><dd class="tabular-nums text-fin-black">{{ money(flotilla.value) }}</dd></div>
                            <div v-for="loan in flotilla.loans" :key="loan.id" class="flex justify-between gap-3">
                                <dt class="text-fin-grey-500">{{ loan.name }}</dt>
                                <dd class="text-right tabular-nums text-fin-black">{{ money(loan.balance) }}<span class="block text-xs text-fin-grey-500">{{ percent(loan.rate, 3) }} · {{ money(loan.payment) }} a month</span></dd>
                            </div>
                            <div class="flex justify-between gap-3"><dt class="text-fin-grey-500">Rent today</dt><dd class="tabular-nums text-fin-black">{{ money(flotilla.monthly_rent) }} a month</dd></div>
                            <div class="flex justify-between gap-3"><dt class="text-fin-grey-500">Cash put in</dt><dd class="tabular-nums text-fin-black">{{ money(flotilla.cash_invested) }}</dd></div>
                            <div v-if="flotilla.depreciation" class="flex justify-between gap-3">
                                <dt class="text-fin-grey-500">Depreciation</dt>
                                <dd class="text-right tabular-nums text-fin-black">{{ money(flotilla.depreciation.yearly) }} a year<span class="block text-xs text-fin-grey-500">on {{ money(flotilla.depreciation.basis) }}, to {{ asDate(flotilla.depreciation.ends_on, { month: 'short', year: 'numeric' }) }}</span></dd>
                            </div>
                        </dl>

                        <ul class="mt-4 flex flex-col gap-1.5 border-t border-fin-grey-100 pt-4 text-xs text-fin-grey-500">
                            <li><span class="font-medium text-fin-charcoal">Net worth gain</span> is principal paid down + appreciation + cash flow + tax savings.</li>
                            <li><span class="font-medium text-fin-charcoal">Net worth ROI</span> is that gain on the equity in it at the start of the year: what your equity earns where it sits.</li>
                            <li><span class="font-medium text-fin-charcoal">Total ROI</span> is that gain on the cash put in; <span class="font-medium text-fin-charcoal">Cash flow rate</span> is the cash flow on it.</li>
                            <li>Tax savings are at your marginal rate: depreciation that shelters the rent or is deducted, losses deducted against other income or used later, less the tax the rent would owe.</li>
                        </ul>
                    </Card>
                </div>
            </div>
        </div>
    </FinShell>
</template>
