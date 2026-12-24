<script setup>
import { Deferred, Link, router } from '@inertiajs/vue3';
import { IconCopy, IconFlag, IconFlagFilled, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed } from 'vue';
import Card from '../Components/Card.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import LineChart from '../Components/LineChart.vue';
import OperationPlanForm from '../Components/OperationPlanForm.vue';
import PlanMarketsCard from '../Components/PlanMarketsCard.vue';
import PlanTrackCard from '../Components/PlanTrackCard.vue';
import PlanTarget from '../Components/PlanTarget.vue';
import SavingsStrategyList from '../Components/SavingsStrategyList.vue';
import ScenarioGrid from '../Components/ScenarioGrid.vue';
import StrategyPicker from '../Components/StrategyPicker.vue';
import UnknownRothNotice from '../Components/UnknownRothNotice.vue';
import { age, useStrategyBoard } from '../composables/useStrategyBoard';
import { reachesPenaltyFree, takenEarly } from '../lib/bridge';
import { chartColors, colorOf, money, moneyBrief, moneyBriefSigned, moneySigned } from '../lib/format';
import { oddsTone } from '../lib/odds';

/**
 * Operation Plans: whole plans, each an outlook, a retirement age and a
 * strategy of each kind run against the same money, set side by side.
 *
 * Nothing here calculates. Each plan arrives with its years and its summary
 * already worked out (OperationPlanBoard), in today's dollars.
 */
const props = defineProps({
    profile: Object,
    has_traditional: Boolean,
    // Names of Roth accounts whose contributions are not recorded.
    unknown_roth: Array,
    // { count, yearly }: expenses that never rise, whatever prices do.
    flat_expenses: Object,
    max: Number,
    outlooks: Array,
    social_security_strategies: Array,
    withdrawal_strategies: Array,
    conversion_strategies: Array,
    // Each with its steps, the plans using it and any limit it goes over.
    savings_strategies: Array,
    max_savings_strategies: Number,
    // { id, name, description, is_partial }: from the Real Estate Strategizer.
    real_estate_strategies: Array,
    // { id, name, own, employer, is_taxable }: what a step can pay into.
    accounts: Array,
    // Employer money that names no account, so no plan counts it.
    unlinked_benefits: Array,
    // Each with its rows and summary, and `without`: its summary with none of
    // its scenarios, or null if it has none that count.
    plans: Array,
    scenarios: Array,
    scenario_kinds: Object,
    max_scenarios: Number,
    // { id, name }: the expenses a scenario can end, and the pay it can stop.
    expenses: Array,
    pay: Array,
    // { id, name, cost, is_rented }: what can be sold or rented out.
    properties: Array,
    // By plan id, { age, status, lacks_premium, bridge, odds }. Deferred: undefined until it arrives.
    earliest_retirements: Object,
    // By plan id: how each does across many markets. Deferred too, on its own request.
    markets: Object,
    // The plan being followed and how it is going, or null.
    following: Object,
});

const { form, build, edit, selectedId, selected, lines } = useStrategyBoard(() => props.plans);

const isFull = computed(() => props.plans.length >= props.max);

const duplicate = (plan) => router.post(`/finance/plans/${plan.id}/duplicate`, {}, { preserveScroll: true });

const remove = (plan) => {
    if (window.confirm(`Remove ${plan.name}? Its strategies are kept.`)) {
        router.delete(`/finance/plans/${plan.id}`, { preserveScroll: true });
    }
};

const isFollowed = (plan) => props.following?.plan_id === plan.id;

// One is followed at a time, so following another gives up the first's record.
const follow = (plan) => {
    if (props.following && !window.confirm(`Follow ${plan.name} from today${isFollowed(plan) ? ' afresh' : ` instead of ${props.following.name}`}? What was expected before is replaced; your balances are kept.`)) return;

    router.put(`/finance/plans/${plan.id}/follow`, {}, { preserveScroll: true });
};

