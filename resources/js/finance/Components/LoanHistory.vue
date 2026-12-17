<script setup>
import { Link } from '@inertiajs/vue3';
import { IconHistory, IconPencil, IconRefresh } from '@tabler/icons-vue';
import { computed } from 'vue';
import Card from './Card.vue';
import { asDate, asMonth, duration, money, moneyExact, percent } from '../lib/format';

/**
 * A loan from today back to the day it closed, newest first: each refinance,
 * each change of escrow that did not come with one, and the loan as it was
 * taken out.
 *
 * Given `loans`, as a flotilla's page does, it lists each with what it is
 * today above its own history. A loan's own page has that already, and gives
 * the history alone.
 */
const props = defineProps({
    // As LoanHistory gives it, each entry marked by its `kind`.
    history: { type: Array, required: true },
    // The loans, as their holding props; null leaves them out.
    loans: { type: Array, default: null },
});

const emit = defineEmits(['edit-loan', 'refinance', 'edit-refinance', 'edit-escrow']);

const sections = computed(() => (props.loans
    ? props.loans.map((loan) => ({ key: loan.id, loan, entries: props.history.filter((entry) => entry.holding_id === loan.id) }))
    : [{ key: 'all', loan: null, entries: props.history }]));

const edit = (entry) => {
    if (entry.kind === 'refinance') emit('edit-refinance', entry);
    else if (entry.kind === 'escrow') emit('edit-escrow', entry.holding_id);
    else emit('edit-loan', entry.holding_id);
};

const editLabel = (entry) => ({
    original: `Edit the original loan of ${entry.loan_name}`,
    refinance: `Edit the refinance of ${entry.on}`,
    escrow: `Edit the escrow from ${entry.on}`,
})[entry.kind];
</script>

