<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { IconHistory, IconPencil, IconPlugConnected, IconPlus } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import BankLinkMark from '../Components/BankLinkMark.vue';
import Card from '../Components/Card.vue';
import DonutChart from '../Components/DonutChart.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import FlotillaForm from '../Components/FlotillaForm.vue';
import HoldingForm from '../Components/HoldingForm.vue';
import StackedAreaChart from '../Components/StackedAreaChart.vue';
import { asDate, chartColors, money, moneyExact, moneySigned, number, partsBySize, percent, signTone } from '../lib/format';

const props = defineProps({
    assets: Array,
    liabilities: Array,
    // Each property with the loans against it, under one name. Their
    // holdings are in neither list above.
    flotillas: Array,
    // The names of the bank accounts connected to a holding, by its id; a
    // holding with none has no entry, and with none at all it is an empty array.
    bank_links: [Object, Array],
    totals: Object,
    // The totals of what the asset and liability tables list: a flotilla's
    // holdings are counted in `totals` but listed under Real Estate.
    listed: Object,
    // Net worth by kind of money: retirement, liquid, invested, equity, and
    // the unsecured debt that belongs to none of them.
    breakdown: Object,
    // Across every debt with a limit recorded, as { available, limit, used,
    // utilization }; null when none has one.
    credit: Object,
    // When balances were last updated; how the totals have moved since the
    // last update before this month (null with none); months of spending
    // the liquid money covers; the debts' payments as a share of income
    // before tax and after vacancy (null with none owed); and net worth's
    // monthly gain, put in (saved, debt paid down and left over) and grown.
    summary: Object,
    // Net worth and its parts by month: the last balance update in each of
    // the past three months, today, and three months projected.
    trend: Array,
});

// `adding` is the side a new holding starts on, or null when the form is shut.
const adding = ref(null);

// Whether the form to add a flotilla is open.
const launching = ref(false);

// The equity across every property, for the Real Estate card's subtitle.
const realEstateEquity = computed(() => props.flotillas.reduce((sum, flotilla) => sum + flotilla.equity, 0));

// The bank accounts connected to a property's asset or loans, which have no
// rows of their own here.
const flotillaLinks = (flotilla) => [flotilla.asset, ...flotilla.loans].flatMap((holding) => props.bank_links[holding?.id] ?? []);

// The holding being edited from its row, or null.
const editing = ref(null);

// What the holding being edited can be secured against: every other asset.
const securableAssets = computed(() => props.assets.filter((asset) => asset.id !== editing.value?.id));

// Groups held in place whatever their size: cash always leads, retirement
// always closes.
const FIRST_GROUPS = ['Cash'];
const LAST_GROUPS = ['Retirement'];

// The holding types in the order config lists them — retirement accounts
// before HSAs, checking before savings.
const page = usePage();
const typeOrder = computed(() => Object.keys(page.props.lists.holding_types));

/*
 * Within a group, like sits with like: every Roth IRA together, every HSA
 * together. Types go in config's order, so 401(k)s and IRAs come before the
 * HSAs rather than around them. Within one type, each kind ("Roth IRA",
 * "Traditional 401(k)") leads with its biggest account, and the sort is
 * stable, so the accounts in a kind stay largest first.
 */
const byType = (holdings) => {
    const kinds = [...new Set(holdings.map((holding) => holding.type_label))];
    const rank = (holding) => [typeOrder.value.indexOf(holding.type), kinds.indexOf(holding.type_label)];

    return [...holdings].sort((a, b) => {
        const [typeA, kindA] = rank(a);
        const [typeB, kindB] = rank(b);

        return typeA - typeB || kindA - kindB;
    });
};

/*
 * Holdings arrive largest-first; this buckets them under their group heading
 * ("Retirement", "Property"). Between the pinned groups above, the rest keep
 * the order each first appears in, so the one with the biggest holding leads.
 */
const grouped = (holdings) => {
    const groups = holdings.reduce((found, holding) => {
        (found[holding.group] ??= []).push(holding);

        return found;
    }, {});

    Object.keys(groups).forEach((group) => {
        groups[group] = byType(groups[group]);
    });

    const middle = Object.keys(groups).filter((group) => !FIRST_GROUPS.includes(group) && !LAST_GROUPS.includes(group));

    return Object.fromEntries([...FIRST_GROUPS, ...middle, ...LAST_GROUPS]
        .filter((group) => groups[group])
        .map((group) => [group, groups[group]]));
};

