<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconAlertTriangle, IconCalendarDollar, IconPencil, IconPlus, IconSwitchHorizontal, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from './Card.vue';
import CardFeeForm from './CardFeeForm.vue';
import CardRewardForm from './CardRewardForm.vue';
import NeedWantMark from './NeedWantMark.vue';
import StatTile from './StatTile.vue';
import { asDate, money, moneyExact, percent } from '../lib/format';

/**
 * A credit card's part of its page: what it pays back, what is charged to
 * it, its own fees, its next statements and what autopay takes for them, and when to buy
 * and when to pay. Every figure is CardBoard's.
 */
const props = defineProps({
    holding: { type: Object, required: true },
    card: { type: Object, required: true },
});

const emit = defineEmits(['edit-flow']);

const rewardForm = ref({ open: false, reward: null });

const removeReward = (reward) => {
    const charged = reward.charges_count ? ` ${reward.charges_count} ${reward.charges_count === 1 ? 'expense earns' : 'expenses earn'} it, and will earn the base rate.` : '';

    if (window.confirm(`Remove ${reward.name}?${charged}`)) {
        router.delete(`/finance/card-rewards/${reward.id}`, { preserveScroll: true });
    }
};

const feeForm = ref({ open: false, fee: null });

// The short form holds a plain yearly or monthly amount. One set up as
// anything else is edited on the full expense form.
const editFee = (fee) => {
    if (['annual', 'monthly'].includes(fee.frequency) && !fee.percent_of_id && !fee.is_itemized) {
        feeForm.value = { open: true, fee };
    } else {
        emit('edit-flow', fee);
    }
};

const removeFee = (fee) => {
    if (window.confirm(`Remove ${fee.name}?`)) {
        router.delete(`/finance/flows/${fee.id}`, { preserveScroll: true });
    }
};

// The expense being moved here, so a second click can't send another.
const charging = ref(null);

const chargeHere = (suggestion) => router.post(`/finance/fleet/${props.holding.id}/charges`, { flow_id: suggestion.flow_id }, {
    preserveScroll: true,
    onStart: () => { charging.value = suggestion.flow_id; },
    onFinish: () => { charging.value = null; },
});

// Every charge the bank has for it is on this card: it earns this already, and only its Paid from is behind.
const isChargedHere = (suggestion) => !suggestion.is_on_card && Boolean(suggestion.evidence?.is_all_here);

// One already on this card only has a better category to move to.
const chargeLabel = (suggestion) => {
    if (suggestion.is_on_card) return `Switch to ${suggestion.best_reward_name}`;

    return isChargedHere(suggestion) ? `Set Paid from to ${props.holding.name}` : `Add to ${props.holding.name}`;
};

const grades = {
    excellent: { label: 'Excellent', class: 'bg-fin-green-100 text-fin-green-700' },
    good: { label: 'Good', class: 'bg-fin-gold-100 text-fin-gold-600' },
    high: { label: 'High', class: 'bg-fin-red-100 text-fin-red-600' },
};

const insights = computed(() => props.card.insights);
const dayOfMonth = (date) => asDate(date, { month: 'short', day: 'numeric' });
const rewardsGo = computed(() => (props.holding.rewards_account_name ? `paid into ${props.holding.rewards_account_name}` : 'credited to the statement'));
</script>