<template>
    <Card title="Loan history" subtitle="From the day each loan closed. Payments, the rental interest deduction and the At a glance pages follow it month by month." flush>
        <template #actions><slot name="actions" /></template>

        <p v-if="!sections.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">No loans. Owned outright.</p>

        <section v-for="{ key, loan, entries } in sections" :key="key" :aria-label="loan?.name">
            <div v-if="loan" class="flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-fin-grey-200 px-5 py-4">
                <div class="min-w-[14rem] flex-1">
                    <Link :href="`/finance/fleet/${loan.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ loan.name }}</Link>
                    <span class="block text-xs text-fin-grey-500">
                        {{ loan.type_label }}<template v-if="loan.institution"> · {{ loan.institution }}</template>
                        <template v-if="loan.credit_limit !== null"> · {{ money(loan.available_credit) }} available</template>
                        <template v-if="loan.payment_account_name"> · paid from {{ loan.payment_account_name }}</template>
                        <template v-if="loan.payoff"> · {{ loan.payoff.on ? `paid off ${asMonth(loan.payoff.on)}` : 'never paid off at this payment' }}</template>
                    </span>
                </div>
                <div class="text-right text-sm">
                    <span class="text-fin-charcoal">{{ percent(loan.expected_rate) }}</span>
                    <span class="block text-xs text-fin-grey-500">rate</span>
                </div>
                <div class="text-right text-sm">
                    <span class="text-fin-charcoal">{{ loan.payment ? moneyExact(loan.payment) : '—' }}</span>
                    <span class="block text-xs text-fin-grey-500">{{ loan.escrow ? `a month, ${moneyExact(loan.escrow)} of it escrow` : 'a month' }}</span>
                </div>
                <div class="text-right text-sm">
                    <span class="font-medium text-fin-red-600">{{ money(loan.value) }}</span>
                    <span class="block text-xs text-fin-grey-500">owed</span>
                </div>
                <div class="whitespace-nowrap">
                    <button v-if="loan.has_escrow" type="button" class="fin-icon-btn" :aria-label="`Escrow history of ${loan.name}`" title="Escrow history" @click="emit('edit-escrow', loan.id)"><IconHistory :size="16" /></button>
                    <button type="button" class="fin-icon-btn" :aria-label="`Refinance ${loan.name}`" title="Record a refinance" @click="emit('refinance', loan.id)"><IconRefresh :size="16" /></button>
                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${loan.name}`" title="Edit the loan" @click="emit('edit-loan', loan.id)"><IconPencil :size="16" /></button>
                </div>
            </div>

            <div v-if="entries.length" class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                            <th class="px-5 py-2 font-medium">When</th>
                            <th class="px-3 py-2 font-medium">What changed</th>
                            <th class="px-3 py-2 text-right font-medium">Borrowed</th>
                            <th class="px-3 py-2 text-right font-medium">Cash out</th>
                            <th class="py-2 pr-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="entry in entries" :key="`${entry.kind}-${entry.on}`" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                            <td class="px-5 py-3">
                                <span v-if="entry.on" class="font-medium text-fin-black">{{ entry.kind === 'escrow' ? asMonth(entry.on) : asDate(entry.on) }}</span>
                                <button v-else type="button" class="font-medium text-fin-green-600 hover:underline" @click="edit(entry)">Add the closing date</button>
                                <span v-if="entry.first_payment_on" class="block text-xs text-fin-grey-500">first payment {{ asMonth(entry.first_payment_on) }}</span>
                            </td>

                            <td v-if="entry.kind === 'escrow'" class="px-3 py-3 text-fin-grey-600" colspan="3">
                                Escrow, {{ moneyExact(entry.old_escrow) }} → {{ moneyExact(entry.new_escrow) }}
                                <span class="block text-xs text-fin-grey-500">{{ moneyExact(entry.payment) }} a month in all</span>
                            </td>
                            <template v-else>
                                <td v-if="entry.kind === 'refinance'" class="px-3 py-3 text-fin-grey-600">
                                    Refinanced, {{ percent(entry.old_rate) }} → {{ percent(entry.new_rate) }}
                                    <span class="block text-xs text-fin-grey-500">{{ moneyExact(entry.old_payment) }} → {{ moneyExact(entry.new_payment) }} principal and interest</span>
                                    <span v-if="entry.old_escrow || entry.new_escrow" class="block text-xs text-fin-grey-500">{{ moneyExact(entry.old_escrow) }} → {{ moneyExact(entry.new_escrow) }} escrow</span>
                                </td>
                                <td v-else class="px-3 py-3 text-fin-grey-600">
                                    Original loan, {{ percent(entry.rate) }}
                                    <span class="block text-xs text-fin-grey-500">{{ moneyExact(entry.payment) }} principal and interest</span>
                                    <span v-if="entry.escrow" class="block text-xs text-fin-grey-500">{{ moneyExact(entry.escrow) }} escrow</span>
                                </td>

                                <td class="px-3 py-3 text-right text-fin-grey-600">
                                    {{ entry.amount === null ? '—' : money(entry.amount) }}
                                    <span v-if="entry.term_months" class="block text-xs text-fin-grey-500">over {{ duration(entry.term_months) }}</span>
                                    <span v-if="entry.kind === 'refinance'" class="block text-xs text-fin-grey-500">paid off {{ money(entry.payoff_amount) }}</span>
                                </td>
                                <td class="px-3 py-3 text-right">
                                    <template v-if="entry.cash_out > 0">
                                        <span class="font-medium text-fin-black">{{ money(entry.cash_out) }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ entry.cash_out_rental_percent }}% to the property<template v-if="entry.account_name"> · into {{ entry.account_name }}</template></span>
                                    </template>
                                    <span v-else class="text-fin-grey-400">—</span>
                                </td>
                            </template>

                            <td class="py-3 pr-3 text-right">
                                <button type="button" class="fin-icon-btn" :aria-label="editLabel(entry)" @click="edit(entry)"><IconPencil :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </Card>
</template>
