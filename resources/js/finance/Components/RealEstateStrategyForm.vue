<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Build or edit one real estate strategy: how it pays for each property it
 * buys, and how many it stops at. Everything else — the property, the
 * loans on offer, the cash put in — is the plan's, shared by every
 * strategy.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    strategy: { type: Object, default: null },
    financing: { type: Object, required: true },
});

const emit = defineEmits(['close']);

const dialog = ref(null);

const blank = {
    name: '',
    financing: 'mortgage',
    down_percent: 25,
    max_properties: null,
};

const form = useForm({ ...blank });

// An emptied number field is '', which is this form's way of saying "blank".
form.transform((data) => Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    Object.keys(blank).forEach((key) => {
        form[key] = props.strategy ? props.strategy[key] : blank[key];
    });

    if (props.strategy && form.down_percent === null) {
        form.down_percent = blank.down_percent;
    }
}, { immediate: true });

const way = computed(() => props.financing[form.financing]);

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.strategy) {
        form.patch(`/finance/real-estate/strategies/${props.strategy.id}`, options);
    } else {
        form.post('/finance/real-estate/strategies', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="strategy ? `Edit ${strategy.name}` : 'Build a real estate strategy'" @close="emit('close')">
        <form class="flex flex-col gap-5" @submit.prevent="save">
            <Field label="Name" :error="form.errors.name">
                <input v-model="form.name" type="text" required maxlength="80" placeholder="25% down">
            </Field>

            <div class="grid items-start gap-4 sm:grid-cols-2">
                <Field label="Pay for each purchase with" :hint="way.description" :error="form.errors.financing">
                    <select v-model="form.financing">
                        <option v-for="(option, key) in financing" :key="key" :value="key">{{ option.label }}</option>
                    </select>
                </Field>
                <Field v-if="form.financing === 'mortgage'" label="Down payment" suffix="%" hint="Of the price. The plan sets the rate and term." :error="form.errors.down_percent">
                    <input v-model.number="form.down_percent" type="number" min="0" max="100" step="0.5" required>
                </Field>
            </div>

            <Field label="Stop after buying" suffix="properties" hint="Blank keeps buying whenever the cash allows." :error="form.errors.max_properties">
                <input v-model.number="form.max_properties" type="number" min="0" max="100" step="1" placeholder="No limit">
            </Field>

            <div class="mt-1 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ strategy ? 'Save changes' : 'Add strategy' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
