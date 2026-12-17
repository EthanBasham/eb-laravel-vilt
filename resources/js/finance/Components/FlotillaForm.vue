<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import OriginalLoanFields from './OriginalLoanFields.vue';
import { moneyExact } from '../lib/format';

/**
 * Launch a flotilla, or edit one's name, armada and notes.
 *
 * Launching takes its asset — the house, for real estate — and, if there is
 * one, the loan against it, which are made with it under its name. Once it
 * exists, those are edited as holdings from the flotilla's page.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The flotilla being edited, or null to launch one.
    flotilla: { type: Object, default: null },
    kind: { type: String, default: 'real_estate' },
});

const emit = defineEmits(['close']);

const lists = computed(() => usePage().props.lists);
const armadas = computed(() => usePage().props.armadas ?? []);
const kindConfig = computed(() => lists.value.flotilla_kinds[props.flotilla?.kind ?? props.kind]);
const types = computed(() => lists.value.holding_types);
const assetType = computed(() => kindConfig.value.asset_types[0]);
const dialog = ref(null);

const form = useForm(() => ({
    kind: props.kind,
    name: '',
    armada_id: null,
    notes: '',
    asset: { balance: 0, annual_rate: 0, monthly_contribution: 0 },
    loan: { type: 'mortgage', balance: 0, annual_rate: 0, monthly_contribution: 0, escrow: 0, credit_limit: null, closed_on: null, first_payment_on: null, original_amount: null, term_months: null },
}));

// Whether a new flotilla comes with a loan against its asset.
const hasLoan = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    if (props.flotilla) {
        form.name = props.flotilla.name;
        form.armada_id = props.flotilla.armada_id;
        form.notes = props.flotilla.notes ?? '';

        return;
    }

    form.reset();
    form.kind = props.kind;
    // A new flotilla starts in the default armada, if there is one.
    form.armada_id = armadas.value.find((armada) => armada.is_default)?.id ?? null;
    form.asset.annual_rate = types.value[assetType.value].rate;
    form.loan.type = kindConfig.value.loan_types[0];
    form.loan.annual_rate = types.value[form.loan.type].rate;
    hasLoan.value = false;
}, { immediate: true });

const hasEscrow = computed(() => Boolean(types.value[form.loan.type]?.has_escrow));
const totalPayment = computed(() => (Number(form.loan.monthly_contribution) || 0) + (Number(form.loan.escrow) || 0));

// A new loan type offers its usual rate.
const onLoanTypeChange = () => {
    form.loan.annual_rate = types.value[form.loan.type].rate;
};

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.flotilla) {
        form.transform((data) => ({ name: data.name, armada_id: data.armada_id, notes: data.notes }))
            .patch(`/finance/flotillas/${props.flotilla.id}`, options);

        return;
    }

    form.transform((data) => ({ ...data, loan: hasLoan.value ? { ...data.loan, escrow: hasEscrow.value ? data.loan.escrow || 0 : null } : null })).post('/finance/flotillas', options);
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="flotilla ? `Edit ${flotilla.name}` : `Add ${kindConfig.label.toLowerCase()}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <Field label="Name" hint="The one name the property, its loans, income and expenses go by." :error="form.errors.name">
                <input v-model="form.name" type="text" required maxlength="80" placeholder="e.g. 12 Elm St">
            </Field>

            <template v-if="!flotilla">
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Current value" prefix="$" :error="form.errors['asset.balance']">
                        <input v-model.number="form.asset.balance" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Expected growth" suffix="% / yr" :error="form.errors['asset.annual_rate']">
                        <input v-model.number="form.asset.annual_rate" type="number" step="0.001" required>
                    </Field>
                    <Field label="Monthly contribution" prefix="$" hint="Improvements, say." :error="form.errors['asset.monthly_contribution']">
                        <input v-model.number="form.asset.monthly_contribution" type="number" min="0" step="0.01">
                    </Field>
                </div>

                <label class="flex items-center gap-2 text-sm text-fin-charcoal">
                    <input v-model="hasLoan" type="checkbox">
                    A loan is secured against it
                </label>

                <template v-if="hasLoan">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <Field label="Loan" :error="form.errors['loan.type']">
                            <select v-model="form.loan.type" @change="onLoanTypeChange">
                                <option v-for="type in kindConfig.loan_types" :key="type" :value="type">{{ types[type].label }}</option>
                            </select>
                        </Field>
                        <Field label="Balance owed" prefix="$" :error="form.errors['loan.balance']">
                            <input v-model.number="form.loan.balance" type="number" min="0" step="0.01" required>
                        </Field>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <Field label="Interest rate (APR)" suffix="% / yr" :error="form.errors['loan.annual_rate']">
                            <input v-model.number="form.loan.annual_rate" type="number" step="0.001">
                        </Field>
                        <Field :label="hasEscrow ? 'Principal and interest' : 'Monthly payment'" prefix="$" :error="form.errors['loan.monthly_contribution']">
                            <input v-model.number="form.loan.monthly_contribution" type="number" min="0" step="0.01">
                        </Field>
                        <Field v-if="hasEscrow" label="Escrow" prefix="$" :hint="`${moneyExact(totalPayment)} a month in all.`" :error="form.errors['loan.escrow']">
                            <input v-model.number="form.loan.escrow" type="number" min="0" step="0.01">
                        </Field>
                        <Field v-if="types[form.loan.type]?.has_credit_limit" label="Credit limit" prefix="$" :error="form.errors['loan.credit_limit']">
                            <input v-model.number="form.loan.credit_limit" type="number" min="0" step="0.01">
                        </Field>
                    </div>
                    <OriginalLoanFields v-if="types[form.loan.type]?.has_original_loan" :loan="form.loan" :errors="form.errors" prefix="loan." />
                </template>
            </template>

            <Field v-if="armadas.length" label="Armada" hint="Everything in it sails here." :error="form.errors.armada_id">
                <select v-model="form.armada_id">
                    <option :value="null">Unassigned</option>
                    <option v-for="armada in armadas" :key="armada.id" :value="armada.id">{{ armada.name }}</option>
                </select>
            </Field>

            <Field label="Notes" :error="form.errors.notes">
                <textarea v-model="form.notes" rows="2" maxlength="2000" />
            </Field>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ flotilla ? 'Save changes' : 'Add to fleet' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
