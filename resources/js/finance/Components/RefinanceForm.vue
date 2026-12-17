<script setup>
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import { moneyExact, percent } from '../lib/format';
import { balanceAfter, levelPayment, paymentsDue } from '../lib/loan';

/**
 * Record or edit a loan's refinance: what the loan was before it closed,
 * and what the refinance did. For the loan's latest, the new rate and
 * payment become the loan's own; an earlier one's are the next one's old
 * terms, so they are not asked for.
 *
 * The payment and what is owed today are worked out from the rest until
 * they are typed over, and the form says so when the figures don't agree: a
 * mistyped amount is far likelier than an odd loan.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The loan refinanced, as its holding props.
    loan: { type: Object, default: null },
    // The refinance being edited, or null to record one.
    refinance: { type: Object, default: null },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const isoDate = (date) => date.toISOString().slice(0, 10);
const today = () => isoDate(new Date());
// A first payment is usually due on the 1st of the second month after closing.
const firstPaymentAfter = (closedOn) => {
    const [year, month] = closedOn.split('-').map(Number);

    return isoDate(new Date(Date.UTC(year, month + 1, 1)));
};

const form = useForm(() => ({
    closed_on: today(),
    first_payment_on: firstPaymentAfter(today()),
    old_rate: null,
    old_payment: null,
    payoff_amount: null,
    new_amount: null,
    new_rate: null,
    new_payment: null,
    new_escrow: null,
    new_balance: null,
    term_months: 360,
    cash_out: 0,
    cash_out_rental_percent: 100,
    loan_costs: 0,
    account_id: null,
    notes: '',
}));

// Where cash taken out can be paid in.
const accounts = computed(() => (usePage().props.accounts ?? []).filter((account) => account.holds_cash));
const hasEscrow = computed(() => Boolean(props.loan?.has_escrow));
const newTotal = computed(() => (Number(form.new_payment) || 0) + (Number(form.new_escrow) || 0));
const asksNewTerms = computed(() => !props.refinance || props.refinance.is_latest);

// What the figures come to, for a new refinance's payment and balance to
// follow and for either to be checked against.
const expectedPayment = computed(() => levelPayment(Number(form.new_amount), form.new_rate, Number(form.term_months)));
const paymentsMade = computed(() => paymentsDue(form.first_payment_on));
const expectedBalance = computed(() => (form.new_amount ? balanceAfter(form.new_amount, form.new_rate, form.new_payment, paymentsMade.value) : null));

// Which of the two have been typed over, and so stop following.
const typed = ref({ payment: false, balance: false });

watch([expectedPayment, typed], () => { if (props.open && !typed.value.payment) form.new_payment = expectedPayment.value; });
watch([expectedBalance, typed], () => { if (props.open && !typed.value.balance) form.new_balance = expectedBalance.value; });

// A few cents is rounding; a dollar is a figure that is wrong somewhere.
const paymentWarning = computed(() => (asksNewTerms.value && expectedPayment.value && form.new_payment && Math.abs(form.new_payment - expectedPayment.value) > 1
    ? `${moneyExact(form.new_amount)} at ${percent(form.new_rate, 3)} over ${form.term_months} months is ${moneyExact(expectedPayment.value)} a month, not ${moneyExact(form.new_payment)}. Check the amount, rate and term.`
    : ''));
// Money paid ahead makes the balance lower, so only more owed is odd.
const balanceWarning = computed(() => (asksNewTerms.value && expectedBalance.value !== null && form.new_balance !== null && form.new_balance - expectedBalance.value > 100
    ? `After ${paymentsMade.value} payments about ${moneyExact(expectedBalance.value)} should be owed, less than the ${moneyExact(form.new_balance)} here. Check the new loan amount.`
    : ''));

watch(() => props.open, (open) => {
    if (!open) return;

    // One already recorded keeps what it was given.
    typed.value = { payment: Boolean(props.refinance), balance: Boolean(props.refinance) };

    form.clearErrors();
    form.reset();

    if (props.refinance) {
        Object.keys(form.data()).forEach((key) => {
            if (props.refinance[key] !== undefined && props.refinance[key] !== null) form[key] = props.refinance[key];
        });
        form.new_balance = props.loan?.balance ?? null;

        return;
    }

    // Today's terms are the likeliest "before" when it has not been entered yet.
    form.old_rate = props.loan?.annual_rate ?? null;
    form.old_payment = props.loan?.monthly_contribution ?? null;
    form.payoff_amount = props.loan?.balance ?? null;
    form.new_rate = props.loan?.annual_rate ?? null;
    form.new_escrow = props.loan?.escrow ?? null;
}, { immediate: true });

// Moving the closing date moves the first payment with it, until it is set by hand.
watch(() => form.closed_on, (closedOn, previous) => {
    if (closedOn && previous && form.first_payment_on === firstPaymentAfter(previous)) {
        form.first_payment_on = firstPaymentAfter(closedOn);
    }
});

const suggestedAmount = computed(() => (Number(form.payoff_amount) || 0) + (Number(form.cash_out) || 0));

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };
    const data = form.transform((values) => (asksNewTerms.value
        ? { ...values, new_escrow: hasEscrow.value ? values.new_escrow || 0 : null }
        : { ...values, new_rate: null, new_payment: null, new_escrow: null, new_balance: null }));

    if (props.refinance) {
        data.patch(`/finance/refinances/${props.refinance.id}`, options);
    } else {
        data.post(`/finance/fleet/${props.loan.id}/refinances`, options);
    }
};

const remove = () => {
    const restores = props.refinance.is_latest ? ` The loan goes back to ${percent(props.refinance.old_rate, 3)} and ${moneyExact(props.refinance.old_payment)} a month, and its balance to what it would be.` : '';

    if (!window.confirm(`Remove this refinance?${restores}`)) return;

    router.delete(`/finance/refinances/${props.refinance.id}`, { preserveScroll: true, onSuccess: () => dialog.value?.close() });
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="refinance ? 'Edit refinance' : `Refinance ${loan?.name ?? 'loan'}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Closed on" :error="form.errors.closed_on">
                    <input v-model="form.closed_on" type="date" required>
                </Field>
                <Field label="First payment on the new loan" hint="Months between have no payment." :error="form.errors.first_payment_on">
                    <input v-model="form.first_payment_on" type="date" required>
                </Field>
            </div>

            <fieldset class="flex flex-col gap-3">
                <legend class="mb-2 text-xs font-semibold uppercase tracking-wide text-fin-grey-500">Before</legend>
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Rate" suffix="%" :error="form.errors.old_rate">
                        <input v-model.number="form.old_rate" type="number" min="0" max="100" step="0.001" required>
                    </Field>
                    <Field label="Principal and interest" prefix="$" hint="A month, without escrow." :error="form.errors.old_payment">
                        <input v-model.number="form.old_payment" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Paid off" prefix="$" hint="What was owed at closing." :error="form.errors.payoff_amount">
                        <input v-model.number="form.payoff_amount" type="number" min="0" step="0.01" required>
                    </Field>
                </div>
            </fieldset>

            <fieldset class="flex flex-col gap-3">
                <legend class="mb-2 text-xs font-semibold uppercase tracking-wide text-fin-grey-500">After</legend>
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="New loan amount" prefix="$" :hint="`Payoff and cash out come to ${suggestedAmount.toLocaleString()}.`" :error="form.errors.new_amount">
                        <input v-model.number="form.new_amount" type="number" min="0" step="0.01" required>
                    </Field>
                    <template v-if="asksNewTerms">
                        <Field label="Rate" suffix="%" :error="form.errors.new_rate">
                            <input v-model.number="form.new_rate" type="number" min="0" max="100" step="0.001" required>
                        </Field>
                        <Field label="Principal and interest" prefix="$" :hint="typed.payment ? 'A month. Becomes the loan\'s own.' : 'A month, worked out from the amount, rate and term.'" :error="form.errors.new_payment">
                            <input v-model.number="form.new_payment" @input="typed.payment = true" type="number" min="0" step="0.01" required>
                        </Field>
                        <Field v-if="hasEscrow" label="Escrow" prefix="$" :hint="`From the first payment. ${moneyExact(newTotal)} a month in all.`" :error="form.errors.new_escrow">
                            <input v-model.number="form.new_escrow" type="number" min="0" step="0.01">
                        </Field>
                        <Field label="Owed today" prefix="$" :hint="typed.balance ? 'Becomes the loan\'s balance.' : `After ${paymentsMade} ${paymentsMade === 1 ? 'payment' : 'payments'}. Becomes the loan's balance.`" :error="form.errors.new_balance">
                            <input v-model.number="form.new_balance" @input="typed.balance = true" type="number" min="0" step="0.01" required>
                        </Field>
                    </template>
                    <p v-else class="text-xs text-fin-grey-500 sm:col-span-2">Its rate and payment are what the next refinance paid off.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <Field label="Term" suffix="mo" :error="form.errors.term_months">
                        <input v-model.number="form.term_months" type="number" min="1" max="600" step="1">
                    </Field>
                    <Field label="Points and loan costs" prefix="$" hint="Deducted over the term. Leave out escrow and prepaid interest." :error="form.errors.loan_costs">
                        <input v-model.number="form.loan_costs" type="number" min="0" step="0.01">
                    </Field>
                </div>
                <p v-for="warning in [paymentWarning, balanceWarning].filter(Boolean)" :key="warning" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-xs text-fin-charcoal" role="status">{{ warning }}</p>
            </fieldset>

            <fieldset class="flex flex-col gap-3">
                <legend class="mb-2 text-xs font-semibold uppercase tracking-wide text-fin-grey-500">Cash out</legend>
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Taken out" prefix="$" :error="form.errors.cash_out">
                        <input v-model.number="form.cash_out" type="number" min="0" step="0.01">
                    </Field>
                    <Field label="Paid into" :error="form.errors.account_id">
                        <select v-model="form.account_id" :disabled="!form.cash_out">
                            <option :value="null">Not tracked</option>
                            <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                        </select>
                    </Field>
                    <Field label="Spent on the property" suffix="%" :error="form.errors.cash_out_rental_percent">
                        <input v-model.number="form.cash_out_rental_percent" type="number" min="0" max="100" step="1" :disabled="!form.cash_out">
                    </Field>
                </div>
                <p class="text-xs text-fin-grey-500">Interest on cash taken out is a rental deduction only for the share spent on the property: its repairs, its costs, covering its shortfalls. Interest on the rest isn't deducted against the rent.</p>
            </fieldset>

            <Field label="Notes" :error="form.errors.notes">
                <input v-model="form.notes" type="text" maxlength="2000">
            </Field>

            <div class="mt-2 flex items-center justify-between gap-2">
                <button v-if="refinance" type="button" class="fin-btn fin-btn-danger" @click="remove">Remove</button>
                <span v-else />
                <div class="flex gap-2">
                    <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                    <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ refinance ? 'Save changes' : 'Record refinance' }}</button>
                </div>
            </div>
        </form>
    </FinDialog>
</template>
