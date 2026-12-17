<script setup>
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import { moneyExact, percent } from '../lib/format';
import { balanceAfter, balanceWarning, firstPaymentAfter, levelPayment, paymentWarning, paymentsDue } from '../lib/loan';

/**
 * Record a refinance, or edit one of a loan's records: a refinance or the
 * original. Only the loan itself is asked for; what it replaced is the record
 * before it. A refinance also has what it paid off and any cash taken out,
 * and the latest what is owed today.
 *
 * The payment and what is owed today are worked out from the rest until
 * they are typed over, and the form says so when the figures don't agree: a
 * mistyped amount is far likelier than an odd loan.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The loan it is a record of, as its holding props.
    loan: { type: Object, default: null },
    // The record being edited, as LoanHistory gives it, or null to record a refinance.
    record: { type: Object, default: null },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const isoDate = (date) => date.toISOString().slice(0, 10);
const today = () => isoDate(new Date());
const form = useForm(() => ({
    closed_on: today(),
    first_payment_on: firstPaymentAfter(today()),
    amount: null,
    annual_rate: null,
    payment: null,
    term_months: 360,
    loan_costs: 0,
    payoff_amount: null,
    cash_out: 0,
    cash_out_rental_percent: 100,
    account_id: null,
    notes: '',
    // Not the record's: the loan's, as its latest refinance leaves it.
    balance: null,
    escrow: null,
}));

const isRefinance = computed(() => props.record?.kind !== 'original');
const title = computed(() => {
    if (!props.record) return `Refinance ${props.loan?.name ?? 'loan'}`;

    return isRefinance.value ? 'Edit refinance' : 'Edit original loan';
});

// Where cash taken out can be paid in.
const accounts = computed(() => (usePage().props.accounts ?? []).filter((account) => account.holds_cash));
// What is owed and paid in escrow now is the latest refinance's to say.
const asksToday = computed(() => isRefinance.value && (!props.record || props.record.is_latest));
const hasEscrow = computed(() => asksToday.value && Boolean(props.loan?.has_escrow));
const total = computed(() => (Number(form.payment) || 0) + (Number(form.escrow) || 0));

// What the figures come to, for a new refinance's payment and balance to
// follow and for either to be checked against.
const expectedPayment = computed(() => levelPayment(Number(form.amount), form.annual_rate, Number(form.term_months)));
const paymentsMade = computed(() => paymentsDue(form.first_payment_on));
const expectedBalance = computed(() => (form.amount ? balanceAfter(form.amount, form.annual_rate, form.payment, paymentsMade.value) : null));

// Which of the two have been typed over, and so stop following.
const typed = ref({ payment: false, balance: false });

watch([expectedPayment, typed], () => { if (props.open && !typed.value.payment) form.payment = expectedPayment.value; });
watch([expectedBalance, typed], () => { if (props.open && !typed.value.balance) form.balance = expectedBalance.value; });

const warnings = computed(() => {
    const terms = { amount: form.amount, rate: form.annual_rate, months: form.term_months, payment: form.payment, firstPaymentOn: form.first_payment_on, balance: form.balance };

    return [paymentWarning(terms), asksToday.value ? balanceWarning(terms) : ''].filter(Boolean);
});

watch(() => props.open, (open) => {
    if (!open) return;

    // One already recorded keeps what it was given.
    typed.value = { payment: Boolean(props.record), balance: Boolean(props.record) };

    form.clearErrors();
    form.reset();

    if (props.record) {
        // The first payment before the closing date, which would suggest one over it.
        ['first_payment_on', 'closed_on', 'amount', 'annual_rate', 'payment', 'term_months', 'loan_costs', 'payoff_amount', 'cash_out', 'cash_out_rental_percent', 'account_id'].forEach((key) => { form[key] = props.record[key]; });
        form.notes = props.record.notes ?? '';
        form.balance = props.loan?.balance ?? null;
        form.escrow = props.record.escrow;

        return;
    }

    // Likeliest where the loan stands now, when it has not been entered yet.
    form.payoff_amount = props.loan?.balance ?? null;
    form.annual_rate = props.loan?.annual_rate ?? null;
    form.escrow = props.loan?.escrow ?? null;
}, { immediate: true });

// Moving the closing date moves the first payment with it, until it is set by hand.
watch(() => form.closed_on, (closedOn, previous) => {
    if (closedOn && (!form.first_payment_on || (previous && form.first_payment_on === firstPaymentAfter(previous)))) {
        form.first_payment_on = firstPaymentAfter(closedOn);
    }
});

const suggestedAmount = computed(() => (Number(form.payoff_amount) || 0) + (Number(form.cash_out) || 0));

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };
    const data = form.transform((values) => ({
        ...values,
        // Emptied, a date is none, and an escrow is nothing a month.
        closed_on: values.closed_on || null,
        first_payment_on: values.first_payment_on || null,
        balance: asksToday.value ? values.balance : null,
        escrow: hasEscrow.value ? values.escrow || 0 : null,
    }));

    if (props.record) {
        data.patch(`/finance/loan-records/${props.record.id}`, options);
    } else {
        data.post(`/finance/fleet/${props.loan.id}/loan-records`, options);
    }
};

const remove = () => {
    const restores = props.record.is_latest ? ` The loan goes back to ${percent(props.record.old_rate, 3)} and ${moneyExact(props.record.old_payment)} a month, and its balance to what it would be.` : '';

    if (!window.confirm(`Remove this refinance?${restores}`)) return;

    router.delete(`/finance/loan-records/${props.record.id}`, { preserveScroll: true, onSuccess: () => dialog.value?.close() });
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="title" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Closed on" :error="form.errors.closed_on">
                    <input v-model="form.closed_on" type="date" :required="isRefinance">
                </Field>
                <Field label="First payment" :hint="isRefinance ? 'Months between have no payment.' : ''" :error="form.errors.first_payment_on">
                    <input v-model="form.first_payment_on" type="date" :required="isRefinance">
                </Field>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <Field label="Amount borrowed" prefix="$" :hint="isRefinance ? `Payoff and cash out come to ${moneyExact(suggestedAmount)}.` : ''" :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0" step="0.01" :required="isRefinance">
                </Field>
                <Field label="Rate" suffix="%" :error="form.errors.annual_rate">
                    <input v-model.number="form.annual_rate" type="number" min="0" max="100" step="0.001" required>
                </Field>
                <Field label="Term" suffix="mo" hint="360 is 30 years." :error="form.errors.term_months">
                    <input v-model.number="form.term_months" type="number" min="1" max="600" step="1">
                </Field>
                <Field label="Principal and interest" prefix="$" :hint="typed.payment ? 'A month, without escrow.' : 'A month, worked out from the amount, rate and term.'" :error="form.errors.payment">
                    <input v-model.number="form.payment" type="number" min="0" step="0.01" required @input="typed.payment = true">
                </Field>
                <Field v-if="hasEscrow" label="Escrow" prefix="$" :hint="`From the first payment. ${moneyExact(total)} a month in all.`" :error="form.errors.escrow">
                    <input v-model.number="form.escrow" type="number" min="0" step="0.01">
                </Field>
                <Field v-if="asksToday" label="Owed today" prefix="$" :hint="typed.balance ? 'The loan\'s balance.' : `After ${paymentsMade} ${paymentsMade === 1 ? 'payment' : 'payments'}. Becomes the loan's balance.`" :error="form.errors.balance">
                    <input v-model.number="form.balance" type="number" min="0" step="0.01" required @input="typed.balance = true">
                </Field>
            </div>

            <p v-for="warning in warnings" :key="warning" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-xs text-fin-charcoal" role="status">{{ warning }}</p>

            <div class="grid gap-4 sm:grid-cols-2">
                <Field v-if="isRefinance" label="Paid off" prefix="$" hint="What was owed on the loan before it at closing." :error="form.errors.payoff_amount">
                    <input v-model.number="form.payoff_amount" type="number" min="0" step="0.01" required>
                </Field>
                <Field label="Points and loan costs" prefix="$" hint="Deducted over the term. Leave out escrow and prepaid interest." :error="form.errors.loan_costs">
                    <input v-model.number="form.loan_costs" type="number" min="0" step="0.01">
                </Field>
            </div>

            <fieldset v-if="isRefinance" class="flex flex-col gap-3">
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
                <button v-if="record && isRefinance" type="button" class="fin-btn fin-btn-danger" @click="remove">Remove</button>
                <span v-else />
                <div class="flex gap-2">
                    <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                    <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ record ? 'Save changes' : 'Record refinance' }}</button>
                </div>
            </div>
        </form>
    </FinDialog>
</template>
