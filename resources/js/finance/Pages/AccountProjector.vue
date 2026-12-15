<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { IconAlertTriangle, IconFileTypeCsv } from '@tabler/icons-vue';
import BalanceBarsChart from '../Components/BalanceBarsChart.vue';
import Card from '../Components/Card.vue';
import Field from '../Components/Field.vue';
import FinShell from '../Components/FinShell.vue';
import ProjectorTabs from '../Components/ProjectorTabs.vue';
import StatTile from '../Components/StatTile.vue';
import ToolNumber from '../Components/ToolNumber.vue';
import { useToolQuery } from '../composables/useToolQuery';
import { chartColors, money, moneyShort, percent } from '../lib/format';

/**
 * An account projector — IRAs, 401(k)s, 457(b)s or HSAs, whichever `tool`
 * says. Every figure comes from the server; the page only picks which
 * account, or all of them together, the chart and the table show.
 */
const props = defineProps({
    tool: Object,
    options: Object,
    horizon: Object,
    has_spouse: Boolean,
    outlooks: Array,
    accounts: Array,
    views: Object,
    lookaheads: Object,
    milestones: Object,
    inflation_rate: Number,
    rebalance_tolerance: Number,
    catch_up_age: Number,
    super_catch_up_ages: Array,
    latest_known_year: Number,
    tools: Array,
});

const params = useToolQuery(props.options);

// The checkbox edits a 0 / 1 query parameter, which is what the server reads.
const rebalance = computed({
    get: () => Number(params.rebalance) === 1,
    set: (checked) => { params.rebalance = checked ? 1 : 0; },
});

const inTodaysDollars = computed(() => props.options.dollars === 'today');

// Under family HSA coverage, one limit is the whole household's.
const isFamily = computed(() => props.options.coverage === 'family');

const catchUpText = computed(() => {
    const [from, to] = props.super_catch_up_ages ?? [];
    const larger = from ? `, and a larger one from ${from} to ${to}` : '';

    return `the catch-up applies from age ${props.catch_up_age}${larger}`;
});

// Which account the chart and table show: 'all', or one account's id.
const view = ref('all');

const rows = computed(() => props.views[view.value] ?? props.views.all);
const lookaheads = computed(() => props.lookaheads[view.value] ?? props.lookaheads.all);
const milestones = computed(() => props.milestones[view.value] ?? props.milestones.all);
const last = computed(() => rows.value[rows.value.length - 1]);
const first = computed(() => rows.value[0]);

const startingBalance = computed(() => (view.value === 'all'
    ? props.accounts.reduce((sum, account) => sum + account.balance, 0)
    : props.accounts.find((account) => account.id === view.value)?.balance ?? 0));

const growth = computed(() => rows.value.reduce((sum, row) => sum + row.gain, 0));
const hasOverLimit = computed(() => rows.value.some((row) => row.over_limit));

const points = (key) => rows.value.map((row) => ({ x: row.year, y: row[key] }));

const bars = computed(() => ({ label: 'Year-end balance', color: chartColors[0], points: points('balance') }));
const lines = computed(() => [
    { label: 'Cumulative contributions', color: chartColors[1], points: points('contributed') },
    { label: 'Gain that year', color: chartColors[2], points: points('gain') },
]);

// The year-by-year figures as a CSV, for the inputs the page was last
// worked out from. A plain download, not an Inertia visit.
const page = usePage();
const csvUrl = computed(() => {
    const query = page.url.split('?')[1];

    return `/finance/projectors/${props.tool.key}/export.csv${query ? `?${query}` : ''}`;
});

const views = computed(() => [{ key: 'all', label: `All ${props.tool.accounts}` }, ...props.accounts.map((account) => ({ key: account.id, label: account.name }))]);
</script>

