<script setup>
import { useForm } from '@inertiajs/vue3';
import { IconPlus, IconTrash } from '@tabler/icons-vue';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import { money } from '../lib/format';

/**
 * Build or edit a savings strategy: a list of steps, each an account, the
 * months it covers and what is paid in. The whole list is sent each time, so
 * the server's errors come back keyed by a step's place in it, such as
 * `steps.0.monthly_amount`.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    strategy: { type: Object, default: null },
    // { id, name, own, employer, is_taxable }: what goes into each a month today.
    accounts: { type: Array, required: true },
});

const emit = defineEmits(['close']);

const dialog = ref(null);

const form = useForm({ name: '', steps: [] });

// An emptied field is '', which is this form's way of saying "blank".
const blanksToNull = (values) => Object.fromEntries(Object.entries(values).map(([key, value]) => [key, value === '' ? null : value]));

// `key` is only for Vue to tell the steps apart as they come and go.
form.transform((data) => ({ name: data.name, steps: data.steps.map(({ key, ...step }) => blanksToNull(step)) }));

let nextKey = 0;
const thisMonth = () => new Date().toLocaleDateString('en-CA').slice(0, 7);
const accountOf = (step) => props.accounts.find((account) => account.id === step.holding_id);

const addStep = () => {
    // One with money going in is the likeliest to change, and not a taxable
    // one: what is cut from those comes back to them as spare cash.
    const account = props.accounts.find((candidate) => candidate.own > 0 && !candidate.is_taxable) ?? props.accounts[0];

    form.steps.push({ key: nextKey++, holding_id: account.id, starts_on: thisMonth(), ends_on: null, monthly_amount: account.own, employer_amount: null });
};

const removeStep = (index) => {
    form.steps.splice(index, 1);
    // What the server said of a step's place is no longer about that step.
    form.clearErrors();
};

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.name = props.strategy?.name ?? '';
    form.steps = (props.strategy?.steps ?? []).map((step) => ({ ...step, key: nextKey++ }));

    if (!form.steps.length) addStep();
}, { immediate: true });

const today = (step) => {
    const account = accountOf(step);

    if (!account) return '';

    return `${money(account.own)} a month today${account.employer ? `, and ${money(account.employer)} from your employer` : ''}.`;
};

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.strategy) {
        form.patch(`/finance/savings-strategies/${props.strategy.id}`, options);
    } else {
        form.post('/finance/savings-strategies', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="strategy ? `Edit ${strategy.name}` : 'Build a savings strategy'" wide @close="emit('close')">
        <form class="flex flex-col gap-5" @submit.prevent="save">
            <Field label="Name" :error="form.errors.name">
                <input v-model="form.name" type="text" required maxlength="80" placeholder="Only up to the match from 2028">
            </Field>

            <fieldset v-for="(step, index) in form.steps" :key="step.key" class="rounded-xl border border-fin-grey-200 p-4">
                <legend class="sr-only">Step {{ index + 1 }}</legend>
                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <Field label="Account" :hint="today(step)" :error="form.errors[`steps.${index}.holding_id`]">
                        <select v-model="step.holding_id" required>
                            <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                        </select>
                    </Field>
                    <div class="grid grid-cols-2 gap-4">
                        <Field label="From" :error="form.errors[`steps.${index}.starts_on`]">
                            <input v-model="step.starts_on" type="month" required>
                        </Field>
                        <Field label="Until" hint="Blank is until you retire." :error="form.errors[`steps.${index}.ends_on`]">
                            <input v-model="step.ends_on" type="month" :min="step.starts_on">
                        </Field>
                    </div>
                    <Field label="You pay in" prefix="$" suffix="/ mo" :error="form.errors[`steps.${index}.monthly_amount`]">
                        <input v-model.number="step.monthly_amount" type="number" min="0" max="999999" step="any" required>
                    </Field>
                    <Field label="Your employer adds" prefix="$" suffix="/ mo" hint="Blank keeps today's, less a match's share of any cut." :error="form.errors[`steps.${index}.employer_amount`]">
                        <input v-model.number="step.employer_amount" type="number" min="0" max="999999" step="any">
                    </Field>
                </div>
                <div v-if="form.steps.length > 1" class="mt-3 flex justify-end">
                    <button type="button" class="fin-btn fin-btn-quiet" @click="removeStep(index)"><IconTrash :size="15" /> Remove step</button>
                </div>
            </fieldset>

            <p v-if="form.errors.steps" class="text-xs text-fin-red-600">{{ form.errors.steps }}</p>

            <div>
                <button type="button" class="fin-btn fin-btn-quiet" @click="addStep"><IconPlus :size="16" /> Another step</button>
            </div>

            <p class="text-xs leading-relaxed text-fin-grey-500">
                Outside these months an account takes what it does today. Amounts stay the same dollars each year; add a later step for a raise.
                What you stop paying in is saved in your taxable accounts. The match's own rules are not known here, so enter what your employer would add if you know it.
            </p>

            <div class="flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ strategy ? 'Save changes' : 'Add strategy' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
