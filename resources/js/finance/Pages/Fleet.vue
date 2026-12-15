<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { IconPencil, IconPlus, IconRefresh } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import BalanceUpdateForm from '../Components/BalanceUpdateForm.vue';
import Card from '../Components/Card.vue';
import DonutChart from '../Components/DonutChart.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import FlotillaForm from '../Components/FlotillaForm.vue';
import HoldingForm from '../Components/HoldingForm.vue';
import { money, moneyExact, moneySigned, percent } from '../lib/format';

const props = defineProps({
    assets: Array,
    liabilities: Array,
    // Each property with the loans against it, under one name. Their
    // holdings are in neither list above.
    flotillas: Array,
    totals: Object,
    // Net worth by kind of money: retirement, liquid, invested, equity, and
    // the unsecured debt that belongs to none of them.
    breakdown: Object,
    // Across every debt with a limit recorded, as { available, limit }; null
    // when none has one.
    credit: Object,
    // The accounts inside each compound holding, by its id.
    accounts_inside: [Object, Array],
});

// `adding` is the side a new holding starts on, or null when the form is shut.
const adding = ref(null);

// Whether the quick balance update stands in for the two lists.
const updatingBalances = ref(false);

// Whether the form to add a flotilla is open.
const launching = ref(false);

// What a flotilla clears a month once its loans are paid.
const cashflowOf = (flotilla) => flotilla.monthly_net - flotilla.loan_payments;

/*
 * The quick balance update covers every holding, a flotilla's included: its
 * property and its loans join each side under the flotillas' own heading.
 */
const balanceSides = computed(() => sides.value.map((side) => {
    const members = props.flotillas.flatMap((flotilla) => (side.key === 'asset' ? [flotilla.asset].filter(Boolean) : flotilla.loans));

    return members.length ? { ...side, groups: { ...side.groups, 'Real Estate': members } } : side;
}));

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
const typeOrder = computed(() => Object.keys(usePage().props.lists.holding_types));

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
    { key: 'asset', title: 'Assets', add: 'Asset', total: props.totals.assets, groups: grouped(props.assets), rate: 'Growth', monthly: 'Adding', empty: 'No assets yet.' },
    {
        key: 'liability',
        title: 'Liabilities',
        add: 'Liability',
        total: props.totals.liabilities,
        // The credit left on cards with a limit, beside what is owed.
        note: props.credit ? `${money(props.credit.available)} of ${money(props.credit.limit)} credit available` : null,
        groups: grouped(props.liabilities),
        rate: 'APR',
        monthly: 'Paying',
        empty: 'No debts recorded.',
    },
]);

/*
 * The parts of net worth the ring splits it into, non-retirement shown as its
 * liquid and invested halves. A part at or below zero draws no arc; the
 * ring's total is these parts, which is net worth before unsecured debt.
 */
const parts = computed(() => [
    { label: 'Retirement', value: props.breakdown.retirement },
    { label: 'Non-retirement · liquid', value: props.breakdown.liquid },
    { label: 'Non-retirement · invested', value: props.breakdown.invested },
    { label: 'Equity', value: props.breakdown.equity },
]);

const isEmpty = computed(() => !props.assets.length && !props.liabilities.length && !props.flotillas.length);
</script>

