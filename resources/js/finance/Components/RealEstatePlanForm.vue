<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import { money } from '../lib/format';

/**
 * The Real Estate Strategizer's plan: what every strategy is run on. Where
 * it starts (rentals already owned, accounts drawn on), the cash put in each
 * month, the property it buys more of, the loans on offer and the market.
 * Saved whole; the page comes back with every strategy run on it again.
 *
 * Inflation is the outlook's, or the profile's as entered. A blank
 * appreciation or rent growth follows the fleet and inflation; each
 * placeholder says what it comes to.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    plan: { type: Object, required: true },
    fleet: { type: Object, required: true },
    assumptions: { type: Object, required: true },
    outlooks: { type: Array, required: true },
    // The profile's: what the plan runs at as entered.
    profileInflation: { type: Number, required: true },
});

const emit = defineEmits(['close']);

const dialog = ref(null);

const fields = [
    'years', 'starting_cash', 'monthly_contribution', 'cash_yield', 'reserve_months', 'price', 'monthly_rent', 'property_tax', 'insurance',
    'monthly_hoa', 'maintenance_percent', 'management_percent', 'vacancy_rate', 'closing_percent', 'mortgage_rate', 'term_years',
    'refinance_percent', 'second_rate', 'second_term_years', 'minimum_dscr', 'selling_percent', 'appreciation', 'rent_growth',
    'stress_appreciation', 'stress_rates', 'stress_rent',
];

const form = useForm({ ...Object.fromEntries(fields.map((field) => [field, null])), outlook_id: null, flotilla_ids: null, account_ids: [] });

// 'all' follows every rental as they come and go; 'chosen' is the ticked ones only.
const owned = ref('all');
const chosen = ref([]);

form.transform((data) => ({
    ...Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])),
    flotilla_ids: owned.value === 'all' ? null : chosen.value,
}));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    fields.forEach((field) => { form[field] = props.plan[field]; });
    form.outlook_id = props.plan.outlook_id;
    form.account_ids = [...props.plan.account_ids];
    owned.value = props.plan.flotilla_ids === null ? 'all' : 'chosen';
    chosen.value = props.plan.flotilla_ids === null
        ? props.fleet.flotillas.filter((flotilla) => flotilla.is_included).map((flotilla) => flotilla.id)
        : [...props.plan.flotilla_ids];
}, { immediate: true });

const save = () => {
    form.put('/finance/real-estate/plan', { preserveScroll: true, onSuccess: () => dialog.value?.close() });
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" title="The plan every strategy runs on" wide @close="emit('close')">
        <form class="flex flex-col gap-6" @submit.prevent="save">
            <fieldset>
                <legend class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-fin-grey-400">Where it starts</legend>

                <div v-if="fleet.flotillas.length" class="mb-4">
                    <p class="mb-2 text-xs font-medium text-fin-grey-600">Real estate already owned</p>
                    <div class="flex flex-wrap gap-4 text-sm">
                        <label class="flex items-center gap-2"><input v-model="owned" type="radio" value="all"> Every rental in the fleet</label>
                        <label class="flex items-center gap-2"><input v-model="owned" type="radio" value="chosen"> Only these</label>
                    </div>
                    <div v-if="owned === 'chosen'" class="mt-2 grid gap-1.5 sm:grid-cols-2">
                        <label v-for="flotilla in fleet.flotillas" :key="flotilla.id" class="flex items-center gap-2 text-sm">
                            <input v-model="chosen" type="checkbox" :value="flotilla.id">
                            {{ flotilla.name }}
                            <span class="text-xs text-fin-grey-500">{{ money(flotilla.equity) }} equity<template v-if="!flotilla.is_rental"> · not rented</template></span>
                        </label>
                    </div>
                    <p v-if="form.errors.flotilla_ids" class="mt-1 text-xs text-fin-red-600">{{ form.errors.flotilla_ids }}</p>
                </div>

                <div v-if="fleet.accounts.length" class="mb-4">
                    <p class="mb-2 text-xs font-medium text-fin-grey-600">Accounts whose balance goes towards it</p>
                    <div class="grid gap-1.5 sm:grid-cols-2">
                        <label v-for="account in fleet.accounts" :key="account.id" class="flex items-center gap-2 text-sm">
                            <input v-model="form.account_ids" type="checkbox" :value="account.id">
                            {{ account.name }}
                            <span class="text-xs text-fin-grey-500">{{ money(account.value) }}</span>
                        </label>
                    </div>
                    <p v-if="form.errors.account_ids" class="mt-1 text-xs text-fin-red-600">{{ form.errors.account_ids }}</p>
                </div>

                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Cash besides" prefix="$" hint="On top of any accounts ticked." :error="form.errors.starting_cash">
                        <input v-model.number="form.starting_cash" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Put in each month" prefix="$" hint="In today's dollars; rises with inflation." :error="form.errors.monthly_contribution">
                        <input v-model.number="form.monthly_contribution" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Cash earns" suffix="% / yr" hint="While it waits; taxed as interest." :error="form.errors.cash_yield">
                        <input v-model.number="form.cash_yield" type="number" min="0" max="20" step="0.1" required>
                    </Field>
                    <Field label="Keep in reserve" suffix="months" hint="Of every rental's costs and payments, before buying." :error="form.errors.reserve_months">
                        <input v-model.number="form.reserve_months" type="number" min="0" max="36" step="1" required>
                    </Field>
                    <Field label="Run for" suffix="years" :error="form.errors.years">
                        <input v-model.number="form.years" type="number" min="1" max="40" step="1" required>
                    </Field>
                </div>
            </fieldset>

            <fieldset>
                <legend class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-fin-grey-400">The property bought, at today's prices</legend>
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Price" prefix="$" hint="Rises with appreciation." :error="form.errors.price">
                        <input v-model.number="form.price" type="number" min="1000" step="0.01" required>
                    </Field>
                    <Field label="Rent" prefix="$" suffix="/ mo" :error="form.errors.monthly_rent">
                        <input v-model.number="form.monthly_rent" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Vacancy" suffix="%" hint="Of the rent." :error="form.errors.vacancy_rate">
                        <input v-model.number="form.vacancy_rate" type="number" min="0" max="100" step="0.5" required>
                    </Field>
                    <Field label="Property tax" prefix="$" suffix="/ yr" :error="form.errors.property_tax">
                        <input v-model.number="form.property_tax" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Insurance" prefix="$" suffix="/ yr" :error="form.errors.insurance">
                        <input v-model.number="form.insurance" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="HOA" prefix="$" suffix="/ mo" :error="form.errors.monthly_hoa">
                        <input v-model.number="form.monthly_hoa" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Upkeep" suffix="% / yr" hint="Of its value." :error="form.errors.maintenance_percent">
                        <input v-model.number="form.maintenance_percent" type="number" min="0" max="20" step="0.1" required>
                    </Field>
                    <Field label="Management" suffix="%" hint="Of the rent collected." :error="form.errors.management_percent">
                        <input v-model.number="form.management_percent" type="number" min="0" max="50" step="0.5" required>
                    </Field>
                    <Field label="Closing costs" suffix="%" hint="Of the price, paid in cash." :error="form.errors.closing_percent">
                        <input v-model.number="form.closing_percent" type="number" min="0" max="15" step="0.1" required>
                    </Field>
                </div>
            </fieldset>

            <fieldset>
                <legend class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-fin-grey-400">Loans and the market</legend>
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Mortgage rate" suffix="%" :error="form.errors.mortgage_rate">
                        <input v-model.number="form.mortgage_rate" type="number" min="0" max="25" step="0.125" required>
                    </Field>
                    <Field label="Term" suffix="years" :error="form.errors.term_years">
                        <input v-model.number="form.term_years" type="number" min="1" max="40" step="1" required>
                    </Field>
                    <Field label="Rent must cover" suffix="× payment" hint="Rent less costs, for a lender to agree; often 1.0 to 1.25. Blank: never asked." :error="form.errors.minimum_dscr">
                        <input v-model.number="form.minimum_dscr" type="number" min="0.1" max="5" step="0.05" placeholder="Not asked">
                    </Field>
                    <Field label="Second loan rate" suffix="%" hint="Or a HELOC's, behind the mortgage." :error="form.errors.second_rate">
                        <input v-model.number="form.second_rate" type="number" min="0" max="25" step="0.125" required>
                    </Field>
                    <Field label="Second loan term" suffix="years" :error="form.errors.second_term_years">
                        <input v-model.number="form.second_term_years" type="number" min="1" max="40" step="1" required>
                    </Field>
                    <Field label="Cost to borrow equity" suffix="%" hint="Of a refinance or second loan." :error="form.errors.refinance_percent">
                        <input v-model.number="form.refinance_percent" type="number" min="0" max="15" step="0.1" required>
                    </Field>
                    <Field label="Selling costs" suffix="%" hint="Of the price, if sold." :error="form.errors.selling_percent">
                        <input v-model.number="form.selling_percent" type="number" min="0" max="15" step="0.5" required>
                    </Field>
                    <Field label="Appreciation" suffix="% / yr" :hint="`Blank: each rental's own rate, ${assumptions.default_appreciation}% for what is bought.`" :error="form.errors.appreciation">
                        <input v-model.number="form.appreciation" type="number" min="-20" max="20" step="0.1" :placeholder="String(assumptions.default_appreciation)">
                    </Field>
                    <Field label="Rent growth" suffix="% / yr" hint="Blank: inflation for what is bought, each rent's own change for what is owned." :error="form.errors.rent_growth">
                        <input v-model.number="form.rent_growth" type="number" min="-20" max="20" step="0.1" placeholder="Inflation">
                    </Field>
                    <Field label="Outlook" hint="Its inflation raises costs and contributions." :error="form.errors.outlook_id">
                        <select v-model="form.outlook_id">
                            <option :value="null">As entered ({{ profileInflation }}% inflation)</option>
                            <option v-for="outlook in outlooks" :key="outlook.id" :value="outlook.id">{{ outlook.name }} ({{ outlook.inflation_rate }}% inflation)</option>
                        </select>
                    </Field>
                </div>
            </fieldset>

            <fieldset>
                <legend class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-fin-grey-400">Stress tests</legend>
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Prices rise less by" suffix="pts / yr" hint="Off every property's appreciation." :error="form.errors.stress_appreciation">
                        <input v-model.number="form.stress_appreciation" type="number" min="0" max="20" step="0.25" required>
                    </Field>
                    <Field label="New loans cost more by" suffix="points" hint="Loans already owed keep their rate." :error="form.errors.stress_rates">
                        <input v-model.number="form.stress_rates" type="number" min="0" max="20" step="0.25" required>
                    </Field>
                    <Field label="Rent lost" suffix="%" hint="On top of vacancy: lower rents or longer gaps." :error="form.errors.stress_rent">
                        <input v-model.number="form.stress_rent" type="number" min="0" max="100" step="1" required>
                    </Field>
                </div>
            </fieldset>

            <div class="mt-1 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">Save the plan</button>
            </div>
        </form>
    </FinDialog>
</template>
