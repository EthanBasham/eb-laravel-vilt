<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Record or edit an income shift: part of an income's pay taxed in another
 * year than it arrives, such as contract pay deferred to January.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The shift being edited, or null to record one.
    shift: { type: Object, default: null },
    // The taxed incomes it can move, as { id, name }.
    incomes: { type: Array, required: true },
    year: { type: Number, required: true },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const form = useForm(() => ({ flow_id: props.incomes[0]?.id ?? null, from_year: props.year, to_year: props.year + 1, amount: null, notes: '' }));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.reset();

    if (props.shift) {
        Object.keys(form.data()).forEach((key) => {
            form[key] = props.shift[key] ?? (key === 'notes' ? '' : null);
        });
    }
}, { immediate: true });

const years = Array.from({ length: 7 }, (_, index) => props.year - 2 + index);

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.shift) {
        form.patch(`/finance/income-shifts/${props.shift.id}`, options);
    } else {
        form.post('/finance/income-shifts', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="shift ? 'Edit income shift' : 'Shift income to another tax year'" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <Field label="Income" :error="form.errors.flow_id">
                <select v-model="form.flow_id" required>
                    <option v-for="income in incomes" :key="income.id" :value="income.id">{{ income.name }}</option>
                </select>
            </Field>

            <div class="grid gap-4 sm:grid-cols-3">
                <Field label="Amount" prefix="$" :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0.01" step="0.01" required>
                </Field>
                <Field label="Earned in" :error="form.errors.from_year">
                    <select v-model.number="form.from_year">
                        <option v-for="option in years" :key="option" :value="option">{{ option }}</option>
                    </select>
                </Field>
                <Field label="Taxed in" :error="form.errors.to_year">
                    <select v-model.number="form.to_year">
                        <option v-for="option in years" :key="option" :value="option">{{ option }}</option>
                    </select>
                </Field>
            </div>

            <p class="text-xs text-fin-grey-500">
                The gross pay moved, before any tax. Only the tax moves: Income &amp; expenses still shows the income as it is projected.
            </p>

            <Field label="Notes" hint="Optional." :error="form.errors.notes">
                <input v-model="form.notes" type="text" maxlength="255" placeholder="Paid in January by agreement">
            </Field>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ shift ? 'Save changes' : 'Record' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
