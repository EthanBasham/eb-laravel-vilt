<script setup>
import { computed } from 'vue';
import Field from './Field.vue';
import { useToolQuery } from '../composables/useToolQuery';
import { asDate, asMonth, duration, money, moneyExact, percent } from '../lib/format';

/**
 * Under a loan's figures: where its next payment goes, how far it is paid
 * down, and what paying more a month would do. Every figure is LoanBoard's;
 * typing an extra amount asks it again.
 */
const props = defineProps({
    holding: { type: Object, required: true },
    loan: { type: Object, required: true },
});

const params = useToolQuery({ extra: props.loan.extra?.amount ?? 0 }, { only: ['loan'] });

const parts = computed(() => {
    const next = props.loan.next_payment;

    return next ? [
        { label: 'Interest', amount: next.interest, color: 'bg-fin-chart-5' },
        { label: 'Principal', amount: next.principal, color: 'bg-fin-green-500' },
        { label: 'Escrow', amount: next.escrow, color: 'bg-fin-grey-400' },
    ].filter(({ label, amount }) => amount > 0 || label !== 'Escrow') : [];
});
</script>

<template>
    <div class="grid gap-x-10 gap-y-6 md:grid-cols-2 xl:grid-cols-3">
        <section v-if="loan.next_payment" aria-labelledby="next-payment">
            <h3 id="next-payment" class="text-xs font-medium text-fin-grey-500">{{ asDate(loan.next_payment.month, { month: 'long' }) }}'s payment</h3>
            <div class="mt-3 flex h-2.5 gap-0.5 overflow-hidden rounded-full" aria-hidden="true">
                <span v-for="part in parts" :key="part.label" :class="part.color" :style="{ flex: `${part.amount} 0 0px` }" />
            </div>
            <dl class="mt-2 text-sm">
                <div v-for="part in parts" :key="part.label" class="flex items-center gap-2 py-1">
                    <span class="h-2.5 w-2.5 rounded-sm" :class="part.color" aria-hidden="true" />
                    <dt class="flex-1 text-fin-black">{{ part.label }}</dt>
                    <dd class="font-medium text-fin-black">{{ moneyExact(part.amount) }}</dd>
                </div>
            </dl>
            <p v-if="loan.next_payment.unpaid_interest > 0" class="mt-1 text-xs text-fin-red-600">
                {{ moneyExact(loan.next_payment.unpaid_interest) }} of interest is left over and added to the loan.
            </p>
        </section>

        <section aria-labelledby="loan-progress">
            <h3 id="loan-progress" class="text-xs font-medium text-fin-grey-500">Progress</h3>
            <template v-if="loan.progress">
                <div class="mt-2.5 flex justify-between gap-3 text-sm">
                    <span class="text-fin-black">{{ money(loan.progress.paid) }} paid off</span>
                    <span class="text-fin-grey-600">{{ money(holding.value) }} to go</span>
                </div>
                <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-fin-grey-100">
                    <div class="h-full rounded-full bg-fin-green-500" :style="{ width: `${loan.progress.percent}%` }" />
                </div>
                <p class="mt-2 text-xs text-fin-grey-600">
                    {{ percent(loan.progress.percent, 1) }} of {{ money(loan.progress.borrowed) }}<template v-if="loan.progress.is_refinanced">, since the last refinance</template>.
                    <template v-if="loan.progress.payments_made !== null && loan.progress.term_months">{{ loan.progress.payments_made }} of {{ loan.progress.term_months }} payments made.</template>
                </p>
            </template>
            <p v-else class="mt-2 text-sm text-fin-grey-500">
                {{ holding.has_loan_records ? 'Add what was borrowed to the original loan, below, to see how far it is paid down.' : 'It can be borrowed from again, so there is no set amount to pay down.' }}
            </p>
        </section>

        <section v-if="loan.extra" aria-labelledby="loan-extra" class="md:col-span-2 xl:col-span-1">
            <h3 id="loan-extra" class="text-xs font-medium text-fin-grey-500">What if you paid more?</h3>
            <Field class="mt-2 max-w-44" label="Extra a month" prefix="$">
                <input v-model="params.extra" type="number" min="0" step="any">
            </Field>
            <dl class="mt-2 text-sm" aria-live="polite">
                <div class="flex justify-between gap-3 py-1">
                    <dt class="text-fin-black">Paid off</dt>
                    <dd class="font-medium text-fin-black">{{ loan.extra.on ? asMonth(loan.extra.on) : 'Never at this payment' }}</dd>
                </div>
                <template v-if="loan.extra.months_sooner !== null">
                    <div class="flex justify-between gap-3 py-1">
                        <dt class="text-fin-black">Sooner by</dt>
                        <dd class="font-medium text-fin-black">{{ duration(loan.extra.months_sooner) }}</dd>
                    </div>
                    <div class="flex justify-between gap-3 py-1">
                        <dt class="text-fin-black">Interest saved</dt>
                        <dd class="font-medium text-fin-green-600">{{ money(loan.extra.interest_saved) }}</dd>
                    </div>
                </template>
            </dl>
        </section>
    </div>
</template>