const sides = computed(() => [
    {
        key: 'asset',
        title: 'Assets',
        add: 'Asset',
        subtitle: money(props.listed.assets),
        groups: grouped(props.assets),
        rate: 'Growth',
        monthly: 'Adding',
        amount: 'Value',
        empty: 'No assets yet.',
    },
    {
        key: 'liability',
        title: 'Liabilities',
        add: 'Liability',
        // The credit left on cards with a limit, beside what is owed.
        subtitle: props.credit
            ? `${money(props.listed.liabilities)} · ${money(props.credit.available)} of ${money(props.credit.limit)} credit available`
            : money(props.listed.liabilities),
        groups: grouped(props.liabilities),
        rate: 'APR',
        monthly: 'Paying',
        amount: 'Owed',
        empty: 'No debts recorded.',
    },
]);

/*
 * The parts of net worth the ring splits it into, non-retirement shown as its
 * liquid and invested halves. A part at or below zero draws no arc; the
 * ring's total is these parts, which is net worth before unsecured debt.
 */
const parts = computed(() => [
    { key: 'retirement', label: 'Retirement', value: props.breakdown.retirement },
    { key: 'liquid', label: 'Non-retirement · liquid', value: props.breakdown.liquid },
    { key: 'invested', label: 'Non-retirement · invested', value: props.breakdown.invested },
    { key: 'equity', label: 'Equity', value: props.breakdown.equity },
]);

/*
 * The trend chart's areas, in the ring's colours: both rank the parts with
 * partsBySize, so a part with nothing in it today takes the next colour
 * along. Largest at the bottom.
 */
const trendParts = computed(() => partsBySize(parts.value).map((part, index) => ({ key: part.key, label: part.label, color: chartColors[index] })));

// Whether any past month has a balance update to chart.
const hasRecordedMonths = computed(() => props.trend.some((point) => point.kind === 'recorded'));

// The three totals in the equation, each with its change since the last
// update and the operator before it. A debt going down is the good news, so
// its colour is turned round.
const figures = computed(() => [
    { key: 'assets', label: 'Total assets', value: props.totals.assets, tone: signTone },
    { key: 'liabilities', label: 'Liabilities', value: props.totals.liabilities, tone: (change) => signTone(-change), operator: '−' },
    { key: 'net_worth', label: 'Net worth', value: props.totals.net_worth, tone: signTone, operator: '=', lead: true },
]);

const isEmpty = computed(() => !props.assets.length && !props.liabilities.length && !props.flotillas.length);
</script>

