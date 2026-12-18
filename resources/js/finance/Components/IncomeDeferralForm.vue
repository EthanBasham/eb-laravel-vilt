<script setup>
import { useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Record or edit a deferral: an income's payments held back over some months
 * and paid together on a later day — quarterly contract pay taken in
 * December, say. The cash moves, and the tax on it with it.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The deferral being edited, or null to record one.
    deferral: { type: Object, default: null },
    // The income whose payments it holds, as { id, name }.
    income: { type: Object, required: true },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

// This year's pay, held through November and paid on New Year's Eve.
const year = new Date().getFullYear();
const blank = () => ({ flow_id: props.income.id, from_month: `${year}-01`, through_month: `${year}-11`, paid_on: `${year}-12-31`, notes: '' });

const form = useForm(blank());

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.defaults(blank());
    form.reset();

    if (props.deferral) {
        Object.keys(form.data()).forEach((key) => {
            form[key] = props.deferral[key] ?? (key === 'notes' ? '' : null);
        });
    }
}, { immediate: true });

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.deferral) {
        form.patch(`/finance/income-deferrals/${props.deferral.id}`, options);
    } else {
        form.post('/finance/income-deferrals', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="deferral ? `Edit the deferral of ${income.name}` : `Defer ${income.name}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <p v-if="form.errors.flow_id" class="text-sm text-fin-red-600">{{ form.errors.flow_id }}</p>

            <div class="grid gap-4 sm:grid-cols-3">
                <Field label="Hold payments from" :error="form.errors.from_month">
                    <input v-model="form.from_month" type="month" required>
                </Field>
                <Field label="Through" :error="form.errors.through_month">
                    <input v-model="form.through_month" type="month" required>
                </Field>
                <Field label="Paid on" :error="form.errors.paid_on">
                    <input v-model="form.paid_on" type="date" required>
                </Field>
            </div>

            <p class="text-xs text-fin-grey-500">
                Every payment due in those months lands on the day paid instead, all at once. The glance pages and the
                tax on what lands each year follow it, so pay held into January is taxed next year — don't also record
                an income shift for it. Its monthly figure on Income &amp; expenses stays its usual run rate.
            </p>

            <Field label="Notes" hint="Optional." :error="form.errors.notes">
                <input v-model="form.notes" type="text" maxlength="255" placeholder="Paid in December by agreement">
            </Field>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ deferral ? 'Save changes' : 'Record' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