const nameIn = (list, id) => list.find((item) => item.id === id)?.name;

// What a plan is made of, a line to a setting; what is as entered goes unsaid.
const madeOf = (plan) => [
    nameIn(props.outlooks, plan.outlook_id) ?? 'As entered',
    `Retires at ${plan.assumptions.retirement_age}`,
    nameIn(props.savings_strategies, plan.savings_strategy_id),
    plan.purchases && `Buys rentals: ${nameIn(props.real_estate_strategies, plan.real_estate_strategy_id)}`,
    nameIn(props.social_security_strategies, plan.social_security_strategy_id),
    nameIn(props.withdrawal_strategies, plan.withdrawal_strategy_id),
    nameIn(props.conversion_strategies, plan.conversion_strategy_id),
].filter(Boolean);

/*
 * The comparison, a row to a figure. `best` names which end of the row is the
 * one to want, and marks whichever plans reach it. Tax has none: a plan that
 * earns more pays more of it.
 */
// Only worth a row where some plan changes it.
const changesSaving = computed(() => props.plans.some((plan) => plan.savings_strategy_id));

// What each plan's scenarios sell or rent out, and what that leaves.
const propertyLines = computed(() => props.plans.flatMap((plan) => plan.properties.map((event, index) => ({
    key: `${plan.id}-${index}`,
    plan: plan.name,
    text: event.kind === 'sell'
        ? `${event.name} sells in ${event.year} for ${money(event.price)}, less ${money(event.selling_costs)} to sell it and ${money(event.owed)} owed: ${event.left < 0 ? `${money(-event.left)} short` : `${money(event.left)} left`} before tax. ${event.taxed ? `${money(event.taxed)} of it is taxed as gain.` : 'No gain is taxed.'}`
        : `${event.name} is rented out from ${event.year}: ${money(event.rent)} a month after vacancy, less ${money(event.costs)} of costs and loan payments, ${event.left < 0 ? `loses ${money(-event.left)}` : `leaves ${money(event.left)}`} before tax.`,
}))));

const buysRentals = computed(() => props.plans.some((plan) => plan.purchases));

// What each plan that buys does, or why it cannot.
const purchases = computed(() => props.plans.filter((plan) => plan.purchases).map((plan) => {
    const { years, refused_in: refusedIn, first_needs: needs, monthly_today: monthly } = plan.purchases;
    const refused = refusedIn ? ` From ${refusedIn} a lender would turn it down: the rent does not cover enough of the payment.` : '';

    const losing = monthly < 0;
    const each = `Bought today, one would ${losing ? 'lose' : 'leave'} ${money(Math.abs(monthly))} a month after its costs and loan.`;

    if (!years.length) {
        const why = needs === null ? 'It is retired already, and a plan buys only until then.' : `Its taxable savings never reach the ${money(needs)} a first purchase takes, reserve included.`;

        return { id: plan.id, name: plan.name, text: `Buys nothing. ${refused ? '' : why}${refused}`, each, losing };
    }

    const counts = years.reduce((all, year) => ({ ...all, [year]: (all[year] ?? 0) + 1 }), {});

    return { id: plan.id, name: plan.name, text: `Buys in ${Object.entries(counts).map(([year, count]) => (count > 1 ? `${year} (${count})` : year)).join(', ')}.${refused}`, each, losing };
}));

const hasHealth = computed(() => props.plans.some((plan) => plan.summary.health > 0));

// Plans retiring before Medicare that say nothing of health insurance.
const uninsured = computed(() => props.plans.filter((plan) => plan.needs_premium).map((plan) => plan.name));

const hasPenalties = computed(() => props.plans.some((plan) => plan.summary.penalties > 0));

