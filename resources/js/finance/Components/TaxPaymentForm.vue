<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Record or edit an estimated tax payment. `preset` fills a new one, as the
 * schedule's "Record" button does with its quarter and amount.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The payment being edited, or null to record one.
    payment: { type: Object, default: null },
    preset: { type: Object, default: () => ({}) },
    jurisdictions: { type: Object, required: true },
    year: { type: Number, required: true },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const today = () => new Date().toISOString().slice(0, 10);

const form = useForm(() => ({ tax_year: props.year, quarter: null, jurisdiction: 'federal', paid_on: today(), amount: null, notes: '' }));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.reset();

    const from = props.payment ?? props.preset;
    Object.keys(form.data()).forEach((key) => {
        if (from[key] !== undefined && from[key] !== null) form[key] = from[key];
    });
}, { immediate: true });

const quarters = { 1: 'Q1 (April)', 2: 'Q2 (June)', 3: 'Q3 (September)', 4: 'Q4 (January)' };

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.payment) {
        form.patch(`/finance/tax-payments/${props.payment.id}`, options);
    } else {
        form.post('/finance/tax-payments', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="payment ? 'Edit payment' : 'Record an estimated payment'" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Paid to" :error="form.errors.jurisdiction">
                    <select v-model="form.jurisdiction">
                        <option v-for="(option, key) in jurisdictions" :key="key" :value="key">{{ option.label }}</option>
                    </select>
                </Field>
                <Field label="Amount" prefix="$" :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0.01" step="0.01" required>
                </Field>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <Field label="Paid on" :error="form.errors.paid_on">
                    <input v-model="form.paid_on" type="date" required>
                </Field>
                <Field label="Tax year" :error="form.errors.tax_year">
                    <select v-model.number="form.tax_year">
                        <option v-for="option in [year + 1, year, year - 1]" :key="option" :value="option">{{ option }}</option>
                    </select>
                </Field>
                <Field label="Installment" :error="form.errors.quarter">
                    <select v-model="form.quarter">
                        <option :value="null">None in particular</option>
                        <option v-for="(label, key) in quarters" :key="key" :value="Number(key)">{{ label }}</option>
                    </select>
                </Field>
            </div>

            <p class="text-xs text-fin-grey-500">January's payment is for the year before: record it under that tax year.</p>

            <Field label="Notes" hint="Optional: a confirmation number, say." :error="form.errors.notes">
                <input v-model="form.notes" type="text" maxlength="255">
            </Field>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ payment ? 'Save changes' : 'Record' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
