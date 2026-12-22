<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Add or edit one line of a job's paycheck: a deduction, a tax withheld or
 * a benefit. The section is chosen by the button that opened it; the type
 * list is that section's.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    flowId: { type: Number, required: true },
    // The line being edited, or null to add one.
    line: { type: Object, default: null },
    section: { type: String, default: 'deduction' },
    // One-time pay: a line is a plain amount, with nothing to count it by.
    isOnce: { type: Boolean, default: false },
    types: { type: Object, required: true },
    bases: { type: Object, required: true },
    // What a line can be paid into, as { id, name, type, tax_type }.
    accounts: { type: Array, default: () => [] },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const form = useForm(() => ({ type: '', name: '', basis: 'per_paycheck', amount: 0, account_id: null }));

const sectionOf = computed(() => props.line?.section ?? props.section);
const sectionTypes = computed(() => Object.fromEntries(Object.entries(props.types).filter(([, type]) => type.section === sectionOf.value)));
const type = computed(() => props.types[form.type] ?? {});

// A percent of gross only where the type allows one.
const bases = computed(() => Object.fromEntries(Object.entries(props.bases).filter(([key]) => key !== 'percent' || type.value.percent)));

// The accounts a line of this type can be paid into.
const accounts = computed(() => props.accounts.filter((account) => (type.value.account ?? []).includes(account.type)
    && (!type.value.account_tax || account.tax_type === type.value.account_tax)));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    if (props.line) {
        Object.keys(form.data()).forEach((key) => {
            form[key] = props.line[key] ?? (key === 'name' ? '' : null);
        });

        return;
    }

    form.reset();
    form.type = Object.keys(sectionTypes.value)[0];
}, { immediate: true });

// A type that cannot take the basis or account chosen drops it.
watch(() => form.type, () => {
    if (!bases.value[form.basis]) form.basis = 'per_paycheck';
    if (!accounts.value.some((account) => account.id === form.account_id)) form.account_id = null;
});

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.line) {
        form.patch(`/finance/paycheck-lines/${props.line.id}`, options);
    } else {
        form.post(`/finance/paychecks/${props.flowId}/lines`, options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="line ? `Edit ${line.label}` : `Add to the paycheck`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Type" :error="form.errors.type">
                    <select v-model="form.type">
                        <option v-for="(option, key) in sectionTypes" :key="key" :value="key">{{ option.label }}</option>
                    </select>
                </Field>
                <Field label="Name" hint="Optional." :error="form.errors.name">
                    <input v-model="form.name" type="text" maxlength="80" :placeholder="type.label">
                </Field>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Amount" :prefix="form.basis === 'percent' ? '' : '$'" :suffix="form.basis === 'percent' ? '%' : ''" :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0" :max="form.basis === 'percent' ? 100 : undefined" step="0.01" required>
                </Field>
                <Field v-if="!isOnce" label="Counted" :error="form.errors.basis">
                    <select v-model="form.basis">
                        <option v-for="(basis, key) in bases" :key="key" :value="key">{{ basis.label }}</option>
                    </select>
                </Field>
            </div>

            <Field
                v-if="type.account" label="Paid into"
                :hint="accounts.length ? 'Its monthly contribution then follows this paycheck.' : 'Add the account to your fleet to link it.'"
                :error="form.errors.account_id"
            >
                <select v-model="form.account_id" :disabled="!accounts.length">
                    <option :value="null">No account in particular</option>
                    <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                </select>
            </Field>

            <p v-if="type.section === 'deduction'" class="text-xs text-fin-grey-500">
                <template v-if="type.skips_income_tax && type.skips_payroll_tax">Taken before income tax and Social Security &amp; Medicare.</template>
                <template v-else-if="type.skips_income_tax">Taken before income tax, after Social Security &amp; Medicare.</template>
                <template v-else>Taken after tax.</template>
            </p>
            <p v-else-if="type.section === 'benefit'" class="text-xs text-fin-grey-500">Paid by the employer on top of the pay. Counted in what the job is worth, never as income.</p>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ line ? 'Save changes' : 'Add' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
