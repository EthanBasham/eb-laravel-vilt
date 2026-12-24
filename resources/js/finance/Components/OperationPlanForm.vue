<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Build or edit one Operation Plan: an outlook, a retirement age and a
 * strategy of each kind. Everything but the name may be left as entered.
 *
 * Roth conversions are offered only to someone with traditional money to
 * convert, or to a plan that already has a strategy for them.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    plan: { type: Object, default: null },
    profile: { type: Object, required: true },
    outlooks: { type: Array, required: true },
    socialSecurityStrategies: { type: Array, required: true },
    withdrawalStrategies: { type: Array, required: true },
    conversionStrategies: { type: Array, required: true },
    savingsStrategies: { type: Array, required: true },
    realEstateStrategies: { type: Array, required: true },
    hasTraditional: { type: Boolean, required: true },
});

const emit = defineEmits(['close']);

const dialog = ref(null);

const blank = {
    name: '',
    outlook_id: null,
    retirement_age: null,
    health_premium: null,
    social_security_strategy_id: null,
    withdrawal_strategy_id: null,
    conversion_strategy_id: null,
    savings_strategy_id: null,
    real_estate_strategy_id: null,
    purchase_cushion: null,
};

const form = useForm({ ...blank });

// An emptied number field is '', which is this form's way of saying "blank".
form.transform((data) => Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    Object.keys(blank).forEach((key) => {
        form[key] = props.plan ? props.plan[key] : blank[key];
    });
}, { immediate: true });

const showsConversions = computed(() => props.hasTraditional || Boolean(props.plan?.conversion_strategy_id));

// Medicare begins at 65. A premium set for an earlier age is kept, unused.
const isBeforeMedicare = computed(() => (Number(form.retirement_age) || props.profile.retirement_age) < 65 && props.profile.age < 65);

const rentalsHint = computed(() => {
    if (!props.realEstateStrategies.length) return 'Build strategies in the Real Estate Strategizer to use one here.';

    const strategy = props.realEstateStrategies.find((candidate) => candidate.id === form.real_estate_strategy_id);

    if (!strategy) return "With the plan's own taxable savings, until you retire.";

    return `${strategy.description}.${strategy.is_partial ? ' A plan only runs its purchases: borrowing against equity and exchanges are left out.' : ''}`;
});

const claimingHint = computed(() => {
    if (!props.socialSecurityStrategies.length) return 'Build claiming strategies on the Social Security tab to use one here.';
    if (!props.profile.has_benefit) return 'Enter a monthly benefit on the Social Security tab first: without one, a claim pays nothing.';

    return 'As entered is the Social Security on Income & expenses, if any.';
});

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.plan) {
        form.patch(`/finance/plans/${props.plan.id}`, options);
    } else {
        form.post('/finance/plans', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="plan ? `Edit ${plan.name}` : 'Build a plan'" wide @close="emit('close')">
        <form class="flex flex-col gap-5" @submit.prevent="save">
            <div class="grid items-start gap-4 sm:grid-cols-2">
                <Field label="Name" :error="form.errors.name">
                    <input v-model="form.name" type="text" required maxlength="80" placeholder="Retire at 58">
                </Field>
                <Field label="Outlook" hint="How incomes, prices and markets go." :error="form.errors.outlook_id">
                    <select v-model="form.outlook_id">
                        <option :value="null">As entered</option>
                        <option v-for="outlook in outlooks" :key="outlook.id" :value="outlook.id">{{ outlook.name }}</option>
                    </select>
                </Field>
                <Field label="Retire at" hint="Pay with no end date stops that year. Your Social Security benefit is not recalculated for fewer working years." :error="form.errors.retirement_age">
                    <input v-model.number="form.retirement_age" type="number" min="30" :max="Math.min(90, profile.life_expectancy - 1)" step="1" :placeholder="`${profile.retirement_age}, as entered`">
                </Field>
                <Field v-if="isBeforeMedicare" label="Health insurance until 65" prefix="$" suffix="/ mo" hint="In today's dollars, before any subsidy, from retirement until Medicare. Enter 0 if you are covered another way or it is already in your expenses." :error="form.errors.health_premium">
                    <input v-model.number="form.health_premium" type="number" min="0" max="99999" step="any">
                </Field>
                <Field label="Saving while you work" :hint="savingsStrategies.length ? 'What goes into each account, and when that changes.' : 'Build savings strategies on this page to use one here.'" :error="form.errors.savings_strategy_id">
                    <select v-model="form.savings_strategy_id">
                        <option :value="null">As entered</option>
                        <option v-for="strategy in savingsStrategies" :key="strategy.id" :value="strategy.id">{{ strategy.name }}</option>
                    </select>
                </Field>
                <Field label="Buy rentals" :hint="rentalsHint" :error="form.errors.real_estate_strategy_id">
                    <select v-model="form.real_estate_strategy_id">
                        <option :value="null">None</option>
                        <option v-for="strategy in realEstateStrategies" :key="strategy.id" :value="strategy.id">{{ strategy.name }}</option>
                    </select>
                </Field>
                <Field v-if="form.real_estate_strategy_id" label="Savings a purchase must leave" prefix="$" hint="In today's dollars, in your taxable accounts, on top of the strategizer's reserve months. Blank is none." :error="form.errors.purchase_cushion">
                    <input v-model.number="form.purchase_cushion" type="number" min="0" max="999999999" step="any">
                </Field>
                <Field label="Claim Social Security" :hint="claimingHint" :error="form.errors.social_security_strategy_id">
                    <select v-model="form.social_security_strategy_id">
                        <option :value="null">As entered</option>
                        <option v-for="strategy in socialSecurityStrategies" :key="strategy.id" :value="strategy.id">{{ strategy.name }}</option>
                    </select>
                </Field>
                <Field label="Withdrawals" hint="The order accounts are spent in, and how much. The outlook, age and claim are this plan's, not the strategy's." :error="form.errors.withdrawal_strategy_id">
                    <select v-model="form.withdrawal_strategy_id">
                        <option :value="null">What each year needs, savings first</option>
                        <option v-for="strategy in withdrawalStrategies" :key="strategy.id" :value="strategy.id">{{ strategy.name }}</option>
                    </select>
                </Field>
                <Field v-if="showsConversions" label="Roth conversions" hint="Optional." :error="form.errors.conversion_strategy_id">
                    <select v-model="form.conversion_strategy_id">
                        <option :value="null">None</option>
                        <option v-for="strategy in conversionStrategies" :key="strategy.id" :value="strategy.id">{{ strategy.name }}</option>
                    </select>
                </Field>
            </div>

            <div class="mt-1 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ plan ? 'Save changes' : 'Add plan' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
