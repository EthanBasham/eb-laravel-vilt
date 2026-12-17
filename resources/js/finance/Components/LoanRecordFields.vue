<script setup>
import { computed, watch } from 'vue';
import Field from './Field.vue';
import { balanceWarning, firstPaymentAfter, paymentWarning } from '../lib/loan';

/**
 * The rest of a loan's latest record, on the form of the loan itself: when it
 * closed and was first paid, and how much was borrowed for how long. Typed
 * into the form object given, which also carries the balance, rate and
 * payment these are checked against.
 */
const props = defineProps({
    // The part of the form the loan's fields are on.
    loan: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    // What its errors are keyed under: 'loan.' on a form that nests it.
    prefix: { type: String, default: '' },
    // Its latest record is a refinance, whose dates and amount can't be blank.
    refinanced: { type: Boolean, default: false },
});

const error = (field) => props.errors[`${props.prefix}${field}`];

// Moving the closing date moves the first payment with it, until it is set by hand.
watch(() => props.loan.closed_on, (closedOn, previous) => {
    if (closedOn && (!props.loan.first_payment_on || (previous && props.loan.first_payment_on === firstPaymentAfter(previous)))) {
        props.loan.first_payment_on = firstPaymentAfter(closedOn);
    }
});

const warnings = computed(() => {
    const terms = {
        amount: props.loan.amount,
        rate: props.loan.annual_rate,
        months: props.loan.term_months,
        payment: props.loan.monthly_contribution,
        firstPaymentOn: props.loan.first_payment_on,
        balance: props.loan.balance,
    };

    return [paymentWarning(terms), balanceWarning(terms)].filter(Boolean);
});
</script>

<template>
    <fieldset class="flex flex-col gap-3">
        <legend class="mb-2 text-xs font-semibold uppercase tracking-wide text-fin-grey-500">{{ refinanced ? 'Latest refinance' : 'Original loan' }}</legend>
        <div class="grid gap-4 sm:grid-cols-2">
            <Field label="Closed on" :error="error('closed_on')">
                <input v-model="loan.closed_on" type="date" :required="refinanced">
            </Field>
            <Field label="First payment" :error="error('first_payment_on')">
                <input v-model="loan.first_payment_on" type="date" :required="refinanced">
            </Field>
            <Field label="Amount borrowed" prefix="$" :error="error('amount')">
                <input v-model.number="loan.amount" type="number" min="0" step="0.01" :required="refinanced">
            </Field>
            <Field label="Term" suffix="mo" hint="360 is 30 years." :error="error('term_months')">
                <input v-model.number="loan.term_months" type="number" min="1" max="600" step="1">
            </Field>
        </div>
        <p v-for="warning in warnings" :key="warning" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-xs text-fin-charcoal" role="status">{{ warning }}</p>
    </fieldset>
</template>
