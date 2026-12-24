<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import Card from './Card.vue';
import SummaryFigures from './SummaryFigures.vue';
import { asDate, asMonth, money, moneyExact, moneySigned, percent, signTone } from '../lib/format';

/**
 * A holding at a glance, at the top of its page: the figures that matter for
 * its kind, and what it is tied to.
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
});

const count = (amount, one, many = `${one}s`) => `${amount} ${amount === 1 ? one : many}`;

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

const loanFigures = () => {
    const { holding } = props;

    return [
        { label: 'Balance owed', value: money(holding.value), hint: valueHint.value },
        { label: 'Monthly payment', value: holding.escrow ? moneyExact(holding.payment) : money(holding.payment), hint: holding.payment_account_name ? `From ${holding.payment_account_name}` : '' },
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
    if (props.holding.side !== 'asset') return loanFigures();

    return assetFigures();
});

const hasTies = computed(() => props.parent || props.flotilla || props.securedBy || props.securedDebts.length || props.payroll.length);
</script>

<template>
    <Card>
        <SummaryFigures :figures="figures" />

        <ul v-if="hasTies" class="mt-5 flex flex-col gap-1 border-t border-fin-grey-100 pt-4 text-sm text-fin-grey-600">
            <li v-if="parent">
                Held inside <Link :href="`/finance/fleet/${parent.id}`" class="font-medium text-fin-green-600 hover:underline">{{ parent.name }}</Link>, and taxed as it is.
            </li>
            <li v-if="flotilla">
                Part of <Link :href="`/finance/flotillas/${flotilla.id}`" class="font-medium text-fin-green-600 hover:underline">{{ flotilla.name }}</Link>, and sails in its armada.
            </li>
            <li v-if="payroll.length">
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
