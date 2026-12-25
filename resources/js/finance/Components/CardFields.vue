<script setup>
import { computed } from 'vue';
import Field from './Field.vue';
import SegmentedChoice from './SegmentedChoice.vue';

/**
 * A credit card's own fields, on HoldingForm: what it owes and may, how it is
 * paid, and what it pays back. Typed into the form object given.
 */
const props = defineProps({
    card: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    // The accounts it can be paid from, and its cashback paid into.
    accounts: { type: Array, default: () => [] },
});

const payments = [{ value: 'full', label: 'Full statement' }, { value: 'set', label: 'Set amount' }];

const payment = computed({
    get: () => (props.card.pays_in_full ? 'full' : 'set'),
    set: (value) => { props.card.pays_in_full = value === 'full'; },
});
</script>

<template>
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
        <Field class="col-span-2 sm:col-span-1" label="Balance owed" prefix="$" :error="errors.balance">
            <input v-model.number="card.balance" type="number" min="0" step="0.01" required>
        </Field>
        <Field label="Credit limit" prefix="$" :error="errors.credit_limit">
            <input v-model.number="card.credit_limit" type="number" min="0" step="0.01">
        </Field>
        <Field label="APR" suffix="%" :error="errors.annual_rate">
            <input v-model.number="card.annual_rate" type="number" step="0.001">
        </Field>
    </div>

    <section class="flex flex-col gap-3 border-t border-fin-grey-200 pt-4">
        <h3 class="text-sm font-semibold text-fin-black">Payment</h3>

        <div class="grid gap-4 sm:grid-cols-3">
            <div :class="card.pays_in_full ? 'sm:col-span-3' : 'sm:col-span-2'">
                <span class="mb-1 block text-xs font-medium text-fin-grey-600" aria-hidden="true">Pay each month</span>
                <SegmentedChoice v-model="payment" name="card-payment" label="Pay each month" :options="payments" compact />
                <span v-if="errors.pays_in_full" class="mt-1 block text-xs text-fin-red-600">{{ errors.pays_in_full }}</span>
            </div>
            <Field v-if="!card.pays_in_full" label="Amount" prefix="$" :error="errors.monthly_contribution">
                <input v-model.number="card.monthly_contribution" type="number" min="0" step="0.01">
            </Field>
        </div>

        <div class="grid grid-cols-2 gap-4 sm:grid-cols-[1fr_1fr_1.6fr]">
            <!-- What a blank day means is its placeholder: CardStatements::closeIn() and dueFor(). -->
            <Field label="Closing day" :error="errors.statement_day">
                <input v-model.number="card.statement_day" type="number" min="1" max="31" step="1" placeholder="Last day">
            </Field>
            <Field label="Due day" :error="errors.payment_day">
                <input v-model.number="card.payment_day" type="number" min="1" max="31" step="1" placeholder="25 days later">
            </Field>
            <Field class="col-span-2 sm:col-span-1" label="Paid from" :error="errors.payment_account_id">
                <select v-model="card.payment_account_id">
                    <option :value="null">{{ card.pays_in_full ? 'Choose an account' : 'No account in particular' }}</option>
                    <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                </select>
            </Field>
        </div>
    </section>

    <section class="flex flex-col gap-3 border-t border-fin-grey-200 pt-4">
        <h3 class="text-sm font-semibold text-fin-black">Cashback</h3>

        <div class="grid grid-cols-3 gap-4">
            <Field label="Base rate" suffix="%" :error="errors.cashback_rate">
                <input v-model.number="card.cashback_rate" type="number" min="0" max="100" step="0.01" placeholder="0">
            </Field>
            <Field class="col-span-2" label="Paid to" :error="errors.rewards_account_id">
                <select v-model="card.rewards_account_id">
                    <option :value="null">Statement credit</option>
                    <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                </select>
            </Field>
        </div>
    </section>
</template>
