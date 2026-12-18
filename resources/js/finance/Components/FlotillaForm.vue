<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import LoanRecordFields from './LoanRecordFields.vue';
import { moneyExact } from '../lib/format';

/**
 * Launch a flotilla, or edit one's name, armada, notes and purchase details.
 *
 * Launching takes its asset — the house, for real estate — and, if there is
 * one, the loan against it, which are made with it under its name. Once it
 * exists, those are edited as holdings from the flotilla's page.
 *
 * The purchase details — what it cost, the cash put in, the land, when it
 * was first rented, vacancy — are optional, and only for real estate: the
 * Real Estate Projector measures returns and depreciation from them.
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

const PURCHASE_FIELDS = ['purchase_price', 'purchased_on', 'down_payment', 'closing_costs', 'improvements', 'land_percent', 'placed_in_service_on', 'vacancy_rate'];
const blankPurchase = () => Object.fromEntries(PURCHASE_FIELDS.map((field) => [field, null]));
const isRealEstate = computed(() => (props.flotilla?.kind ?? props.kind) === 'real_estate');
const landPercent = computed(() => lists.value.real_estate?.land_percent);
// Shown open when anything in it is filled in.
const showPurchase = ref(false);

const form = useForm(() => ({
    kind: props.kind,
    name: '',
    armada_id: null,
    notes: '',
    ...blankPurchase(),
    asset: { balance: 0, annual_rate: 0, monthly_contribution: 0 },
    loan: { type: 'mortgage', balance: 0, annual_rate: 0, monthly_contribution: 0, escrow: 0, credit_limit: null, closed_on: null, first_payment_on: null, amount: null, term_months: null },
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
        PURCHASE_FIELDS.forEach((field) => { form[field] = props.flotilla[field] ?? null; });
        showPurchase.value = PURCHASE_FIELDS.some((field) => props.flotilla[field] !== null && props.flotilla[field] !== undefined);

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
    showPurchase.value = false;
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
        form.transform((data) => ({ name: data.name, armada_id: data.armada_id, notes: data.notes, ...Object.fromEntries(PURCHASE_FIELDS.map((field) => [field, data[field] === '' ? null : data[field]])) }))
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
                    <LoanRecordFields v-if="types[form.loan.type]?.has_loan_records" :loan="form.loan" :errors="form.errors" prefix="loan." />
                </template>
            </template>

            <div v-if="isRealEstate" class="rounded-xl border border-fin-grey-200">
                <button type="button" class="flex w-full items-center justify-between px-4 py-3 text-left text-sm font-medium text-fin-charcoal" :aria-expanded="showPurchase" @click="showPurchase = !showPurchase">
                    <span>
                        How it was bought
                        <span class="block text-xs font-normal text-fin-grey-500">Optional. The Real Estate Projector measures returns on the cash put in, and depreciates the building, from these.</span>
                    </span>
                    <span aria-hidden="true">{{ showPurchase ? '−' : '+' }}</span>
                </button>

                <div v-if="showPurchase" class="flex flex-col gap-4 border-t border-fin-grey-200 px-4 py-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <Field label="Purchase price" prefix="$" :error="form.errors.purchase_price">
                            <input v-model.number="form.purchase_price" type="number" min="0" step="0.01">
                        </Field>
                        <Field label="Bought on" :error="form.errors.purchased_on">
                            <input v-model="form.purchased_on" type="date">
                        </Field>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <Field label="Down payment" prefix="$" hint="Blank: the price less what was borrowed." :error="form.errors.down_payment">
                            <input v-model.number="form.down_payment" type="number" min="0" step="0.01">
                        </Field>
                        <Field label="Closing costs" prefix="$" :error="form.errors.closing_costs">
                            <input v-model.number="form.closing_costs" type="number" min="0" step="0.01">
                        </Field>
                        <Field label="Improvements" prefix="$" hint="Made before it was rented." :error="form.errors.improvements">
                            <input v-model.number="form.improvements" type="number" min="0" step="0.01">
                        </Field>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <Field label="Land" suffix="% of price" :hint="`Never depreciated. Blank: ${landPercent}%.`" :error="form.errors.land_percent">
                            <input v-model.number="form.land_percent" type="number" min="0" max="100" step="0.1" :placeholder="String(landPercent)">
                        </Field>
                        <Field label="First rented" hint="Depreciation starts. Blank: when bought." :error="form.errors.placed_in_service_on">
                            <input v-model="form.placed_in_service_on" type="date">
                        </Field>
                        <Field label="Vacancy" suffix="% of rent" hint="Rent lost between tenants." :error="form.errors.vacancy_rate">
                            <input v-model.number="form.vacancy_rate" type="number" min="0" max="100" step="0.1" placeholder="0">
                        </Field>
                    </div>
                </div>
            </div>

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
