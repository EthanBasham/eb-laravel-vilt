<script setup>
import { Link } from '@inertiajs/vue3';
import { IconPencil } from '@tabler/icons-vue';
import { computed } from 'vue';
import Card from './Card.vue';
import CashAhead from './CashAhead.vue';
import ContributionDetail from './ContributionDetail.vue';
import LoanDetail from './LoanDetail.vue';
import SummaryFigures from './SummaryFigures.vue';
import { asDate, asMonth, money, moneyExact, moneySigned, percent, signTone } from '../lib/format';

/**
 * A holding at a glance, at the top of its page: the figures that matter for
 * its kind, what those need spelled out under them, and what it is tied to.
 * A credit card has CardSummary instead.
 */
const props = defineProps({
    holding: { type: Object, required: true },
    parent: { type: Object, default: null },
    flotilla: { type: Object, default: null },
    childrenCount: { type: Number, default: 0 },
    payroll: { type: Array, default: () => [] },
    securedBy: { type: Object, default: null },
    securedDebts: { type: Array, default: () => [] },
    summary: { type: Object, required: true },
    hasFlows: { type: Boolean, default: false },
    // { amount, since }, or null with nothing recorded to measure from.
    change: { type: Object, default: null },
    // What its kind of page adds; at most one is given.
    cash: { type: Object, default: null },
    loan: { type: Object, default: null },
    contributions: { type: Object, default: null },
    balanceHistory: { type: Array, default: () => [] },
});

const emit = defineEmits(['edit']);

const count = (amount, one, many = `${one}s`) => `${amount} ${amount === 1 ? one : many}`;
const day = (value) => asDate(value, { month: 'short', day: 'numeric' });

const valueHint = computed(() => {
    if (props.childrenCount) return `Sum of ${count(props.childrenCount, 'account')} inside`;
    if (props.holding.positions_count) return `Sum of ${count(props.holding.positions_count, 'position')}`;

    return props.holding.balance_on ? `As of ${asDate(props.holding.balance_on)}` : '';
});

const growthHint = computed(() => {
    if (props.childrenCount) return 'Weighted across the accounts inside';
    if (props.holding.follows_market) return 'Follows the market return';

    return props.holding.positions_count ? 'Across its positions, net of fees' : 'A year';
});

const changeFigure = computed(() => (props.change ? [{
    label: 'Change this year', value: moneySigned(props.change.amount), tone: signTone(props.change.amount), hint: `Since ${asDate(props.change.since)}`,
}] : []));

const cashFigures = () => {
    const { cash, holding } = props;
    const low = cash.ahead.low;
    const inAndOut = [
        { label: 'Money in a month', value: money(cash.monthly_in), hint: cash.in.some(({ amount }) => amount === null) ? 'Transfers that vary not counted' : count(cash.in.length, 'source') },
        { label: 'Money out a month', value: money(cash.monthly_out), hint: cash.out.some(({ amount }) => amount === null) ? 'Transfers that vary not counted' : count(cash.out.length, 'payment') },
    ];

    if (cash.monthly_interest !== null) {
        return [
            { label: 'Balance', value: money(holding.value), hint: valueHint.value },
            { label: 'Interest a month', value: moneyExact(cash.monthly_interest), tone: cash.monthly_interest > 0 ? 'text-fin-green-600' : null, hint: `At ${percent(holding.expected_rate)} a year` },
            ...(cash.months_covered === null ? [] : [{ label: 'Would cover', value: count(cash.months_covered, 'month'), hint: 'Of everything you spend today' }]),
            ...inAndOut,
        ];
    }

    return [
        { label: 'Balance', value: money(holding.value), hint: valueHint.value },
        {
            label: 'Lowest in the next 30 days', value: money(low.balance), tone: low.balance < 0 ? 'text-fin-red-600' : null, isBad: low.balance < 0,
            hint: [`On ${day(low.date)}`, low.after ? `after ${low.after}` : null].filter(Boolean).join(', '),
        },
        ...inAndOut,
        { label: 'Left each month', value: moneySigned(cash.monthly_net), tone: signTone(cash.monthly_net), hint: cash.has_varying ? 'Before transfers that vary' : cash.monthly_net < 0 ? 'More goes out than comes in' : 'Builds up here' },
    ];
};

const loanFigures = () => {
    const { loan, holding } = props;
    const next = loan.next_payment;
    const paymentHint = [
        next ? `Next ${next.on ? day(next.on) : asMonth(next.month)}` : null,
        holding.payment_account_name ? `from ${holding.payment_account_name}` : null,
    ].filter(Boolean).join(', ');

    return [
        { label: 'Balance owed', value: money(holding.value), hint: loan.progress ? `${percent(loan.progress.percent, 1)} of ${money(loan.progress.borrowed)} paid off` : valueHint.value },
        { label: 'Monthly payment', value: holding.escrow ? moneyExact(holding.payment) : money(holding.payment), hint: paymentHint },
        {
            label: 'Interest rate', value: percent(holding.expected_rate, 3),
            hint: [holding.term_months ? `${holding.term_months / 12 % 1 ? `${holding.term_months} months` : count(holding.term_months / 12, 'year')}` : null, holding.closed_on ? `closed ${asMonth(holding.closed_on)}` : null].filter(Boolean).join(', ') || 'A year',
        },
        ...(holding.credit_limit === null ? [] : [{
            label: 'Available credit', value: money(holding.available_credit), isBad: holding.credit_utilization > 30,
            hint: holding.credit_utilization === null ? `Of a ${money(holding.credit_limit)} limit` : `Of ${money(holding.credit_limit)}, ${percent(holding.credit_utilization)} used`,
        }]),
        ...(holding.payoff ? [{
            label: 'Paid off', value: holding.payoff.on ? asMonth(holding.payoff.on) : 'Never', isBad: !holding.payoff.on,
            hint: holding.payoff.on ? `With ${money(holding.payoff.interest)} more in interest` : 'The payment does not cover its interest',
        }] : []),
    ];
};

