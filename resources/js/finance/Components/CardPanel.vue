<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconAlertTriangle, IconCreditCardOff, IconPlus, IconSwitchHorizontal } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from './Card.vue';
import MakeExpenseDialog from './MakeExpenseDialog.vue';
import NeedWantMark from './NeedWantMark.vue';
import { asDate, money, moneyExact, percent } from '../lib/format';

/**
 * The detail of a credit card's page, under its CardSummary: what is charged
 * to it (against this statement's charges, on a card matched to a bank),
 * what could earn more on it, and its next statements with what autopay
 * takes for them. Every figure is CardBoard's.
 */
const props = defineProps({
    holding: { type: Object, required: true },
    card: { type: Object, required: true },
});

const emit = defineEmits(['edit-flow']);

// The expense being moved here, so a second click can't send another.
const charging = ref(null);

const chargeHere = (suggestion) => router.post(`/finance/fleet/${props.holding.id}/charges`, { flow_id: suggestion.flow_id }, {
    preserveScroll: true,
    onStart: () => { charging.value = suggestion.flow_id; },
    onFinish: () => { charging.value = null; },
});

// An expense that can't go on any card, or can after all.
const exclude = (suggestion) => router.post(`/finance/flows/${suggestion.flow_id}/card-exclusion`, {}, { preserveScroll: true });
const bringBack = (suggestion) => router.delete(`/finance/flows/${suggestion.flow_id}/card-exclusion`, { preserveScroll: true });
const hasSuggestions = computed(() => props.card.suggestions.length + props.card.excluded_suggestions.length > 0);

// Every charge the bank has for it is on this card: it earns this already, and only its Paid from is behind.
const isChargedHere = (suggestion) => !suggestion.is_on_card && Boolean(suggestion.evidence?.is_all_here);

// One already on this card only has a better category to move to.
const chargeLabel = (suggestion) => {
    if (suggestion.is_on_card) return `Switch to ${suggestion.best_reward_name}`;

    return isChargedHere(suggestion) ? `Set Paid from to ${props.holding.name}` : `Add to ${props.holding.name}`;
};

const grades = {
    excellent: { class: 'bg-fin-green-100 text-fin-green-700' },
    good: { class: 'bg-fin-gold-100 text-fin-gold-600' },
    high: { class: 'bg-fin-red-100 text-fin-red-600' },
};

const dayOfMonth = (date) => asDate(date, { month: 'short', day: 'numeric' });

// This statement so far, from the bank; null on a card not matched to one.
const activity = computed(() => props.card.activity);
const hasCharges = computed(() => Boolean(activity.value && (activity.value.others.length || activity.value.unplanned.length)));
const chargedSubtitle = computed(() => (activity.value
    ? `This statement, ${dayOfMonth(activity.value.opens_on)} to ${dayOfMonth(activity.value.closes_on)}, against what you planned. Expenses with no set day are spread over each month's days.`
    : 'Recurring expenses paid with it, and what each earns back. Charge one here from its own form: Paid from → this card.'));

// How an expense's charges stand against its plan. Within a dollar is on it.
const noteOn = (figures) => {
    const quiet = 'text-fin-grey-500';

    if (!figures) return { text: '', tone: quiet };

    const left = figures.planned - figures.spent;

    if (left <= -1) return { text: `${money(-left)} over`, tone: 'text-fin-red-600' };
    if (left >= 1) return { text: `${money(left)} left`, tone: quiet };

    return { text: figures.last_on ? `Charged ${dayOfMonth(figures.last_on)}` : '', tone: quiet };
};

// The charge being made an expense of.
const making = ref(null);
</script>

