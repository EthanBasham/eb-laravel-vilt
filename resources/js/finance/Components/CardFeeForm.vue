<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import { today } from '../lib/format';

/**
 * Add or edit one of a credit card's own fees: "Annual fee, $95, next on
 * March 3". It is an ordinary expense that belongs to the card and is
 * charged to it; the server has it earn nothing (SaveFlowRequest).
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The card it belongs to, as { id, name }.
    card: { type: Object, required: true },
    // The fee being edited, one of the card's `fees`, or null to add one.
    fee: { type: Object, default: null },
});

const emit = defineEmits(['close']);

const dialog = ref(null);
const form = useForm(() => ({ name: 'Annual fee', amount: null, frequency: 'annual', next_on: today() }));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.reset();

    if (props.fee) {
        form.name = props.fee.name;
        form.amount = props.fee.amount;
        form.frequency = props.fee.frequency;
        form.next_on = props.fee.next_on ?? today();
    }
}, { immediate: true });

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

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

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
    <FinDialog ref="dialog" :open="open" :title="fee ? `Edit ${fee.name}` : `Add a fee to ${card.name}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <Field label="Name" :error="form.errors.name">
                <input v-model="form.name" type="text" required maxlength="80">
            </Field>

            <div class="grid gap-4 sm:grid-cols-3">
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
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ fee ? 'Save changes' : 'Add' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