const contributionFigures = () => {
    const { contributions, holding } = props;
    const year = contributions.limit?.years[0];

    return [
        { label: 'Value', value: money(holding.value), hint: valueHint.value },
        ...changeFigure.value,
        { label: 'Going in a month', value: money(contributions.total), hint: contributions.employer ? `${money(contributions.own)} yours, ${money(contributions.employer)} employer` : 'All yours' },
        ...(year ? [{
            label: year.room < 0 ? `Over the ${year.year} limit` : `Room left for ${year.year}`, value: money(Math.abs(year.room)), isBad: year.room < 0,
            hint: `Of a ${money(year.limit)} limit, as planned`,
        }] : []),
        ...(holding.tax_type === 'roth' && holding.contributed !== null ? [{
            label: 'Yours to take out any time', value: money(Math.min(holding.contributed, holding.value)), tone: 'text-fin-green-600', hint: 'What you paid in, tax free',
        }] : []),
        { label: 'Expected growth', value: percent(holding.expected_rate), hint: growthHint.value },
    ];
};

const assetFigures = () => {
    const { holding, summary } = props;

    return [
        { label: 'Value', value: money(holding.value), hint: valueHint.value },
        ...changeFigure.value,
        { label: holding.expected_rate < 0 ? 'Loses a year' : 'Expected growth', value: percent(Math.abs(holding.expected_rate)), hint: holding.expected_rate < 0 ? 'Of its value' : growthHint.value },
        ...(holding.contribution ? [{ label: 'Going in a month', value: money(holding.contribution), hint: holding.set_by_payroll ? 'From payroll' : '' }] : []),
        ...(props.securedDebts.length ? [{ label: 'Equity', value: money(summary.equity), hint: `After ${money(summary.debt)} borrowed against it` }] : []),
        ...(summary.monthly_cost !== null ? [{ label: 'Costs a month', value: money(summary.monthly_cost), hint: 'Running costs, loan interest and lost value' }] : []),
        ...(props.hasFlows && summary.monthly_cost === null ? [{
            label: 'Monthly cash flow', value: moneySigned(summary.monthly_net), tone: signTone(summary.monthly_net),
            hint: summary.cash_yield === null ? 'From the income and costs below' : `${percent(summary.cash_yield)} cash yield a year`,
        }] : []),
    ];
};

const figures = computed(() => {
    if (props.cash) return cashFigures();
    if (props.loan) return loanFigures();
    if (props.contributions) return contributionFigures();

    return assetFigures();
});

// Said once: the loan's payment figure has the account, and the contributions their paychecks.
const hasTies = computed(() => props.parent || props.flotilla || props.securedBy || props.securedDebts.length || (props.payroll.length && !props.contributions && !props.cash));
</script>

<template>
    <Card>
        <div class="flex flex-col-reverse gap-4 sm:flex-row sm:items-start">
            <SummaryFigures class="min-w-0 flex-1" :figures="figures" />
            <button type="button" class="fin-btn fin-btn-quiet shrink-0 self-end sm:self-auto printing:hidden" @click="emit('edit')"><IconPencil :size="16" /> Edit</button>
        </div>

        <div v-if="cash || loan || contributions" class="mt-6 border-t border-fin-grey-100 pt-4">
            <CashAhead v-if="cash" :ahead="cash.ahead" :left-out="cash.not_ahead" />
            <LoanDetail v-else-if="loan" :holding="holding" :loan="loan" />
            <ContributionDetail v-else :holding="holding" :contributions="contributions" :payroll="payroll" :months="balanceHistory" @edit="emit('edit')" />
        </div>

        <ul v-if="hasTies" class="mt-5 flex flex-col gap-1 border-t border-fin-grey-100 pt-4 text-sm text-fin-grey-600">
            <li v-if="parent">
                Held inside <Link :href="`/finance/fleet/${parent.id}`" class="font-medium text-fin-green-600 hover:underline">{{ parent.name }}</Link>, and taxed as it is.
            </li>
            <li v-if="flotilla">
                Part of <Link :href="`/finance/flotillas/${flotilla.id}`" class="font-medium text-fin-green-600 hover:underline">{{ flotilla.name }}</Link>, and sails in its armada.
            </li>
            <li v-if="payroll.length && !contributions && !cash">
                Paid into by payroll:
                <template v-for="(line, index) in payroll" :key="line.id">
                    <Link :href="`/finance/paychecks/${line.flow_id}`" class="font-medium text-fin-green-600 hover:underline">{{ line.label }}</Link>
                    from {{ line.job }} ({{ money(line.current_monthly_amount) }}/mo)<template v-if="index < payroll.length - 1">, </template>
                </template>.
            </li>
            <li v-if="securedBy">
                Secured against <Link :href="`/finance/fleet/${securedBy.id}`" class="font-medium text-fin-green-600 hover:underline">{{ securedBy.name }}</Link>.
            </li>
            <li v-if="securedDebts.length">
                Borrowed against it:
                <template v-for="(debt, index) in securedDebts" :key="debt.id">
                    <Link :href="`/finance/fleet/${debt.id}`" class="font-medium text-fin-green-600 hover:underline">{{ debt.name }}</Link>
                    ({{ money(debt.value) }})<template v-if="index < securedDebts.length - 1">, </template>
                </template>
            </li>
        </ul>
    </Card>
</template>