const figures = computed(() => [
    { key: 'yearly_spending', label: 'To spend, an average retired year', best: 'high', retiredOnly: true },
    { key: 'leanest_year', label: 'To spend, the leanest retired year', best: 'high' },
    { key: 'tax_and_irmaa', label: 'Tax and Medicare surcharges, lifetime' },
    ...(hasPenalties.value ? [{ key: 'penalties', label: 'Of that, early-withdrawal penalties' }] : []),
    ...(hasHealth.value ? [{ key: 'health', label: 'Health insurance until 65' }] : []),
    ...(changesSaving.value ? [{ key: 'paid_in', label: 'You pay into accounts, until retirement' }] : []),
    ...(changesSaving.value && props.plans.some((plan) => plan.summary.employer_paid_in > 0) ? [{ key: 'employer_paid_in', label: 'Your employer adds' }] : []),
    ...(buysRentals.value ? [
        { key: 'bought', label: 'Rentals bought', isCount: true },
        { key: 'rent_at_retirement', label: 'Left from their rent, first retired year' },
    ] : []),
    { key: 'net_worth_at_retirement', label: 'Net worth at retirement' },
    { key: 'net_worth_at_end', label: 'Net worth at the end', best: 'high' },
    { key: 'heirs_keep', label: 'What heirs keep', best: 'high', strong: true },
]);

// Whether every plan retires at the same age. If not, their average retired
// years are of different years, and the dearer is not the better.
const isSameRetirement = computed(() => new Set(props.plans.map((plan) => plan.assumptions.retirement_age)).size === 1);

const bestOf = (figure) => {
    if (!figure.best || props.plans.length < 2) return null;
    if (figure.retiredOnly && !isSameRetirement.value) return null;

    return Math.max(...props.plans.map((plan) => plan.summary[figure.key] ?? -Infinity));
};

// Within a couple of dollars is a tie: each figure is rounded on its own.
const isBest = (plan, figure) => {
    const best = bestOf(figure);

    return best !== null && plan.summary[figure.key] !== null && plan.summary[figure.key] >= best - 2;
};

const columnOf = (key) => selected.value.rows.map((row) => ({ x: row.age, y: row[key] }));

const parts = computed(() => (selected.value ? [
    { label: 'Net worth', color: chartColors[0], points: columnOf('net_worth') },
    { label: 'Accounts and cash', color: chartColors[1], points: columnOf('money') },
    { label: 'Property and other assets', color: chartColors[2], dashed: true, points: columnOf('property') },
    { label: 'Debts', color: chartColors[3], dashed: true, points: columnOf('debts') },
] : []));

// What a plan's scenarios change by its end, or null with none switched on.
const scenarioEffect = (plan) => (plan.without ? plan.summary.net_worth_at_end - plan.without.net_worth_at_end : null);
const hasScenarios = computed(() => props.plans.some((plan) => plan.without));

const lasts = ({ short_at_age: short, recovers }) => {
    if (!short) return `To ${props.profile.life_expectancy}`;

    return recovers ? `Short at ${short}, then recovers` : `Runs out at ${short}`;
};

// The youngest age each plan could retire at, and the line under it.
const earliest = (plan) => {
    const found = props.earliest_retirements?.[plan.id];

    if (!found) return { text: '—' };
    if (found.status === 'retired') return { text: '—', note: 'Retired already' };
    if (found.status === 'never') return { text: 'None', note: 'Runs out at any age' };
    if (found.status === 'share') return { text: '—', note: 'Spends a share of what is left, so it never runs out' };

    const gap = plan.assumptions.retirement_age - found.age;
    const years = `${Math.abs(gap)} ${Math.abs(gap) === 1 ? 'year' : 'years'}`;
    const against = gap === 0 ? 'As planned' : `${years} ${gap > 0 ? 'before' : 'after'} the plan`;

    return {
        text: found.status === 'now' ? `${found.age}, now` : found.age,
        note: found.lacks_premium ? `${against}, with no health insurance counted` : against,
        early: takenEarly(found.bridge),
        odds: found.odds?.success_rate,
    };
};

