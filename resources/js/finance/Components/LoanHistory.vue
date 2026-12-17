<script setup>
import { IconPencil } from '@tabler/icons-vue';
import Card from './Card.vue';
import { asDate, asMonth, money, moneyExact, percent } from '../lib/format';

/**
 * What has changed about a loan, or a flotilla's loans, newest first: each
 * refinance, and each change of escrow that did not come with one.
 */
defineProps({
    // As LoanHistory gives it, each entry marked by its `kind`.
    history: { type: Array, required: true },
    // Name the loan on each entry: where there can be more than one.
    showLoan: { type: Boolean, default: false },
});

const emit = defineEmits(['edit-refinance', 'edit-escrow']);
</script>

<template>
    <Card title="Loan history" subtitle="Refinances and escrow changes. Payments, the rental interest deduction and the At a glance pages follow it month by month." flush>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                        <th class="px-5 py-2 font-medium">When</th>
                        <th class="px-3 py-2 font-medium">What changed</th>
                        <th class="px-3 py-2 text-right font-medium">Paid off → new loan</th>
                        <th class="px-3 py-2 text-right font-medium">Cash out</th>
                        <th class="py-2 pr-3"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="entry in history" :key="`${entry.kind}-${entry.holding_id}-${entry.on}`" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                        <td class="px-5 py-3">
                            <span class="font-medium text-fin-black">{{ entry.kind === 'refinance' ? asDate(entry.on) : asMonth(entry.on) }}</span>
                            <span class="block text-xs text-fin-grey-500">
                                {{ [showLoan ? entry.loan_name : null, entry.kind === 'refinance' ? `first payment ${asMonth(entry.first_payment_on)}` : null].filter(Boolean).join(' · ') }}
                            </span>
                        </td>
                        <template v-if="entry.kind === 'refinance'">
                            <td class="px-3 py-3 text-fin-grey-600">
                                Refinanced, {{ percent(entry.old_rate) }} → {{ percent(entry.new_rate) }}
                                <span class="block text-xs text-fin-grey-500">{{ moneyExact(entry.old_payment) }} → {{ moneyExact(entry.new_payment) }} principal and interest</span>
                                <span v-if="entry.old_escrow || entry.new_escrow" class="block text-xs text-fin-grey-500">{{ moneyExact(entry.old_escrow) }} → {{ moneyExact(entry.new_escrow) }} escrow</span>
                            </td>
                            <td class="px-3 py-3 text-right text-fin-grey-600">{{ money(entry.payoff_amount) }} → {{ money(entry.new_amount) }}</td>
                            <td class="px-3 py-3 text-right">
                                <template v-if="entry.cash_out > 0">
                                    <span class="font-medium text-fin-black">{{ money(entry.cash_out) }}</span>
                                    <span class="block text-xs text-fin-grey-500">{{ entry.cash_out_rental_percent }}% to the property<template v-if="entry.account_name"> · into {{ entry.account_name }}</template></span>
                                </template>
                                <span v-else class="text-fin-grey-400">—</span>
                            </td>
                        </template>
                        <td v-else class="px-3 py-3 text-fin-grey-600" colspan="3">
                            Escrow, {{ moneyExact(entry.old_escrow) }} → {{ moneyExact(entry.new_escrow) }}
                            <span class="block text-xs text-fin-grey-500">{{ moneyExact(entry.payment) }} a month in all</span>
                        </td>
                        <td class="py-3 pr-3 text-right">
                            <button v-if="entry.kind === 'refinance'" type="button" class="fin-icon-btn" :aria-label="`Edit the refinance of ${entry.on}`" @click="emit('edit-refinance', entry)"><IconPencil :size="16" /></button>
                            <button v-else type="button" class="fin-icon-btn" :aria-label="`Edit the escrow from ${entry.on}`" @click="emit('edit-escrow', entry)"><IconPencil :size="16" /></button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Card>
</template>