<template>
    <FinShell title="Fleet">
        <EmptyState v-if="isEmpty" title="Nothing in the fleet yet" body="Start with whatever is easiest — a savings account is a name, a balance and a rate.">
            <button type="button" class="fin-btn fin-btn-primary" @click="adding = 'asset'"><IconPlus :size="16" /> Add an asset</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="adding = 'liability'"><IconPlus :size="16" /> Add a liability</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="launching = true"><IconPlus :size="16" /> Add real estate</button>
            <Link href="/finance" class="fin-btn fin-btn-quiet">Or load the sample from the overview</Link>
        </EmptyState>

        <div v-else class="flex flex-col gap-5">
            <Card>
                <div class="flex flex-col gap-6 lg:flex-row lg:items-center lg:gap-20">
                    <div class="flex shrink-0 flex-wrap items-end gap-x-5 gap-y-3">
                        <div>
                            <p class="text-xs font-medium text-fin-grey-500">Total assets</p>
                            <p class="mt-1 text-2xl font-semibold tracking-tight text-fin-black">{{ money(totals.assets) }}</p>
                        </div>
                        <span class="pb-1 text-xl text-fin-grey-400" aria-hidden="true">−</span>
                        <div>
                            <p class="text-xs font-medium text-fin-grey-500">Liabilities</p>
                            <p class="mt-1 text-2xl font-semibold tracking-tight text-fin-black">{{ money(totals.liabilities) }}</p>
                        </div>
                        <span class="pb-1 text-xl text-fin-grey-400" aria-hidden="true">=</span>
                        <div>
                            <p class="text-xs font-medium text-fin-grey-500">Net worth</p>
                            <p class="mt-1 text-2xl font-semibold tracking-tight text-fin-green-600">{{ money(totals.net_worth) }}</p>
                        </div>
                    </div>

                    <div class="w-full min-w-0 max-w-[500px]">
                        <DonutChart :items="parts" :center-label="breakdown.unsecured_debt ? 'Before debt' : 'Net worth'" />
                        <p v-if="breakdown.unsecured_debt" class="mt-2 text-xs text-fin-grey-500">
                            Less {{ money(breakdown.unsecured_debt) }} of unsecured debt, which belongs to none of these.
                        </p>
                    </div>

                    <button v-if="!updatingBalances" type="button" class="fin-btn fin-btn-primary shrink-0 self-start lg:ml-auto" @click="updatingBalances = true">
                        <IconRefresh :size="16" /> Quick balance update
                    </button>
                </div>
            </Card>

            <Card
                v-if="!updatingBalances" title="Real Estate" flush
                :subtitle="flotillas.length ? `${money(flotillas.reduce((sum, flotilla) => sum + flotilla.equity, 0))} of equity` : ''"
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
                                <th class="px-5 py-2 text-right font-medium">Cash flow / mo</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="flotilla in flotillas" :key="flotilla.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                                <td class="px-5 py-3">
                                    <Link :href="`/finance/flotillas/${flotilla.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flotilla.name }}</Link>
                                    <span class="block text-xs text-fin-grey-500">
                                        <template v-if="flotilla.loans.length">{{ flotilla.loans.map((loan) => loan.type_label).join(', ') }} at {{ flotilla.loans.map((loan) => percent(loan.expected_rate)).join(', ') }}</template>
                                        <template v-else>Owned outright</template>
                                        <template v-if="flotilla.monthly_income"> · {{ moneyExact(flotilla.monthly_income) }}/mo coming in</template>
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ money(flotilla.value) }}</td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ flotilla.owed ? money(flotilla.owed) : '—' }}</td>
                                <td class="px-3 py-3 text-right font-medium text-fin-black">{{ money(flotilla.equity) }}</td>
                                <td class="px-5 py-3 text-right font-medium" :class="cashflowOf(flotilla) >= 0 ? 'text-fin-green-600' : 'text-fin-red-600'">{{ moneySigned(cashflowOf(flotilla)) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <BalanceUpdateForm v-if="updatingBalances" :sides="balanceSides" :accounts-inside="accounts_inside" @close="updatingBalances = false" />

            <div v-else class="grid items-start gap-5 xl:grid-cols-2">
                <Card v-for="side in sides" :key="side.key" :title="side.title" :subtitle="side.note ? `${money(side.total)} · ${side.note}` : money(side.total)" flush>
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
                                    <th class="px-3 py-2 text-right font-medium">{{ side.key === 'asset' ? 'Value' : 'Owed' }}</th>
                                    <th class="py-2 pr-3"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="holding in holdings" :key="holding.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                                    <td class="px-5 py-3">
                                        <Link :href="`/finance/fleet/${holding.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ holding.name }}</Link>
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
                                    <td class="px-3 py-3 text-right text-fin-grey-600">{{ holding.contribution ? moneyExact(holding.contribution) : '—' }}</td>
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
