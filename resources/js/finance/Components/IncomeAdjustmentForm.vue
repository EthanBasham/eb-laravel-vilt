<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { percentSigned } from '../lib/format';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Record or edit a change in what an income pays: a raise, a rent increase,
 * or — with an end date — hours cut for a while. Pay before and after are
 * each payment, in the income's own terms. A lasting change that has taken
 * effect becomes the income's amount; one still to come does when its day
 * comes.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The change being edited, or null to record one.
    adjustment: { type: Object, default: null },
    // The income it changes, as its props.
    income: { type: Object, required: true },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const today = () => new Date().toLocaleDateString('en-CA');
const blank = () => ({ flow_id: props.income.id, starts_on: today(), ends_on: '', previous_amount: props.income.amount, amount: null, notes: '' });

const form = useForm(blank());
const isTemporary = ref(false);
// A raise is often given as a percentage: typing one fills in the pay after.
const byPercent = ref(null);

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.defaults(blank());
    form.reset();
    byPercent.value = null;

    if (props.adjustment) {
        Object.keys(form.data()).forEach((key) => {
            form[key] = props.adjustment[key] ?? ((key === 'notes' || key === 'ends_on') ? '' : null);
        });
    }

    isTemporary.value = Boolean(props.adjustment?.is_temporary);
}, { immediate: true });

const perPayment = computed(() => ({
    hourly: '/ hr', weekly: '/ pay', biweekly: '/ pay', semimonthly: '/ pay', monthly: '/ mo', quarterly: '/ qtr', annual: '/ yr',
}[props.income.frequency] ?? ''));

const change = computed(() => (form.previous_amount > 0 && form.amount !== null && form.amount !== ''
    ? (form.amount / form.previous_amount - 1) * 100
    : null));

const applyPercent = () => {
    if (byPercent.value === null || byPercent.value === '' || !(form.previous_amount > 0)) return;

    form.amount = Math.round(form.previous_amount * (1 + byPercent.value / 100) * 100) / 100;
};

const save = () => {
    form.transform((data) => ({ ...data, ends_on: isTemporary.value ? data.ends_on : null }));

    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.adjustment) {
        form.patch(`/finance/income-adjustments/${props.adjustment.id}`, options);
    } else {
        form.post('/finance/income-adjustments', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="adjustment ? `Edit a change in ${income.name}` : `Record a change in ${income.name}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <p v-if="form.errors.flow_id" class="text-sm text-fin-red-600">{{ form.errors.flow_id }}</p>

            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Starting" :error="form.errors.starts_on">
                    <input v-model="form.starts_on" type="date" required>
                </Field>
                <Field v-if="isTemporary" label="Through" :error="form.errors.ends_on">
                    <input v-model="form.ends_on" type="date" required>
                </Field>
            </div>

            <label class="flex items-center gap-2 text-sm text-fin-charcoal">
                <input v-model="isTemporary" type="checkbox">
                Temporary — pay goes back to what it was after the last day
            </label>

            <div class="grid gap-4 sm:grid-cols-3">
                <Field label="Pay before" prefix="$" :suffix="perPayment" :error="form.errors.previous_amount">
                    <input v-model.number="form.previous_amount" type="number" min="0.01" step="0.01" required>
                </Field>
                <Field label="Change by" suffix="%" hint="Optional: fills in the pay after.">
                    <input v-model.number="byPercent" type="number" step="0.01" @input="applyPercent">
                </Field>
                <Field :label="isTemporary ? 'Pay during' : 'Pay after'" prefix="$" :suffix="perPayment" :hint="change === null ? '' : percentSigned(change)" :error="form.errors.amount">
                    <input v-model.number="form.amount" type="number" min="0" step="0.01" required>
                </Field>
            </div>

            <p class="text-xs text-fin-grey-500">
                <template v-if="isTemporary">
                    Payments in these days land at the pay during, as a share of what the income paid then. Its amount
                    and its monthly figure on Income &amp; expenses stay as they are.
                </template>
                <template v-else>
                    Once it has started, the pay after becomes the income's amount, and earlier payments land at the
                    pay before on the glance pages. A change still to come takes over on its day. Don't also count a
                    raise you record here in the income's yearly growth.
                </template>
            </p>

            <Field label="Notes" hint="Optional." :error="form.errors.notes">
                <input v-model="form.notes" type="text" maxlength="255" :placeholder="isTemporary ? 'Hours cut to 32 a week' : 'Annual raise'">
            </Field>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ adjustment ? 'Save changes' : 'Record' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