<template>
    <FinShell :title="tool.title" :subtitle="`Your ${tool.accounts} grown forward on the contributions you choose, against what the IRS is projected to allow each year.`">
        <ProjectorTabs :current="tool.key" :tools="tools" />

        <div class="flex flex-col gap-5">
            <Card title="Contributions" :subtitle="`Each ${tool.account} from ${horizon.from} to ${horizon.to}. Limits start at the IRS's ${latest_known_year} figures and are projected from there; ${catchUpText}.`">
                <template #actions>
                    <Field v-if="options.coverage" label="Coverage" class="w-full sm:w-44">
                        <select v-model="params.coverage">
                            <option value="self">Self-only</option>
                            <option value="family">Family</option>
                        </select>
                    </Field>
                    <Field label="Outlook" class="w-full sm:w-80">
                        <select v-model="params.outlook">
                            <option :value="null">As entered</option>
                            <option v-for="outlook in outlooks" :key="outlook.id" :value="outlook.id">
                                {{ outlook.name }} ({{ percent(outlook.market_return_rate, 1) }} market, {{ percent(outlook.inflation_rate, 1) }} inflation)
                            </option>
                        </select>
                    </Field>
                </template>

                <div class="flex flex-col divide-y divide-fin-grey-100">
                    <div v-for="account in accounts" :key="account.id" class="grid items-start gap-4 py-4 first:pt-0 last:pb-0 lg:grid-cols-[14rem_1fr]">
                        <div>
                            <Link :href="`/finance/fleet/${account.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ account.name }}</Link>
                            <p class="text-xs text-fin-grey-500">{{ account.type_label }} · {{ money(account.balance) }} today</p>
                            <p class="mt-1 text-xs text-fin-grey-500">
                                Grows at {{ percent(account.rate) }}
                                <template v-if="account.rate !== account.own_rate">(its own is {{ percent(account.own_rate) }})</template>
                            </p>
                        </div>

                        <div class="grid items-start gap-3 sm:grid-cols-2 xl:grid-cols-5">
                            <Field label="Contribute">
                                <select v-model="params.accounts[account.id].mode">
                                    <option value="flat">A set amount</option>
                                    <option value="limit">A share of the limit</option>
                                </select>
                            </Field>

                            <template v-if="params.accounts[account.id].mode === 'flat'">
                                <ToolNumber v-model="params.accounts[account.id].amount" label="Each year" prefix="$" step="100" min="0" />
                                <ToolNumber v-model="params.accounts[account.id].increase" label="Rising by" suffix="% / yr" step="0.5" />
                            </template>
                            <ToolNumber v-else v-model="params.accounts[account.id].percent" label="Share of the limit" suffix="%" step="5" min="0" max="100" class="xl:col-span-2" />

                            <Field label="From" hint="Blank is this year.">
                                <input v-model="params.accounts[account.id].from" type="number" step="1" :min="horizon.from" :max="horizon.to" :placeholder="String(horizon.from)">
                            </Field>
                            <Field label="Until" hint="Blank never stops.">
                                <input v-model="params.accounts[account.id].to" type="number" step="1" :min="horizon.from" :max="horizon.to" placeholder="No end">
                            </Field>

                            <Field v-if="has_spouse" label="Whose" class="xl:col-start-1">
                                <select v-model="params.accounts[account.id].owner">
                                    <option value="self">Yours</option>
                                    <option value="spouse">Your spouse's</option>
                                </select>
                            </Field>
                        </div>
                    </div>
                </div>

                <div class="mt-5 flex flex-wrap items-start justify-between gap-x-8 gap-y-4 border-t border-fin-grey-100 pt-5">
                    <label class="flex min-w-64 flex-1 items-start gap-2 text-sm text-fin-charcoal">
                        <input v-model="rebalance" type="checkbox" class="mt-0.5">
                        <span>
                            Rebalance accounts with contributions first
                            <span class="block text-xs text-fin-grey-500">{{ isFamily ? 'The household\'s' : 'Each person\'s' }} contributions go to the smaller {{ tool.accounts }} until all are within {{ rebalance_tolerance }}% of each other, then split as set above.</span>
                        </span>
                    </label>
                    <div class="flex shrink-0 gap-1.5" role="group" aria-label="Dollars the projection is in">
                        <button
                            v-for="choice in [{ value: 'today', label: 'Today\'s dollars' }, { value: 'each_year', label: 'Each year\'s dollars' }]" :key="choice.value" type="button"
                            class="fin-pill" :aria-pressed="params.dollars === choice.value" @click="params.dollars = choice.value"
                        >
                            {{ choice.label }}
                        </button>
                    </div>
                </div>
            </Card>

            <div v-if="accounts.length > 1" class="flex flex-wrap items-center gap-1.5" role="group" :aria-label="`Which ${tool.account} to show`">
                <button
                    v-for="option in views" :key="option.key" type="button" class="fin-pill"
                    :aria-pressed="view === option.key" @click="view = option.key"
                >
                    {{ option.label }}
                </button>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile label="Today" :value="money(startingBalance)" :hint="`${money(first.contribution)} going in this year`" />
                <StatTile feature :label="`Balance in ${last.year}`" :value="money(last.balance)" :hint="`At age ${last.age}`" />
                <StatTile label="You put in" :value="money(last.contributed)" :hint="`From ${horizon.from} to ${horizon.to}`" />
                <StatTile label="Growth" :value="money(growth)" :hint="last.balance > 0 ? `${percent((growth / last.balance) * 100, 0)} of the final balance` : ''" tone="good" />
            </div>

            <Card title="Balance, contributions and gains" :subtitle="`The bars are each year-end balance; the lines show how much of it you put in, and what the year earned. In ${inTodaysDollars ? 'today\'s dollars' : 'the dollars of each year'}.`">
                <BalanceBarsChart :bars="bars" :lines="lines" :height="320" />
            </Card>

            <div class="grid items-start gap-5 2xl:grid-cols-[minmax(0,1100px)_minmax(18rem,1fr)]">
                <Card class="w-full max-w-[1100px]" title="Year by year" flush>
                    <template #actions>
                        <a :href="csvUrl" class="fin-btn fin-btn-quiet" download><IconFileTypeCsv :size="16" /> Export CSV</a>
                    </template>

                    <template #subtitle>
                        <template v-if="isFamily">The family limit is the household's, across all {{ tool.accounts }}, with a catch-up for each owner old enough.</template>
                        <template v-else>The limit is per person, across all of their {{ tool.accounts }}.</template>
                        <span v-if="hasOverLimit" class="inline-flex items-center gap-1 text-fin-red-600">
                            <IconAlertTriangle :size="12" aria-hidden="true" /> Marked years go over it.
                        </span>
                    </template>

                    <div class="max-h-[45rem] overflow-auto">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 z-10">
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-right text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 text-left font-medium">Year</th>
                                    <th class="px-3 py-2.5 text-left font-medium" :title="`The IRS's ${latest_known_year} limit + its projected increase + the catch-up from ${catch_up_age}`">
                                        Limit <span class="font-normal">[current + increase + catch-up]</span>
                                    </th>
                                    <th class="px-3 py-2.5 font-medium">Contribution</th>
                                    <th class="px-3 py-2.5 font-medium">Contributed so far</th>
                                    <th class="px-3 py-2.5 font-medium">Gain that year</th>
                                    <th class="px-5 py-2.5 font-medium">Year-end balance</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr v-for="row in rows" :key="row.year" class="border-b border-fin-grey-100 text-right last:border-0 hover:bg-fin-cream-50">
                                    <td class="px-5 py-2 text-left">
                                        <span class="font-medium text-fin-black">{{ row.year }}</span>
                                        <span class="ml-1.5 text-xs text-fin-grey-500">{{ row.age }}</span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-left">
                                        <span class="font-medium text-fin-charcoal">{{ money(row.limit.total) }}</span>
                                        <span class="ml-1 text-xs text-fin-grey-500">[{{ money(row.limit.current) }} + {{ money(row.limit.increase) }}<template v-if="row.limit.catch_up"> + {{ money(row.limit.catch_up) }}</template>]</span>
                                    </td>
                                    <td class="px-3 py-2" :class="row.over_limit ? 'font-medium text-fin-red-600' : 'text-fin-charcoal'">
                                        <span v-if="row.over_limit" class="inline-flex items-center gap-1" title="Over the limit">
                                            <IconAlertTriangle :size="12" aria-hidden="true" />
                                            <span class="sr-only">Over the limit:</span>
                                            {{ money(row.contribution) }}
                                            <span class="text-xs font-normal">({{ percent(row.limit_share, 1) }})</span>
                                        </span>
                                        <template v-else-if="row.contribution">
                                            {{ money(row.contribution) }}
                                            <span class="text-xs text-fin-grey-500">({{ percent(row.limit_share, 1) }})</span>
                                        </template>
                                        <template v-else>—</template>
                                    </td>
                                    <td class="px-3 py-2 text-fin-grey-600">{{ money(row.contributed) }}</td>
                                    <td class="px-3 py-2" :class="row.gain < 0 ? 'text-fin-red-600' : 'text-fin-green-600'">{{ money(row.gain) }}</td>
                                    <td class="px-5 py-2 font-medium text-fin-black">{{ money(row.balance) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>

                <div class="flex flex-col gap-5">
                    <Card title="10-year lookaheads" :subtitle="`Every ten years from ${horizon.from}: the balance, what you put in, and what it earned.`">
                        <p v-if="!lookaheads.length" class="text-sm text-fin-grey-500">The plan ends inside ten years.</p>
                        <ol v-else class="flex flex-col divide-y divide-fin-grey-100">
                            <li v-for="lookahead in lookaheads" :key="lookahead.year" class="py-3 first:pt-0 last:pb-0">
                                <p class="flex items-baseline justify-between gap-3">
                                    <span class="font-medium text-fin-black">{{ lookahead.year }} <span class="text-xs font-normal text-fin-grey-500">age {{ lookahead.age }}</span></span>
                                    <span class="font-semibold tabular-nums text-fin-black">{{ money(lookahead.balance) }}</span>
                                </p>
                                <p class="mt-0.5 flex justify-between gap-3 text-xs tabular-nums text-fin-grey-500">
                                    <span>{{ money(lookahead.contributed) }} put in</span>
                                    <span :class="lookahead.gains < 0 ? 'text-fin-red-600' : 'text-fin-green-600'">{{ money(lookahead.gains) }} gained</span>
                                </p>
                            </li>
                        </ol>
                    </Card>

                    <Card title="Milestones" subtitle="When the balance first reaches each.">
                        <p v-if="!milestones.length" class="text-sm text-fin-grey-500">None inside the plan.</p>
                        <ol v-else class="flex flex-col gap-3">
                            <li v-for="milestone in milestones" :key="milestone.amount" class="flex items-center justify-between gap-3 text-sm">
                                <span class="flex items-center gap-2.5">
                                    <span class="h-2 w-2 rounded-full bg-fin-gold-400" aria-hidden="true" />
                                    <span class="font-medium text-fin-black">{{ moneyShort(milestone.amount) }}</span>
                                </span>
                                <span class="tabular-nums text-fin-grey-500">{{ milestone.year }} · age {{ milestone.age }}</span>
                            </li>
                        </ol>
                    </Card>
                </div>
            </div>
        </div>
    </FinShell>
</template>
