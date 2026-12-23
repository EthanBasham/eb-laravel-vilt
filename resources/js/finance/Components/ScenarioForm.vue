<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import { money } from '../lib/format';
import { levelPayment } from '../lib/loan';

/**
 * Add or edit a scenario. The kind picked decides which fields there are:
 * `kinds` is `finance.scenario_kinds`, each with its `fields` and the
 * `defaults` a new one starts from. The server keeps only the kind's own.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    scenario: { type: Object, default: null },
    kinds: { type: Object, required: true },
    // { id, name } of each expense a scenario can end, and each pay it can stop.
    expenses: { type: Array, required: true },
    pay: { type: Array, required: true },
});

const emit = defineEmits(['close']);

const dialog = ref(null);

const blank = {
    name: '',
    kind: 'home',
    starts_on: '',
    price: null,
    down_percent: null,
    loan_rate: null,
    loan_months: null,
    value_growth_rate: null,
    upfront_cost: null,
    monthly_cost: null,
    months: null,
    replaces_flow_id: null,
    lost_flow_id: null,
    interim_monthly_income: null,
    pay_after_percent: null,
    windfall_amount: null,
    windfall_taxation: null,
};

const form = useForm({ ...blank });

// An emptied number field is '', which is this form's way of saying "blank".
form.transform((data) => Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])));

// A new kind starts from its own defaults; what is typed and still asked for stays.
const pickKind = () => Object.assign(form, props.kinds[form.kind].defaults);

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    Object.keys(blank).forEach((key) => {
        form[key] = props.scenario ? props.scenario[key] : blank[key];
    });

    if (!props.scenario) pickKind();
}, { immediate: true });

const asks = (field) => props.kinds[form.kind].fields.includes(field);
const isPurchase = computed(() => asks('price'));
const borrows = computed(() => isPurchase.value && Number(form.down_percent) < 100);

const payment = computed(() => {
    const borrowed = form.price * (1 - form.down_percent / 100);

    return borrows.value && borrowed > 0 && form.loan_months > 0 ? levelPayment(borrowed, Number(form.loan_rate) || 0, form.loan_months) : null;
});

const wording = computed(() => ({
    home: { name: 'House in 2029', upfront: 'Closing and moving costs', monthly: 'Taxes, insurance and upkeep', replaces: 'Ends this expense', hint: 'Your rent, say. A home you already own is kept.' },
    vehicle: { name: 'Replace the car', upfront: 'Tax and fees', monthly: 'Insurance, fuel and upkeep', replaces: 'Ends this expense', hint: 'What you spend on the car it replaces.' },
    child: { name: 'First child', upfront: 'Costs at the start', monthly: 'Cost each month' },
    job: { name: 'Laid off' },
    windfall: { name: 'Inheritance' },
    other: { name: 'Wedding', upfront: 'One-time cost', monthly: 'Cost each month', replaces: 'Ends this expense', hint: 'If it takes the place of one.' },
}[form.kind]));

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.scenario) {
        form.patch(`/finance/scenarios/${props.scenario.id}`, options);
    } else {
        form.post('/finance/scenarios', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="scenario ? `Edit ${scenario.name}` : 'Add a scenario'" wide @close="emit('close')">
        <form class="flex flex-col gap-5" @submit.prevent="save">
            <div class="grid items-start gap-4 sm:grid-cols-2">
                <Field label="What happens" :error="form.errors.kind">
                    <select v-model="form.kind" @change="pickKind">
                        <option v-for="(kind, key) in kinds" :key="key" :value="key">{{ kind.label }}</option>
                    </select>
                </Field>
                <Field label="Name" :error="form.errors.name">
                    <input v-model="form.name" type="text" required maxlength="80" :placeholder="wording.name">
                </Field>
                <Field label="When" :error="form.errors.starts_on">
                    <input v-model="form.starts_on" type="month" required>
                </Field>

                <Field v-if="asks('price')" label="Price" prefix="$" :error="form.errors.price">
                    <input v-model.number="form.price" type="number" min="1" step="any" required>
                </Field>
                <Field v-if="asks('down_percent')" label="Paid up front" suffix="%" hint="100% is all cash." :error="form.errors.down_percent">
                    <input v-model.number="form.down_percent" type="number" min="0" max="100" step="any" required>
                </Field>
                <template v-if="borrows">
                    <Field label="Loan rate" suffix="%" :error="form.errors.loan_rate">
                        <input v-model.number="form.loan_rate" type="number" min="0" max="40" step="any" required>
                    </Field>
                    <Field label="Loan length" suffix="mo" :hint="payment ? `${money(payment)} a month at this price` : ''" :error="form.errors.loan_months">
                        <input v-model.number="form.loan_months" type="number" min="1" max="600" step="1" required>
                    </Field>
                </template>
                <Field v-if="asks('value_growth_rate')" label="Value changes by" suffix="%" hint="A year. Below zero loses value." :error="form.errors.value_growth_rate">
                    <input v-model.number="form.value_growth_rate" type="number" min="-50" max="30" step="any" required>
                </Field>

                <Field v-if="asks('lost_flow_id')" label="Pay that stops" :error="form.errors.lost_flow_id">
                    <select v-model="form.lost_flow_id">
                        <option :value="null">All of it</option>
                        <option v-for="income in pay" :key="income.id" :value="income.id">{{ income.name }}</option>
                    </select>
                </Field>
                <Field v-if="asks('upfront_cost')" :label="wording.upfront" prefix="$" :error="form.errors.upfront_cost">
                    <input v-model.number="form.upfront_cost" type="number" min="0" step="any">
                </Field>
                <Field v-if="asks('monthly_cost')" :label="wording.monthly" prefix="$" suffix="/ mo" hint="Rises with inflation." :error="form.errors.monthly_cost">
                    <input v-model.number="form.monthly_cost" type="number" min="0" step="any">
                </Field>
                <Field v-if="asks('months')" label="For how long" suffix="mo" :hint="form.kind === 'job' ? '' : 'Blank for good. 18 years is 216.'" :error="form.errors.months">
                    <input v-model.number="form.months" type="number" min="1" max="900" step="1" :required="form.kind === 'job'">
                </Field>
                <Field v-if="asks('interim_monthly_income')" label="Coming in meanwhile" prefix="$" suffix="/ mo" hint="Unemployment or part-time work, before income tax." :error="form.errors.interim_monthly_income">
                    <input v-model.number="form.interim_monthly_income" type="number" min="0" step="any">
                </Field>
                <Field v-if="asks('pay_after_percent')" label="Pay afterwards" suffix="%" hint="Of what it would have been. 80 is a job at a fifth less." :error="form.errors.pay_after_percent">
                    <input v-model.number="form.pay_after_percent" type="number" min="0" max="300" step="any" required>
                </Field>
                <Field v-if="asks('replaces_flow_id')" :label="wording.replaces" :hint="wording.hint" :error="form.errors.replaces_flow_id">
                    <select v-model="form.replaces_flow_id">
                        <option :value="null">None</option>
                        <option v-for="expense in expenses" :key="expense.id" :value="expense.id">{{ expense.name }}</option>
                    </select>
                </Field>
                <Field v-if="asks('windfall_amount')" label="Amount" prefix="$" :error="form.errors.windfall_amount">
                    <input v-model.number="form.windfall_amount" type="number" min="1" step="any" required>
                </Field>
                <Field v-if="asks('windfall_taxation')" label="Taxed" :error="form.errors.windfall_taxation">
                    <select v-model="form.windfall_taxation">
                        <option :value="null">Not taxed: most gifts and inheritances</option>
                        <option value="income_only">As income: a prize</option>
                        <option value="capital_gains">As a long-term gain</option>
                    </select>
                </Field>
            </div>

            <p class="text-xs leading-relaxed text-fin-grey-500">
                Enter amounts in today's dollars; they rise with the plan's inflation until then.
                <template v-if="form.kind === 'job'">While pay is stopped, that share of what goes into your accounts stops too, any employer match included.</template>
            </p>

            <div class="flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ scenario ? 'Save changes' : 'Add scenario' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
