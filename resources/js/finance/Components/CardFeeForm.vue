<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import SegmentedChoice from './SegmentedChoice.vue';
import { today } from '../lib/format';

/**
 * Add or edit one of a credit card's own fees ("Annual fee, $95, next on
 * March 3") or statement credits ("Streaming, $5 a month").
 *
 * A fee is an ordinary expense that belongs to the card and is charged to
 * it; the server has it earn nothing (SaveFlowRequest). A credit is a
 * CardCredit, counted on the card's page only.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The card it belongs to, as { id, name }.
    card: { type: Object, required: true },
    // The fee being edited, one of the card's `fees`, or null to add one.
    fee: { type: Object, default: null },
    // Or the credit being edited, one of its `credits`.
    credit: { type: Object, default: null },
});

const emit = defineEmits(['close', 'remove']);

const dialog = ref(null);
const kind = ref('fee');
const kinds = [{ value: 'fee', label: 'Fee' }, { value: 'credit', label: 'Credit' }];
const periods = computed(() => usePage().props.lists.card_reward_periods);
const editing = computed(() => props.fee ?? props.credit);
const form = useForm(() => ({ name: 'Annual fee', amount: null, frequency: 'annual', next_on: today(), period: 'month' }));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.reset();
    kind.value = props.credit ? 'credit' : 'fee';

    if (props.fee) {
        form.name = props.fee.name;
        form.amount = props.fee.amount;
        form.frequency = props.fee.frequency;
        form.next_on = props.fee.next_on ?? today();
    }

    if (props.credit) {
        form.name = props.credit.name;
        form.amount = props.credit.amount;
        form.period = props.credit.period;
    }
}, { immediate: true });

// The name a fee starts with is no name for a credit, and the other way round.
watch(kind, (to) => {
    if (!props.open || editing.value) return;

    if (to === 'credit' && form.name === 'Annual fee') form.name = '';
    if (to === 'fee' && form.name === '') form.name = 'Annual fee';
});

/*
 * A next charge more than one period away means none before it (a first year
 * free), so the fee starts then. Otherwise it is running already, and keeps
 * the start it had unless that is after the date now given.
 */
const startsOn = ({ frequency, next_on: nextOn }) => {
    const [year, month, day] = today().split('-').map(Number);
    const periodEnd = frequency === 'annual' ? new Date(Date.UTC(year + 1, month - 1, day)) : new Date(Date.UTC(year, month, day));

    if (nextOn > periodEnd.toISOString().slice(0, 10)) return nextOn;

    const before = props.fee?.starts_on ?? null;

    return before !== null && before <= nextOn ? before : null;
};

const saveCredit = (options) => {
    form.transform(({ name, amount, period }) => ({ name, amount, period }));

    if (props.credit) {
        form.patch(`/finance/card-credits/${props.credit.id}`, options);
    } else {
        form.post(`/finance/fleet/${props.card.id}/card-credits`, options);
    }
};

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (kind.value === 'credit') return saveCredit(options);

    form.transform((data) => {
        const [, month, day] = data.next_on.split('-').map(Number);

        return {
            direction: 'expense',
            category: props.fee?.category ?? 'other_expense',
            name: data.name,
            amount: data.amount,
            frequency: data.frequency,
            schedule: data.frequency === 'annual' ? { month, day } : { day },
            annual_growth_rate: props.fee?.annual_growth_rate ?? 0,
            taxed_portion: 100,
            is_essential: props.fee?.is_essential ?? false,
            starts_on: startsOn(data),
            ends_on: props.fee?.ends_on ?? null,
            holding_id: props.card.id,
            card_id: props.card.id,
        };
    });

    if (props.fee) {
        form.patch(`/finance/flows/${props.fee.id}`, options);
    } else {
        form.post('/finance/flows', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="editing ? `Edit ${editing.name}` : `Add a fee or credit to ${card.name}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <SegmentedChoice v-if="!editing" v-model="kind" name="fee-kind" label="Fee or credit" :options="kinds" />

            <Field label="Name" :error="form.errors.name">
                <input v-model="form.name" type="text" required :maxlength="kind === 'credit' ? 60 : 80" :placeholder="kind === 'credit' ? 'e.g. Streaming credit' : ''">
            </Field>

            <div v-if="kind === 'credit'" class="grid gap-4 sm:grid-cols-2">
                <Field label="Amount you use" prefix="$" hint="Only what you would have spent anyway." :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0.01" step="0.01" required>
                </Field>
                <Field label="How often" :error="form.errors.period">
                    <select v-model="form.period">
                        <option v-for="(period, key) in periods" :key="key" :value="key">Every {{ key }}</option>
                    </select>
                </Field>
            </div>
            <div v-else class="grid gap-4 sm:grid-cols-3">
                <Field label="Amount" prefix="$" :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0.01" step="0.01" required>
                </Field>
                <Field label="How often" :error="form.errors.frequency">
                    <select v-model="form.frequency">
                        <option value="annual">Every year</option>
                        <option value="monthly">Every month</option>
                    </select>
                </Field>
                <Field label="Next charged" :error="form.errors.schedule ?? form.errors['schedule.day'] ?? form.errors.starts_on ?? form.errors.ends_on">
                    <input v-model="form.next_on" type="date" required :min="today()">
                </Field>
            </div>

            <div class="mt-2 flex justify-end gap-2">
                <button v-if="editing" type="button" class="fin-btn fin-btn-danger mr-auto" @click="emit('remove', editing)">Remove</button>
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ editing ? 'Save changes' : 'Add' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