<template>
    <div class="flex flex-col gap-5">
        <p v-if="card.is_carrying" class="flex items-start gap-2 rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal" role="status">
            <IconAlertTriangle :size="18" class="mt-0.5 shrink-0 text-fin-gold-600" aria-hidden="true" />
            <span>
                More is charged to this card each month than is paid on it, so the projections carry the difference as debt at {{ percent(holding.annual_rate) }}.
                Turn on autopay of the statement balance — edit the card — to pay each statement in full from an account.
            </span>
        </p>

        <div class="grid gap-5 xl:grid-cols-3">
            <Card class="min-w-0 self-start" :class="hasSuggestions ? 'xl:col-span-2' : 'xl:col-span-3'" title="Charged to this card" :subtitle="chargedSubtitle" flush>
                <p v-if="!card.rows.length && !hasCharges" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
                    Nothing yet. Edit an expense on Income &amp; expenses or Household expenses and choose this card under "Paid from".
                </p>
                <div v-else-if="!activity" class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Expense</th>
                                <th class="px-3 py-2.5 text-right font-medium">Per month</th>
                                <th class="px-3 py-2.5 font-medium">Earns</th>
                                <th class="px-3 py-2.5 text-right font-medium">Cashback</th>
                                <th class="px-5 py-2.5 text-right font-medium">A year</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in card.rows" :key="row.id" class="border-b border-fin-grey-100 last:border-0">
                                <td class="px-5 py-3">
                                    <NeedWantMark :essential="row.flow.is_essential" class="mr-2" />
                                    <button type="button" class="text-left font-medium text-fin-black hover:text-fin-green-600 hover:underline" @click="emit('edit-flow', row.flow)">{{ row.name }}</button>
                                    <span class="block text-xs text-fin-grey-500">{{ row.category_label }}<template v-if="row.parent_name"> · in <Link href="/finance/cashflow/household" class="text-fin-green-600 hover:underline">{{ row.parent_name }}</Link></template></span>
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
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Expense</th>
                                <th class="hidden px-3 py-2.5 text-right font-medium sm:table-cell">Monthly plan</th>
                                <th class="px-5 py-2.5 text-right font-medium sm:px-3">This statement</th>
                                <th class="hidden px-3 py-2.5 font-medium sm:table-cell">Earns</th>
                                <th class="hidden px-5 py-2.5 text-right font-medium sm:table-cell">Cashback</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in card.rows" :key="row.id" class="border-b border-fin-grey-100">
                                <td class="px-5 py-3">
                                    <NeedWantMark :essential="row.flow.is_essential" class="mr-2" />
                                    <button type="button" class="text-left font-medium text-fin-black hover:text-fin-green-600 hover:underline" @click="emit('edit-flow', row.flow)">{{ row.name }}</button>
                                    <span class="block text-xs text-fin-grey-500">{{ row.category_label }}<template v-if="row.parent_name"> · in <Link href="/finance/cashflow/household" class="text-fin-green-600 hover:underline">{{ row.parent_name }}</Link></template></span>
                                    <span class="block text-xs text-fin-green-600 sm:hidden">{{ percent(row.effective_percent) }}, {{ moneyExact(row.monthly_cashback) }} back a month</span>
                                </td>
                                <td class="hidden px-3 py-3 text-right text-fin-grey-600 sm:table-cell">{{ activity.expenses[row.id]?.monthly ? moneyExact(activity.expenses[row.id].monthly) : '—' }}</td>
                                <td class="px-5 py-3 text-right sm:px-3">
                                    <span class="font-medium text-fin-black">{{ moneyExact(activity.expenses[row.id]?.spent ?? 0) }}</span>
                                    <span v-if="activity.expenses[row.id]?.planned" class="block text-xs text-fin-grey-500 sm:ml-1 sm:inline">of {{ moneyExact(activity.expenses[row.id].planned) }}</span>
                                    <span class="block text-xs" :class="noteOn(activity.expenses[row.id]).tone">{{ noteOn(activity.expenses[row.id]).text }}</span>
                                </td>
                                <td class="hidden px-3 py-3 sm:table-cell">
                                    <span class="whitespace-nowrap font-medium text-fin-black">{{ percent(row.effective_percent) }}</span>
                                    <span v-if="row.card_reward_name" class="ml-1.5 whitespace-nowrap rounded-full bg-fin-green-100 px-2 py-0.5 text-[11px] text-fin-green-700">{{ row.card_reward_name }}</span>
                                    <span v-if="row.is_capped" class="block text-[11px] text-fin-grey-500">{{ percent(row.cashback_percent) }} until the cap</span>
                                </td>
                                <td class="hidden px-5 py-3 text-right font-medium text-fin-green-600 sm:table-cell">{{ moneyExact(row.monthly_cashback) }}</td>
                            </tr>
                            <tr v-for="other in activity.others" :key="`other-${other.id}`" class="border-b border-fin-grey-100">
                                <td class="px-5 py-3">
                                    <span class="font-medium text-fin-black">{{ other.name }}</span>
                                    <span class="block text-xs text-fin-grey-500">{{ other.kind }}</span>
                                </td>
                                <td class="hidden px-3 py-3 text-right text-fin-grey-600 sm:table-cell">{{ other.monthly ? moneyExact(other.monthly) : '—' }}</td>
                                <td class="px-5 py-3 text-right sm:px-3">
                                    <span class="font-medium text-fin-black">{{ moneyExact(other.spent) }}</span>
                                    <span v-if="other.planned" class="block text-xs text-fin-grey-500 sm:ml-1 sm:inline">of {{ moneyExact(other.planned) }}</span>
                                    <span class="block text-xs" :class="noteOn(other).tone">{{ noteOn(other).text }}</span>
                                </td>
                                <td colspan="2" class="hidden sm:table-cell" />
                            </tr>
                            <template v-if="activity.unplanned.length">
                                <tr class="border-b border-fin-grey-100 bg-fin-gold-100">
                                    <th colspan="5" scope="colgroup" class="px-5 py-2 text-left text-xs font-medium text-fin-charcoal">
                                        Not planned on this card: {{ activity.unplanned.length }} {{ activity.unplanned.length === 1 ? 'charge' : 'charges' }}, {{ moneyExact(activity.unplanned_total) }}
                                    </th>
                                </tr>
                                <tr v-for="(charge, index) in activity.unplanned" :key="`charge-${charge.id}-${index}`" class="border-b border-fin-grey-100">
                                    <td class="px-5 py-3">
                                        <span class="font-medium text-fin-black">{{ charge.merchant }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ dayOfMonth(charge.on) }}<template v-if="charge.flow_name"> · for {{ charge.flow_name }}</template></span>
                                    </td>
                                    <td class="hidden px-3 py-3 text-right text-fin-grey-500 sm:table-cell">—</td>
                                    <td class="px-5 py-3 text-right font-medium text-fin-black sm:px-3">
                                        {{ moneyExact(charge.amount) }}
                                        <button v-if="charge.can_add" type="button" class="mt-0.5 ml-auto block text-xs text-fin-green-600 hover:underline sm:hidden" :aria-label="`Add ${charge.merchant} to plan`" @click="making = charge">Add to plan</button>
                                    </td>
                                    <td colspan="2" class="hidden px-5 py-3 text-right sm:table-cell">
                                        <button v-if="charge.can_add" type="button" class="fin-btn fin-btn-quiet" :aria-label="`Add ${charge.merchant} to plan`" @click="making = charge">Add to plan</button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                <td class="px-5 py-3 font-medium text-fin-black">Total</td>
                                <td class="hidden px-3 py-3 text-right font-semibold text-fin-black sm:table-cell">{{ moneyExact(activity.monthly) }}</td>
                                <td class="px-5 py-3 text-right font-semibold text-fin-black sm:px-3">
                                    {{ moneyExact(activity.spent) }}
                                    <span class="block text-xs font-normal text-fin-grey-500 sm:ml-1 sm:inline">of {{ moneyExact(activity.planned) }}</span>
                                </td>
                                <td class="hidden px-3 py-3 text-fin-grey-600 sm:table-cell">{{ card.effective_rate === null ? '—' : percent(card.effective_rate) }}</td>
                                <td class="hidden px-5 py-3 text-right font-semibold text-fin-green-600 sm:table-cell">{{ moneyExact(card.monthly_cashback) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </Card>

            <!-- As tall as its own rows, up to the height of the charges beside it or 500px, whichever is more.
                 The inner column is that limit and the card shrinks within it. max-h-max only stops the column
                 reserving 500px for a short list, so a browser without it still gets a card that fits its rows. -->
            <div v-if="hasSuggestions" class="flex min-w-0 flex-col">
                <div class="flex max-h-max min-h-0 grow basis-[500px] flex-col">
                    <Card class="min-h-0" title="Could earn more here" subtitle="Expenses whose category this card pays more on than they earn now. Before any cap." flush fill>
                        <div class="min-h-0 overflow-y-auto">
                            <p v-if="!card.suggestions.length" class="border-t border-fin-grey-100 px-5 py-4 text-sm text-fin-grey-500">Nothing right now.</p>
                            <ul v-else>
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
                                    <button
                                        v-if="!suggestion.card_name" type="button" class="fin-icon-btn -ml-2 shrink-0"
                                        title="Can't go on a card" :aria-label="`${suggestion.name}: can't go on a card`" @click="exclude(suggestion)"
                                    >
                                        <IconCreditCardOff :size="16" />
                                    </button>
                                </li>
                            </ul>
                            <details v-if="card.excluded_suggestions.length" class="border-t border-fin-grey-100 px-5 py-3 text-xs text-fin-grey-600">
                                <summary class="cursor-pointer">{{ card.excluded_suggestions.length }} can't go on a card</summary>
                                <ul class="mt-1">
                                    <li v-for="suggestion in card.excluded_suggestions" :key="suggestion.flow_id" class="flex items-center justify-between gap-3 py-1">
                                        <span class="min-w-0 text-fin-black">{{ suggestion.name }}</span>
                                        <button type="button" class="shrink-0 font-medium text-fin-green-600 hover:underline" :aria-label="`Bring back ${suggestion.name}`" @click="bringBack(suggestion)">Bring back</button>
                                    </li>
                                </ul>
                            </details>
                        </div>
                    </Card>
                </div>
            </div>
        </div>

        <Card class="min-w-0" title="Statements" flush>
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

        <MakeExpenseDialog :open="making !== null" :charge="making" @close="making = null" />
    </div>
</template>