<template>
    <FinShell title="Fleet" subtitle="Everything you own and owe, each with its balance, rate and what goes in or out a month — the facts every other tool works from. Keep the balances current and the rest stays honest.">
        <template #actions>
            <Link href="/finance/fleet/history" class="fin-btn fin-btn-quiet"><IconHistory :size="16" /> Balance history</Link>
            <Link v-if="!usePage().props.auth.user?.is_guest" href="/finance/connections" class="fin-btn fin-btn-quiet"><IconPlugConnected :size="16" /> Bank connections</Link>
        </template>

        <EmptyState v-if="isEmpty" title="Nothing in the fleet yet" body="Start with whatever is easiest — a savings account is a name, a balance and a rate.">
            <button type="button" class="fin-btn fin-btn-primary" @click="adding = 'asset'"><IconPlus :size="16" /> Add an asset</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="adding = 'liability'"><IconPlus :size="16" /> Add a liability</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="launching = true"><IconPlus :size="16" /> Add real estate</button>
            <Link href="/finance" class="fin-btn fin-btn-quiet">Or load the sample from the overview</Link>
        </EmptyState>

        <div v-else class="flex flex-col gap-5">
            <Card>
                <div class="flex flex-col gap-8 xl:flex-row xl:items-center xl:gap-12">
                    <!-- The formula with its breakdown under it, and the timeline beside both. -->
                    <div class="flex shrink-0 flex-col gap-6">
                        <div class="flex flex-wrap items-start gap-x-5 gap-y-3 xl:flex-nowrap">
                            <template v-for="figure in figures" :key="figure.key">
                                <span v-if="figure.operator" class="pt-5 text-xl text-fin-grey-400" aria-hidden="true">{{ figure.operator }}</span>
                                <div>
                                    <p class="text-xs font-medium whitespace-nowrap text-fin-grey-500">{{ figure.label }}</p>
                                    <p class="mt-0.5 text-2xl font-semibold tracking-tight whitespace-nowrap" :class="figure.lead ? 'text-fin-green-600' : 'text-fin-black'">{{ money(figure.value) }}</p>
                                    <p v-if="summary.since" class="text-xs whitespace-nowrap" :class="summary.since[figure.key] ? figure.tone(summary.since[figure.key]) : 'text-fin-grey-500'">
                                        {{ moneySigned(summary.since[figure.key]) }} <span class="text-fin-grey-500">since {{ asDate(summary.since.taken_on, { month: 'short', day: 'numeric' }) }}</span>
                                    </p>
                                </div>
                            </template>
                        </div>

                        <div class="min-w-0">
                            <DonutChart compact :items="parts" :center-label="breakdown.unsecured_debt ? 'Before debt' : 'Net worth'" />
                            <p v-if="breakdown.unsecured_debt" class="mt-2 text-xs text-fin-grey-500">
                                Less {{ money(breakdown.unsecured_debt) }} of unsecured debt, which belongs to none of these.
                            </p>
                        </div>
                    </div>

                    <div class="min-w-0 flex-1">
                        <StackedAreaChart
                            :points="trend" :parts="trendParts" :height="200"
                            :total="{ key: 'net_worth', label: 'Net worth', color: 'var(--color-fin-black)' }"
                            :less="{ key: 'unsecured_debt', label: 'Unsecured debt' }"
                        />
                        <p class="mt-2 text-xs text-fin-grey-500">
                            <template v-if="!summary.updated_on">No balance updates recorded yet.</template>
                            <template v-else-if="!hasRecordedMonths">Balances last updated {{ asDate(summary.updated_on) }}; none in the past three months to look back on.</template>
                            <template v-else>Balances last updated {{ asDate(summary.updated_on) }}.</template>
                            <!-- At a Glance opens on this month, where the quick balance update lives. -->
                            <Link href="/finance/glance" class="font-medium text-fin-green-600 hover:underline">Update them on At a Glance</Link>
                        </p>
                    </div>
                </div>

                <dl class="mt-6 grid gap-x-8 gap-y-5 border-t border-fin-grey-100 pt-5 sm:grid-cols-2 xl:grid-cols-4">
                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">Cash runway</dt>
                        <dd class="mt-1 text-lg font-semibold tracking-tight text-fin-black">
                            {{ summary.runway.months === null ? '—' : `${number(summary.runway.months)} months` }}
                        </dd>
                        <dd class="mt-0.5 text-xs text-fin-grey-500">
                            <template v-if="summary.runway.months === null">No spending recorded to measure against</template>
                            <template v-else>{{ money(summary.runway.liquid) }} liquid against {{ money(summary.runway.expenses) }}/mo of spending</template>
                        </dd>
                    </div>

                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">Credit risk metrics</dt>
                        <template v-if="summary.debt || credit">
                            <dd class="mt-1 text-lg font-semibold tracking-tight text-fin-black">
                                {{ percent(summary.debt ? summary.debt.ratio : 0, 1) }} <abbr class="text-sm font-medium text-fin-grey-500 no-underline" title="Debt-to-income: monthly debt payments as a share of income before tax, less rent lost to vacancy">DTI</abbr>
                                <span class="font-normal text-fin-grey-400">/</span>
                                {{ percent(credit?.utilization, 1) }} <abbr class="text-sm font-medium text-fin-grey-500 no-underline" title="Credit utilization: what is owed on cards and credit lines as a share of their limits">CUR</abbr>
                            </dd>
                            <dd class="mt-0.5 text-xs text-fin-grey-500">
                                <template v-if="!summary.debt">No debt payments</template>
                                <template v-else-if="summary.debt.ratio === null">No income recorded</template>
                                <template v-else>{{ money(summary.debt.payments) }} of {{ money(summary.debt.income) }}/mo</template>
                                ·
                                <template v-if="credit">{{ money(credit.used) }} of {{ money(credit.limit) }} credit</template>
                                <template v-else>no credit limits</template>
                            </dd>
                        </template>
                        <dd v-else class="mt-1 text-lg font-semibold tracking-tight text-fin-green-600">Debt-free</dd>
                    </div>

                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">Added by you</dt>
                        <dd class="mt-1 text-lg font-semibold tracking-tight text-fin-black">{{ money(summary.momentum.controlled) }}<span class="text-sm font-medium text-fin-grey-500">/mo</span></dd>
                        <dd class="mt-0.5 text-xs text-fin-grey-500">{{ money(summary.momentum.contributed) }} saved + {{ money(summary.momentum.principal) }} of debt paid down {{ summary.momentum.left_over < 0 ? `− ${money(-summary.momentum.left_over)} short` : `+ ${money(summary.momentum.left_over)} left over` }} after tax</dd>
                    </div>

                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">Market growth</dt>
                        <dd class="mt-1 text-lg font-semibold tracking-tight text-fin-black">≈ {{ money(summary.momentum.growth) }}<span class="text-sm font-medium text-fin-grey-500">/mo</span></dd>
                        <dd class="mt-0.5 text-xs text-fin-grey-500">Each asset at its expected rate; market accounts at {{ percent(summary.momentum.market_rate, 1) }}</dd>
                    </div>
                </dl>
            </Card>

            <Card
                title="Real Estate" flush
                :subtitle="flotillas.length ? `${money(realEstateEquity)} of equity` : ''"
            >
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-primary" @click="launching = true"><IconPlus :size="16" /> Real estate</button>
                </template>

                <p v-if="!flotillas.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
                    No properties yet. Each one gathers the house, the loans against it, and what it earns and costs under one name.
                </p>

                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2 font-medium">Property</th>
                                <th class="px-3 py-2 text-right font-medium">Value</th>
                                <th class="px-3 py-2 text-right font-medium">Owed</th>
                                <th class="px-3 py-2 text-right font-medium">Equity</th>
                                <th class="px-3 py-2 text-right font-medium" title="A year's appreciation, principal paid down and cash flow after vacancy, before tax, as a share of the equity">Return on equity</th>
                                <th class="px-5 py-2 text-right font-medium">Cash flow / mo</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="flotilla in flotillas" :key="flotilla.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                                <td class="px-5 py-3">
                                    <Link :href="`/finance/flotillas/${flotilla.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flotilla.name }}</Link>
                                    <BankLinkMark :accounts="flotillaLinks(flotilla)" />
                                    <span class="block text-xs text-fin-grey-500">
                                        <template v-if="flotilla.loans.length">{{ flotilla.loans.map((loan) => loan.type_label).join(', ') }} at {{ flotilla.loans.map((loan) => percent(loan.expected_rate)).join(', ') }}</template>
                                        <template v-else>Owned outright</template>
                                        <template v-if="flotilla.monthly_income"> · {{ moneyExact(flotilla.monthly_income) }}/mo coming in</template>
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ money(flotilla.value) }}</td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ flotilla.owed ? money(flotilla.owed) : '—' }}</td>
                                <td class="px-3 py-3 text-right font-medium text-fin-black">{{ money(flotilla.equity) }}</td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ percent(flotilla.return_on_equity?.total, 1) }}</td>
                                <td class="px-5 py-3 text-right font-medium" :class="flotilla.cash_flow >= 0 ? 'text-fin-green-600' : 'text-fin-red-600'">{{ moneySigned(flotilla.cash_flow) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <div class="grid items-start gap-5 xl:grid-cols-2">
                <Card v-for="side in sides" :key="side.key" :title="side.title" :subtitle="side.subtitle" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-primary" @click="adding = side.key"><IconPlus :size="16" /> {{ side.add }}</button>
                    </template>

                    <p v-if="!Object.keys(side.groups).length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">{{ side.empty }}</p>

                    <table v-else class="w-full text-sm">
                        <template v-for="(holdings, group) in side.groups" :key="group">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2 font-medium">{{ group }}</th>
                                    <th class="px-3 py-2 text-right font-medium">{{ side.rate }}</th>
                                    <th class="px-3 py-2 text-right font-medium">{{ side.monthly }}</th>
                                    <th class="px-3 py-2 text-right font-medium">{{ side.amount }}</th>
                                    <th class="py-2 pr-3"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="holding in holdings" :key="holding.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                                    <td class="px-5 py-3">
                                        <Link :href="`/finance/fleet/${holding.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ holding.name }}</Link>
                                        <BankLinkMark :accounts="bank_links[holding.id]" />
                                        <span class="block text-xs text-fin-grey-500">
                                            {{ holding.type_label }}<template v-if="holding.institution"> · {{ holding.institution }}</template>
                                            <template v-if="holding.children_count"> · holds {{ holding.children_count }} {{ holding.children_count === 1 ? 'account' : 'accounts' }}</template>
                                            <template v-else-if="holding.positions_count"> · {{ holding.positions_count }} positions</template>
                                            <template v-if="holding.credit_limit !== null"> · {{ money(holding.available_credit) }} available</template>
                                        </span>
                                    </td>
                                    <td class="px-3 py-3 text-right text-fin-grey-600">
                                        {{ percent(holding.expected_rate) }}<sup v-if="holding.follows_market" class="ml-0.5 text-[10px] font-medium" title="Follows the market return">mkt</sup>
                                    </td>
                                    <td class="px-3 py-3 text-right text-fin-grey-600">{{ holding.payment ? moneyExact(holding.payment) : '—' }}</td>
                                    <td class="px-3 py-3 text-right font-medium text-fin-black">{{ money(holding.value) }}</td>
                                    <td class="py-3 pr-3 text-right">
                                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${holding.name}`" @click="editing = holding"><IconPencil :size="16" /></button>
                                    </td>
                                </tr>
                            </tbody>
                        </template>
                    </table>
                </Card>
            </div>
        </div>

        <FlotillaForm :open="launching" @close="launching = false" />
        <HoldingForm :open="adding !== null" :side="adding ?? 'asset'" :assets="assets" @close="adding = null" />
        <HoldingForm :open="editing !== null" :holding="editing" :assets="securableAssets" @close="editing = null" />
    </FinShell>
</template>