// Whether what can be reached without a penalty lasts until 59½. Only plans
// that retire before then have anything to say.
const hasBridge = computed(() => props.plans.some((plan) => plan.summary.bridge));

const bridge = ({ bridge: found }) => {
    if (!found) return { text: '—', note: 'Retires after 59½' };

    const opens = `Retires with ${money(found.opens_with)} of it`;

    return reachesPenaltyFree(found)
        ? { text: 'Yes', note: opens }
        : { text: `Gone at ${found.gone_at_age}`, note: [opens, takenEarly(found)].filter(Boolean).join('; '), isShort: true };
};

const passive = ({ passive_age: from, passive_year: year, passive_holds: holds, passive_share: share }) => ({
    text: from ? `At ${from} (${year})` : 'Never',
    note: from ? (holds ? '' : 'Not every year after') : share === null ? '' : `${share}% of the first retired year`,
});

const costsMore = computed(() => selected.value?.rows.some((row) => row.scenarios));

const converts = computed(() => selected.value?.rows.some((row) => row.conversion > 0));
</script>

<template>
    <FinShell title="Operation Plans" subtitle="Whole plans side by side: an outlook, when you retire, and a strategy of each kind, all run on the same money.">
        <template #actions>
            <button type="button" class="fin-btn fin-btn-primary" :disabled="isFull" :title="isFull ? `${max} plans is as many as can be compared` : undefined" @click="build"><IconPlus :size="16" /> Plan</button>
        </template>

        <div class="flex flex-col gap-5">
            <p v-if="!profile.has_birth_date" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
                Your profile has no birth date, so every plan assumes you are 40. Set it in Profile &amp; settings for ages that mean something.
            </p>

            <p v-if="flat_expenses.count && plans.length" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
                As entered, {{ flat_expenses.count === 1 ? 'one expense never rises' : `${flat_expenses.count} expenses never rise` }} ({{ money(flat_expenses.yearly) }} a year), so {{ flat_expenses.count === 1 ? 'it shrinks' : 'they shrink' }} against prices and plans look better than they should, the earliest age to retire above all.
                Set {{ flat_expenses.count === 1 ? 'it' : 'any that will rise' }} to follow inflation on <Link href="/finance/cashflow" class="underline">Income &amp; expenses</Link>.
            </p>

            <p v-if="uninsured.length" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
                No health insurance is counted between retiring and Medicare at 65 in: {{ uninsured.join(', ') }}. Edit {{ uninsured.length === 1 ? 'the plan' : 'each plan' }} to add a premium, or 0 if you are covered another way.
            </p>

            <UnknownRothNotice :accounts="unknown_roth" :runs="plans" />

            <EmptyState v-if="!plans.length" title="No plans yet" body="Start with your plan as it stands, then copy it and change one thing: retire earlier, claim later, or run it on a gloomier outlook.">
                <button type="button" class="fin-btn fin-btn-primary" @click="build"><IconPlus :size="16" /> Build a plan</button>
            </EmptyState>

            <PlanTrackCard v-if="following" :following="following" />

            <template v-if="plans.length">
                <Card title="Side by side" subtitle="In today's dollars. A green figure is the best in its row." flush>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left align-top text-xs text-fin-grey-500">
                                    <th class="sticky left-0 bg-fin-cream-50 px-5 py-2.5 font-medium">&nbsp;</th>
                                    <th v-for="(plan, index) in plans" :key="plan.id" class="min-w-44 px-3 py-2.5 text-right font-normal">
                                        <span class="flex items-center justify-end gap-1.5 text-sm font-semibold text-fin-black">
                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(index) }" aria-hidden="true" />
                                            {{ plan.name }}
                                        </span>
                                        <span v-for="line in madeOf(plan)" :key="line" class="mt-0.5 block">{{ line }}</span>
                                        <span v-if="isFollowed(plan)" class="mt-0.5 block font-medium text-fin-green-600">Following</span>
                                        <span class="mt-1 flex justify-end">
                                            <button type="button" class="fin-icon-btn" :aria-label="isFollowed(plan) ? `Follow ${plan.name} afresh` : `Follow ${plan.name}`" :title="isFollowed(plan) ? 'Following: start over from today' : 'Follow this plan: compare your balances with it each month'" @click="follow(plan)"><component :is="isFollowed(plan) ? IconFlagFilled : IconFlag" :size="15" /></button>
                                            <button type="button" class="fin-icon-btn" :aria-label="`Edit ${plan.name}`" @click="edit(plan)"><IconPencil :size="15" /></button>
                                            <button type="button" class="fin-icon-btn" :aria-label="`Copy ${plan.name}`" :disabled="isFull" @click="duplicate(plan)"><IconCopy :size="15" /></button>
                                            <button type="button" class="fin-icon-btn" :aria-label="`Remove ${plan.name}`" @click="remove(plan)"><IconTrash :size="15" /></button>
                                        </span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="border-b border-fin-grey-100 bg-fin-cream-50/60">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-semibold text-fin-black">Money lasts</th>
                                    <td v-for="plan in plans" :key="plan.id" class="whitespace-nowrap px-3 py-2.5 text-right font-semibold" :class="plan.summary.short_at_age ? 'text-fin-red-600' : 'text-fin-green-600'">
                                        {{ lasts(plan.summary) }}
                                        <span v-if="plan.without && lasts(plan.without) !== lasts(plan.summary)" class="block text-xs font-normal text-fin-grey-500">{{ lasts(plan.without) }} without scenarios</span>
                                        <Deferred data="markets">
                                            <template #fallback><span class="ml-auto mt-1 block h-3.5 w-28 animate-pulse rounded bg-fin-cream-200"><span class="sr-only">Working out how often</span></span></template>
                                            <span v-if="markets?.[plan.id] && !markets[plan.id].spends_share" class="block text-xs font-normal" :class="oddsTone(markets[plan.id].success_rate)">In {{ markets[plan.id].success_rate }}% of markets</span>
                                        </Deferred>
                                    </td>
                                </tr>
                                <tr class="border-b border-fin-grey-100">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal" title="In a steady market: retire a year sooner and the money runs out">Earliest you could retire</th>
                                    <td v-for="plan in plans" :key="plan.id" class="px-3 py-2.5 text-right text-fin-black">
                                        <Deferred data="earliest_retirements">
                                            <template #fallback>
                                                <span class="ml-auto block h-5 w-12 animate-pulse rounded bg-fin-cream-200"><span class="sr-only">Working it out</span></span>
                                            </template>
                                            {{ earliest(plan).text }}
                                            <span v-if="earliest(plan).note" class="block text-xs text-fin-grey-500">{{ earliest(plan).note }}</span>
                                            <span v-if="earliest(plan).odds !== undefined" class="block text-xs" :class="oddsTone(earliest(plan).odds)">Lasts in {{ earliest(plan).odds }}% of markets</span>
                                            <span v-if="earliest(plan).early" class="block text-xs text-fin-grey-500">{{ earliest(plan).early }}</span>
                                        </Deferred>
                                    </td>
                                </tr>
                                <tr v-if="hasBridge" class="border-b border-fin-grey-100">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal" title="Taxable savings, what you paid into a Roth, and work plans open to you by then">Penalty-free money lasts to 59½</th>
                                    <td v-for="plan in plans" :key="plan.id" class="px-3 py-2.5 text-right" :class="bridge(plan.summary).isShort ? 'text-fin-red-600' : 'text-fin-black'">
                                        {{ bridge(plan.summary).text }}
                                        <span class="block text-xs text-fin-grey-500">{{ bridge(plan.summary).note }}</span>
                                    </td>
                                </tr>
                                <tr class="border-b border-fin-grey-100">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal" title="Rent after costs and loans, with interest and dividends from taxable savings, before tax">Passive income covers living</th>
                                    <td v-for="plan in plans" :key="plan.id" class="px-3 py-2.5 text-right text-fin-black">
                                        {{ passive(plan.summary).text }}
                                        <span v-if="passive(plan.summary).note" class="block text-xs text-fin-grey-500">{{ passive(plan.summary).note }}</span>
                                    </td>
                                </tr>
                                <tr v-for="figure in figures" :key="figure.key" class="border-b border-fin-grey-100 last:border-b-0" :class="{ 'bg-fin-cream-50/60': figure.strong }">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left" :class="figure.strong ? 'font-semibold text-fin-black' : 'font-medium text-fin-charcoal'">{{ figure.label }}</th>
                                    <td
                                        v-for="plan in plans" :key="plan.id" class="whitespace-nowrap px-3 py-2.5 text-right"
                                        :class="[figure.strong ? 'font-semibold' : '', isBest(plan, figure) ? 'text-fin-green-600' : 'text-fin-black']"
                                        :title="plan.summary[figure.key] === null || figure.isCount ? undefined : money(plan.summary[figure.key])"
                                    >
                                        {{ plan.summary[figure.key] === null ? '—' : figure.isCount ? plan.summary[figure.key] : moneyBrief(plan.summary[figure.key]) }}
                                    </td>
                                </tr>
                                <tr v-if="hasScenarios" class="border-t border-fin-grey-100">
                                    <th scope="row" class="sticky left-0 whitespace-nowrap bg-fin-white px-5 py-2.5 text-left font-medium text-fin-charcoal">What its scenarios change, at the end</th>
                                    <td v-for="plan in plans" :key="plan.id" class="whitespace-nowrap px-3 py-2.5 text-right text-fin-black" :title="scenarioEffect(plan) === null ? undefined : moneySigned(scenarioEffect(plan))">
                                        {{ scenarioEffect(plan) === null ? '—' : moneyBriefSigned(scenarioEffect(plan)) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>

                <PlanTarget :plans="plans" :profile="profile" />

                <Card v-if="buysRentals" title="Rentals bought" subtitle="Each January until you retire, when your taxable savings at the end of the year before cover it.">
                    <ul class="flex flex-col gap-1.5 text-sm text-fin-charcoal">
                        <li v-for="plan in purchases" :key="plan.id"><span class="font-medium text-fin-black">{{ plan.name }}</span>: {{ plan.text }} <span :class="{ 'text-fin-red-600': plan.losing }">{{ plan.each }}</span></li>
                    </ul>
                    <p class="mt-3 text-xs leading-relaxed text-fin-grey-500">
                        The property, its loan and its reserve are the ones set in the <Link href="/finance/real-estate" class="underline">Real Estate Strategizer</Link>, at this plan's inflation. The cash and monthly amount set there are not used: the plan's own savings pay. Nothing bought is ever sold.
                    </p>
                </Card>

                <SavingsStrategyList :strategies="savings_strategies" :accounts="accounts" :unlinked-benefits="unlinked_benefits" :max="max_savings_strategies" />

                <ScenarioGrid :scenarios="scenarios" :plans="plans" :kinds="scenario_kinds" :max="max_scenarios" :expenses="expenses" :pay="pay" :properties="properties" />

                <Card v-if="propertyLines.length" title="Properties sold or rented out" subtitle="By the scenarios switched on, in today's dollars.">
                    <ul class="flex flex-col gap-1.5 text-sm text-fin-charcoal">
                        <li v-for="line in propertyLines" :key="line.key"><span class="font-medium text-fin-black">{{ line.plan }}</span>: {{ line.text }}</li>
                    </ul>
                </Card>

                <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
                    <Card title="Net worth" subtitle="Everything owned less everything owed, year by year.">
                        <LineChart :series="lines('net_worth')" :height="240" :format-x="age" :x-ticks="6" />
                    </Card>
                    <Card title="Money you could spend" subtitle="Every account and your cash, without your home or other property.">
                        <LineChart :series="lines('money')" :height="240" :format-x="age" :x-ticks="6" />
                    </Card>
                </div>

                <PlanMarketsCard v-model="selectedId" :plans="plans" :markets="markets" :last-age="profile.life_expectancy" />

                <Card v-if="selected" title="A closer look" subtitle="One plan, year by year.">
                    <template v-if="plans.length > 1" #actions>
                        <StrategyPicker v-model="selectedId" :strategies="plans" :color-of="colorOf" />
                    </template>

                    <div class="flex flex-col gap-7">
                        <LineChart :series="parts" :height="230" :format-x="age" :x-ticks="8" />

                        <div class="max-h-[26rem] overflow-auto rounded-xl border border-fin-grey-200">
                            <table class="w-full text-sm">
                                <thead class="sticky top-0">
                                    <tr class="bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                        <th class="px-4 py-2.5 font-medium">Age</th>
                                        <th class="px-3 py-2.5 text-right font-medium" title="Before tax">Income</th>
                                        <th class="px-3 py-2.5 text-right font-medium" title="From every account and your cash, required withdrawals included">Withdrawn</th>
                                        <th v-if="converts" class="px-3 py-2.5 text-right font-medium">Converted</th>
                                        <th class="px-3 py-2.5 text-right font-medium" title="With any Medicare surcharge">Tax</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Spent</th>
                                        <th v-if="costsMore" class="px-3 py-2.5 text-right font-medium" title="What its scenarios cost, less what they save">Scenarios</th>
                                        <th v-if="selected.summary.health" class="px-3 py-2.5 text-right font-medium" title="Health insurance until Medicare">Health</th>
                                        <th v-if="selected.savings_strategy_id" class="px-3 py-2.5 text-right font-medium" title="Into your accounts, by you and your employer. Anything else left over goes to taxable savings.">Paid in</th>
                                        <th v-if="selected.summary.bought" class="px-3 py-2.5 text-right font-medium" title="What the rentals bought leave after costs and loan payments, before tax">Rentals</th>
                                        <th class="px-3 py-2.5 text-right font-medium" title="Rent after costs and loans, with interest and dividends from taxable savings, before tax, and the share of living costs it covers">Passive</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Accounts</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Cash</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Property</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Debts</th>
                                        <th class="px-4 py-2.5 text-right font-medium">Net worth</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="row in selected.rows" :key="row.age" class="border-t border-fin-grey-100" :class="{ 'bg-fin-cream-50/40': !row.is_retired }">
                                        <td class="whitespace-nowrap px-4 py-2 font-medium text-fin-black">{{ row.age }} <span class="font-normal text-fin-grey-500">· {{ row.year }}<template v-if="!row.is_retired"> · working</template></span></td>
                                        <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(row.income) }}</td>
                                        <td class="px-3 py-2 text-right" :class="row.withdrawn ? 'text-fin-charcoal' : 'text-fin-grey-400'">{{ row.withdrawn ? money(row.withdrawn) : '—' }}</td>
                                        <td v-if="converts" class="px-3 py-2 text-right" :class="row.conversion ? 'text-fin-charcoal' : 'text-fin-grey-400'">{{ row.conversion ? money(row.conversion) : '—' }}</td>
                                        <td class="px-3 py-2 text-right text-fin-charcoal">
                                            {{ money(row.tax + row.irmaa) }}
                                            <span v-if="row.penalty" class="block text-[11px] text-fin-red-600">incl. {{ money(row.penalty) }} penalty</span>
                                        </td>
                                        <td class="px-3 py-2 text-right font-medium text-fin-black">
                                            {{ money(row.spent) }}
                                            <span v-if="row.unmet" class="block text-[11px] text-fin-red-600">{{ money(row.unmet) }} short</span>
                                        </td>
                                        <td v-if="costsMore" class="px-3 py-2 text-right" :class="row.scenarios ? 'text-fin-charcoal' : 'text-fin-grey-400'">{{ row.scenarios ? money(row.scenarios) : '—' }}</td>
                                        <td v-if="selected.summary.health" class="px-3 py-2 text-right" :class="row.health ? 'text-fin-charcoal' : 'text-fin-grey-400'">{{ row.health ? money(row.health) : '—' }}</td>
                                        <td v-if="selected.savings_strategy_id" class="px-3 py-2 text-right" :class="row.paid_in + row.employer_paid_in ? 'text-fin-charcoal' : 'text-fin-grey-400'">{{ row.paid_in + row.employer_paid_in ? money(row.paid_in + row.employer_paid_in) : '—' }}</td>
                                        <td v-if="selected.summary.bought" class="px-3 py-2 text-right" :class="row.doors ? 'text-fin-charcoal' : 'text-fin-grey-400'">
                                            {{ row.doors ? moneySigned(row.rent_left) : '—' }}
                                            <span v-if="row.spent_on_rentals" class="block text-[11px] text-fin-grey-500">{{ money(row.spent_on_rentals) }} to buy</span>
                                        </td>
                                        <td class="px-3 py-2 text-right text-fin-charcoal">
                                            {{ money(row.passive) }}
                                            <span v-if="row.living > 0 && row.passive > 0" class="block text-[11px] text-fin-grey-500">{{ Math.round((100 * row.passive) / row.living) }}% of living</span>
                                        </td>
                                        <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(row.money - row.cash) }}</td>
                                        <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(row.cash) }}</td>
                                        <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(row.property) }}</td>
                                        <td class="px-3 py-2 text-right" :class="row.debts ? 'text-fin-charcoal' : 'text-fin-grey-400'">{{ row.debts ? money(row.debts) : '—' }}</td>
                                        <td class="px-4 py-2 text-right font-medium text-fin-black">{{ money(row.net_worth) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </Card>

                <p class="text-xs leading-relaxed text-fin-grey-500">
                    Every figure is for a steady market, the same return each year, but for the shares of markets a plan lasts in. The earliest age only just lasts in a steady one, so check how many others it lasts in before counting on it.
                    Edit a strategy or an outlook and every plan using it follows. Checking and cash are held back as a reserve that keeps up with prices, and spent only once every account is empty.
                    Passive income is rent after costs and loan payments, and the interest and dividends your taxable savings pay out, before tax. Growth, Social Security and retirement accounts are not in it. Rent on a property you own is less the vacancy its flotilla records, from next year.
                    Your home, other property and debts count in net worth, but nothing is ever sold to live on. What heirs keep is after their income tax on any traditional money.
                    <template v-if="hasScenarios">What a scenario costs is not in a plan's yearly spending.</template>
                    <template v-if="hasHealth">Health insurance before 65 is kept out of a plan's yearly spending: it is the full premium you entered, rising with inflation, with no Marketplace subsidy, which a low-income year could bring.</template>
                    Before 59½, what you paid into a Roth comes out free and its growth is taxed with a 10% penalty, as traditional money is, but for a 457(b) or the 401(k) or 403(b) of a job you leave at 55 or later. Money that owes a penalty is used only when the rest is gone, and an HSA last of all. Your checking and cash are not in the penalty-free money, though spending them owes nothing.
                </p>
            </template>
        </div>

        <OperationPlanForm
            :open="form.open" :plan="form.strategy" :profile="profile" :outlooks="outlooks" :social-security-strategies="social_security_strategies"
            :withdrawal-strategies="withdrawal_strategies" :conversion-strategies="conversion_strategies" :savings-strategies="savings_strategies" :real-estate-strategies="real_estate_strategies" :has-traditional="has_traditional" @close="form.open = false"
        />
    </FinShell>
</template>