<template>
    <div class="flex flex-col gap-5">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatTile
                v-if="card.annual_fees > 0" accent label="Cashback a year, after fees" :value="money(card.net_annual_cashback)"
                :hint="`${money(card.annual_cashback)} back, less ${money(card.annual_fees)} in fees`"
            />
            <StatTile v-else accent label="Cashback a year" :value="money(card.annual_cashback)" :hint="`${moneyExact(card.monthly_cashback)} a month, ${rewardsGo}`" />
            <StatTile label="Charged a month" :value="money(card.monthly_spend)" :hint="`${card.rows.length} ${card.rows.length === 1 ? 'expense' : 'expenses'} on this card`" />
            <StatTile label="Effective rate" :value="card.effective_rate === null ? '—' : percent(card.effective_rate)" :hint="`Base ${percent(holding.cashback_rate ?? 0)}, more in bonus categories`" />
            <StatTile
                label="Next statement" :value="card.statements[0] ? money(card.statements[0].balance) : '—'"
                :hint="card.statements[0] ? `Closes ${dayOfMonth(card.statements[0].closes_on)}, due ${dayOfMonth(card.statements[0].due_on)}` : ''"
                :tone="card.statements[0]?.utilization_grade === 'high' ? 'bad' : 'neutral'"
            />
        </div>

        <p v-if="card.is_carrying" class="flex items-start gap-2 rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal" role="status">
            <IconAlertTriangle :size="18" class="mt-0.5 shrink-0 text-fin-gold-600" aria-hidden="true" />
            <span>
                More is charged to this card each month than is paid on it, so the projections carry the difference as debt at {{ percent(holding.annual_rate) }}.
                Turn on autopay of the statement balance — edit the card — to pay each statement in full from an account.
            </span>
        </p>

        <div class="grid items-start gap-5 xl:grid-cols-3">
            <div class="flex min-w-0 flex-col gap-5">
                <Card title="Cashback" :subtitle="`${percent(holding.cashback_rate ?? 0)} on everything, ${rewardsGo}.`" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="rewardForm = { open: true, reward: null }"><IconPlus :size="16" /> Bonus category</button>
                    </template>

                    <p v-if="!card.rewards.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
                        No bonus categories. Add the card's 3% on dining or 4% on groceries, and pick one for each expense it applies to.
                    </p>
                    <ul v-else>
                        <li v-for="reward in card.rewards" :key="reward.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                            <span class="w-14 shrink-0 text-lg font-semibold text-fin-green-600">{{ percent(reward.rate, 2) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-fin-black">{{ reward.name }}</span>
                                <span class="block text-xs text-fin-grey-500">
                                    <template v-if="reward.cap_amount">Up to {{ money(reward.cap_amount) }} {{ reward.cap_period_label }}</template>
                                    <template v-else>No cap</template>
                                    <template v-if="reward.flow_category_label"> · {{ reward.flow_category_label }}</template>
                                    · {{ reward.charges_count }} {{ reward.charges_count === 1 ? 'expense' : 'expenses' }}
                                </span>
                            </span>
                            <span class="whitespace-nowrap">
                                <button type="button" class="fin-icon-btn" :aria-label="`Edit ${reward.name}`" @click="rewardForm = { open: true, reward }"><IconPencil :size="16" /></button>
                                <button type="button" class="fin-icon-btn" :aria-label="`Remove ${reward.name}`" @click="removeReward(reward)"><IconTrash :size="16" /></button>
                            </span>
                        </li>
                    </ul>

                    <div v-if="card.caps.length" class="border-t border-fin-grey-100 px-5 py-4">
                        <p class="mb-2 text-xs font-medium text-fin-grey-600">Caps, over a year at today's spending</p>
                        <div v-for="cap in card.caps" :key="cap.id" class="mb-2 last:mb-0">
                            <div class="flex justify-between text-xs">
                                <span class="text-fin-charcoal">{{ cap.name }}</span>
                                <span :class="cap.is_over ? 'text-fin-red-600' : 'text-fin-grey-500'">{{ money(cap.annual_spend) }} of {{ money(cap.annual_cap) }}</span>
                            </div>
                            <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-fin-grey-100">
                                <div class="h-full rounded-full" :class="cap.is_over ? 'bg-fin-red-600' : 'bg-fin-green-600'" :style="{ width: `${cap.used}%` }" />
                            </div>
                            <p v-if="cap.is_over" class="mt-1 text-[11px] text-fin-grey-500">Past the cap, the rest earns the base rate.</p>
                        </div>
                    </div>
                </Card>

                <Card title="Fees" subtitle="What the card itself costs. Charged to it, and earning no cashback." flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="feeForm = { open: true, fee: null }"><IconPlus :size="16" /> Fee</button>
                    </template>

                    <p v-if="!card.fees.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None. Add an annual fee, or one for an authorized user.</p>
                    <ul v-else>
                        <li v-for="fee in card.fees" :key="fee.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-fin-black">{{ fee.name }}</span>
                                <span class="block text-xs text-fin-grey-500">
                                    {{ fee.frequency_label }}<template v-if="fee.next_on"> · next {{ asDate(fee.next_on) }}</template>
                                    <template v-if="fee.card_id !== holding.id"> · {{ fee.account_name || fee.card_name ? `paid from ${fee.account_name ?? fee.card_name}` : 'not charged to this card' }}</template>
                                </span>
                            </span>
                            <span class="whitespace-nowrap font-medium text-fin-charcoal">{{ moneyExact(fee.amount) }}</span>
                            <span class="whitespace-nowrap">
                                <button type="button" class="fin-icon-btn" :aria-label="`Edit ${fee.name}`" @click="editFee(fee)"><IconPencil :size="16" /></button>
                                <button type="button" class="fin-icon-btn" :aria-label="`Remove ${fee.name}`" @click="removeFee(fee)"><IconTrash :size="16" /></button>
                            </span>
                        </li>
                    </ul>
                </Card>

                <Card v-if="card.suggestions.length" title="Could earn more here" subtitle="Expenses whose category this card pays more on than they earn now. Before any cap." flush>
                    <ul class="max-h-96 overflow-y-auto">
                        <li v-for="suggestion in card.suggestions" :key="suggestion.flow_id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-2.5 text-sm">
                            <NeedWantMark :essential="suggestion.is_essential" class="shrink-0" />
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-fin-black">{{ suggestion.name }}</span>
                                <span v-if="isChargedHere(suggestion)" class="block text-xs text-fin-green-700">
                                    Already charged here: {{ suggestion.evidence.count }} {{ suggestion.evidence.count === 1 ? 'charge' : 'charges' }}, last {{ dayOfMonth(suggestion.evidence.last_on) }}
                                </span>
                                <span v-else class="block text-xs text-fin-grey-500">
                                    {{ moneyExact(suggestion.monthly_amount) }}/mo ·
                                    <template v-if="suggestion.card_name">{{ percent(suggestion.percent) }} on {{ suggestion.card_name }}</template>
                                    <template v-else>{{ suggestion.evidence?.paid_from ? `paid from ${suggestion.evidence.paid_from}` : 'no card' }}</template>
                                    → {{ percent(suggestion.best_percent) }}<template v-if="suggestion.best_reward_name"> in {{ suggestion.best_reward_name }}</template>
                                    <template v-if="!suggestion.is_on_card && suggestion.evidence?.here"> · {{ suggestion.evidence.here }} of {{ suggestion.evidence.count }} charges are here</template>
                                </span>
                            </span>
                            <span v-if="!isChargedHere(suggestion)" class="whitespace-nowrap font-medium text-fin-green-600">+{{ money(suggestion.annual_gain) }}/yr</span>
                            <button
                                type="button" class="fin-icon-btn shrink-0" :disabled="charging !== null"
                                :title="chargeLabel(suggestion)" :aria-label="`${suggestion.name}: ${chargeLabel(suggestion)}`" @click="chargeHere(suggestion)"
                            >
                                <component :is="suggestion.is_on_card ? IconSwitchHorizontal : IconPlus" :size="16" />
                            </button>
                        </li>
                    </ul>
                </Card>
            </div>

            <Card class="xl:col-span-2" title="Charged to this card" subtitle="Recurring expenses paid with it, and what each earns back. Charge one here from its own form: Paid from → this card." flush>
                <p v-if="!card.rows.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
                    Nothing yet. Edit an expense on Income &amp; expenses or Household expenses and choose this card under "Paid from".
                </p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Expense</th>
                                <th class="px-3 py-2.5 text-right font-medium">Per month</th>
                                <th class="px-3 py-2.5 font-medium">Earns</th>
                                <th class="px-3 py-2.5 text-right font-medium">Back a month</th>
                                <th class="px-5 py-2.5 text-right font-medium">A year</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in card.rows" :key="row.id" class="border-b border-fin-grey-100 last:border-0">
                                <td class="px-5 py-3">
                                    <NeedWantMark :essential="row.flow.is_essential" class="mr-2" />
                                    <button type="button" class="text-left font-medium text-fin-black hover:text-fin-green-600 hover:underline" @click="emit('edit-flow', row.flow)">{{ row.name }}</button>
                                    <span class="block text-xs text-fin-grey-500">{{ row.category_label }}<template v-if="row.parent_name"> · in {{ row.parent_name }}</template></span>
                                </td>
                                <td class="px-3 py-3 text-right text-fin-charcoal">{{ moneyExact(row.monthly_amount) }}</td>
                                <td class="px-3 py-3">
                                    <span class="whitespace-nowrap font-medium text-fin-black">{{ percent(row.effective_percent) }}</span>
                                    <span v-if="row.card_reward_name" class="ml-1.5 whitespace-nowrap rounded-full bg-fin-green-100 px-2 py-0.5 text-[11px] text-fin-green-700">{{ row.card_reward_name }}</span>
                                    <span v-if="row.is_capped" class="block text-[11px] text-fin-grey-500">{{ percent(row.cashback_percent) }} until the cap</span>
                                </td>
                                <td class="px-3 py-3 text-right font-medium text-fin-green-600">{{ moneyExact(row.monthly_cashback) }}</td>
                                <td class="px-5 py-3 text-right text-fin-charcoal">{{ money(row.annual_cashback) }}</td>
                            </tr>
                        </tbody>
                        <tfoot v-if="card.rows.length > 1">
                            <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                <td class="px-5 py-3 font-medium text-fin-black">Total</td>
                                <td class="px-3 py-3 text-right font-semibold text-fin-black">{{ moneyExact(card.monthly_spend) }}</td>
                                <td class="px-3 py-3 text-fin-grey-600">{{ card.effective_rate === null ? '—' : percent(card.effective_rate) }}</td>
                                <td class="px-3 py-3 text-right font-semibold text-fin-green-600">{{ moneyExact(card.monthly_cashback) }}</td>
                                <td class="px-5 py-3 text-right font-semibold text-fin-black">{{ money(card.annual_cashback) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </Card>
        </div>

        <div class="grid items-start gap-5 xl:grid-cols-3">
            <Card class="xl:col-span-2" title="Statements" flush>
                <template #subtitle>
                    <template v-if="holding.is_autopaid">Autopay pays each in full on its due date from {{ holding.payment_account_name }}: what leaves the account each month.</template>
                    <template v-else>Not on autopay: {{ moneyExact(holding.monthly_contribution) }} is paid on each, and the rest carries over at {{ percent(holding.annual_rate) }}.</template>
                    The next starts from today's balance.
                </template>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Closes</th>
                                <th class="px-3 py-2.5 font-medium">Due</th>
                                <th class="px-3 py-2.5 text-right font-medium">Charges</th>
                                <th class="px-3 py-2.5 text-right font-medium">Cashback</th>
                                <th v-if="!holding.is_autopaid" class="px-3 py-2.5 text-right font-medium">Interest</th>
                                <th class="px-3 py-2.5 text-right font-medium">Statement</th>
                                <th class="px-3 py-2.5 font-medium">Reports</th>
                                <th class="px-5 py-2.5 text-right font-medium">{{ holding.is_autopaid ? 'Autopay' : 'Paid' }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="statement in card.statements" :key="statement.closes_on" class="border-b border-fin-grey-100 last:border-0">
                                <td class="px-5 py-3 text-fin-charcoal">{{ asDate(statement.closes_on) }}</td>
                                <td class="px-3 py-3 text-fin-grey-600">{{ dayOfMonth(statement.due_on) }} <span class="text-xs text-fin-grey-400">· {{ statement.grace_days }} d</span></td>
                                <td class="px-3 py-3 text-right text-fin-charcoal">{{ moneyExact(statement.charges) }}</td>
                                <td class="px-3 py-3 text-right text-fin-green-600">{{ statement.cashback ? moneyExact(statement.cashback) : '—' }}</td>
                                <td v-if="!holding.is_autopaid" class="px-3 py-3 text-right text-fin-red-600">{{ statement.interest ? moneyExact(statement.interest) : '—' }}</td>
                                <td class="px-3 py-3 text-right font-medium text-fin-black">{{ moneyExact(statement.balance) }}</td>
                                <td class="px-3 py-3">
                                    <span v-if="statement.utilization_grade" class="whitespace-nowrap rounded-full px-2 py-0.5 text-[11px]" :class="grades[statement.utilization_grade].class">{{ percent(statement.utilization, 1) }}</span>
                                    <span v-else class="text-xs text-fin-grey-400" title="Add a credit limit to see how much of it each statement reports">—</span>
                                </td>
                                <td class="px-5 py-3 text-right font-medium text-fin-charcoal">
                                    {{ moneyExact(statement.payment) }}
                                    <span v-if="statement.carried > 0" class="block text-[11px] font-normal text-fin-red-600">{{ moneyExact(statement.carried) }} carried</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <Card title="Timing & credit health">
                <dl class="flex flex-col gap-4 text-sm">
                    <div class="flex gap-3">
                        <IconCalendarDollar :size="20" class="mt-0.5 shrink-0 text-fin-green-600" aria-hidden="true" />
                        <div>
                            <dt class="font-medium text-fin-black">Best day for a big purchase: {{ dayOfMonth(insights.best_purchase_on) }}</dt>
                            <dd class="text-xs text-fin-grey-600">
                                The day after a statement closes, it is not due for {{ insights.best_float_days }} days.
                                Bought on the closing day, only {{ insights.worst_float_days }}.
                                <template v-if="!holding.statement_day">Statements are taken to close on the month's last day — set the real day on the card.</template>
                            </dd>
                        </div>
                    </div>

                    <div>
                        <dt class="font-medium text-fin-black">
                            Reported utilization
                            <span v-if="insights.typical_grade" class="ml-1 rounded-full px-2 py-0.5 text-[11px] font-normal" :class="grades[insights.typical_grade].class">{{ grades[insights.typical_grade].label }}</span>
                        </dt>
                        <dd v-if="insights.typical_utilization !== null" class="text-xs text-fin-grey-600">
                            A typical statement of {{ money(insights.typical_statement) }} reports {{ percent(insights.typical_utilization, 1) }} of the limit — what the bureaus see, even when it is paid in full.
                            <template v-if="insights.paydown_for_good > 0"> Pay {{ money(insights.paydown_for_good) }} before it closes to report under {{ insights.good_threshold }}%.</template>
                            <template v-if="insights.paydown_for_excellent > 0"> Pay {{ money(insights.paydown_for_excellent) }} to report under {{ insights.excellent_threshold }}%.</template>
                            <template v-if="insights.typical_grade === 'excellent'"> Nothing to do.</template>
                        </dd>
                        <dd v-else class="text-xs text-fin-grey-600">Add the card's credit limit to see how much of it each statement reports.</dd>
                    </div>

                    <div>
                        <dt class="font-medium text-fin-black">Cost of carrying a balance</dt>
                        <dd class="text-xs text-fin-grey-600">
                            A month's charges left on the card cost about {{ moneyExact(insights.monthly_interest_if_carried) }} in interest at {{ percent(holding.annual_rate) }} —
                            <template v-if="card.monthly_cashback > 0">{{ insights.monthly_interest_if_carried > card.monthly_cashback ? 'more than' : 'against' }} the {{ moneyExact(card.monthly_cashback) }} they earn back.</template>
                            <template v-else>with nothing earned back.</template>
                            <template v-if="insights.interest_ahead > 0"> At today's payment, {{ money(insights.interest_ahead) }} over the statements shown.</template>
                        </dd>
                    </div>

                    <p v-if="holding.payment_account_name" class="text-xs text-fin-grey-500">
                        Paid from <Link :href="`/finance/fleet/${holding.payment_account_id}`" class="font-medium text-fin-green-600 hover:underline">{{ holding.payment_account_name }}</Link>:
                        its cash on hand on Month at a Glance drops by each statement on its due date.
                    </p>
                </dl>
            </Card>
        </div>

        <CardRewardForm :open="rewardForm.open" :card="holding" :reward="rewardForm.reward" @close="rewardForm.open = false" />
        <CardFeeForm :open="feeForm.open" :card="holding" :fee="feeForm.fee" @close="feeForm.open = false" />
    </div>
</template>
