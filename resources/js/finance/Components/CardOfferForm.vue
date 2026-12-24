<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import SegmentedChoice from './SegmentedChoice.vue';
import { today } from '../lib/format';

/**
 * Add or edit what a credit card came with for a while: a welcome bonus for
 * spending so much by a day, or an intro APR until one.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The card it belongs to, as { id, name }.
    card: { type: Object, required: true },
    // The offer being edited, or null to add one.
    offer: { type: Object, default: null },
});

const emit = defineEmits(['close', 'remove']);

const kinds = [{ value: 'welcome_bonus', label: 'Welcome bonus' }, { value: 'intro_apr', label: 'Intro APR' }];
const dialog = ref(null);
const form = useForm(() => ({ kind: 'welcome_bonus', bonus: null, spend: null, rate: 0, starts_on: today(), ends_on: '' }));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.reset();

    if (props.offer) {
        Object.keys(form.data()).forEach((key) => { form[key] = props.offer[key]; });
        form.rate ??= 0;
    }
}, { immediate: true });

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.offer) {
        form.patch(`/finance/card-offers/${props.offer.id}`, options);
    } else {
        form.post(`/finance/fleet/${props.card.id}/card-offers`, options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="offer ? 'Edit the offer' : `Add an offer to ${card.name}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <SegmentedChoice v-if="!offer" v-model="form.kind" name="offer-kind" label="Kind of offer" :options="kinds" />

            <div v-if="form.kind === 'welcome_bonus'" class="grid gap-4 sm:grid-cols-2">
                <Field label="Bonus" prefix="$" :error="form.errors.bonus">
                    <input v-model.number="form.bonus" type="number" min="0.01" step="0.01" required>
                </Field>
                <Field label="For spending" prefix="$" :error="form.errors.spend">
                    <input v-model.number="form.spend" type="number" min="0.01" step="0.01" required>
                </Field>
            </div>
            <Field v-else label="Intro APR" suffix="%" :hint="`${card.annual_rate}% after it ends.`" :error="form.errors.rate">
                <input v-model.number="form.rate" type="number" min="0" max="100" step="0.01" required>
            </Field>

            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Card opened" :error="form.errors.starts_on">
                    <input v-model="form.starts_on" type="date" required>
                </Field>
                <Field :label="form.kind === 'welcome_bonus' ? 'Spend it by' : 'Ends on'" :error="form.errors.ends_on">
                    <input v-model="form.ends_on" type="date" required>
                </Field>
            </div>

            <div class="mt-2 flex justify-end gap-2">
                <button v-if="offer" type="button" class="fin-btn fin-btn-danger mr-auto" @click="emit('remove', offer)">Remove</button>
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ offer ? 'Save changes' : 'Add' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
