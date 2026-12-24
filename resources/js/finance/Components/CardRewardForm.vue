<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Add or edit one of a credit card's bonus categories: "Groceries, 4%, up to
 * $6,000 a year". Tied to an expense category, the card is suggested for
 * expenses of that kind that earn less elsewhere.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The card it belongs to, as { id, name, cashback_rate }.
    card: { type: Object, required: true },
    // The category being edited, or null to add one.
    reward: { type: Object, default: null },
});

const emit = defineEmits(['close', 'remove']);

const lists = computed(() => usePage().props.lists);
const dialog = ref(null);
const hasCap = ref(false);

const form = useForm(() => ({
    name: '',
    flow_category: null,
    rate: 3,
    cap_amount: null,
    cap_period: 'quarter',
}));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    if (props.reward) {
        Object.keys(form.data()).forEach((key) => {
            form[key] = props.reward[key];
        });
        form.cap_period ??= 'quarter';
        hasCap.value = props.reward.cap_amount !== null;

        return;
    }

    form.reset();
    hasCap.value = false;
}, { immediate: true });

// Naming the category after the expense category it matches, until a name is typed.
const onCategoryChange = () => {
    if (!props.reward && !form.name && form.flow_category) {
        form.name = lists.value.flow_categories.expense[form.flow_category]?.label ?? '';
    }
};

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    form.transform((data) => ({
        ...data,
        cap_amount: hasCap.value ? data.cap_amount : null,
        cap_period: hasCap.value ? data.cap_period : null,
    }));

    if (props.reward) {
        form.patch(`/finance/card-rewards/${props.reward.id}`, options);
    } else {
        form.post(`/finance/fleet/${props.card.id}/card-rewards`, options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="reward ? `Edit ${reward.name}` : `Add a bonus category to ${card.name}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Matches expenses in" hint="Optional. Lets the card be suggested for them." :error="form.errors.flow_category">
                    <select v-model="form.flow_category" @change="onCategoryChange">
                        <option :value="null">No category in particular</option>
                        <option v-for="(category, key) in lists.flow_categories.expense" :key="key" :value="key">{{ category.label }}</option>
                    </select>
                </Field>
                <Field label="Name" :error="form.errors.name">
                    <input v-model="form.name" type="text" required maxlength="60" placeholder="e.g. Groceries">
                </Field>
            </div>

            <Field label="Cashback" suffix="%" :hint="`The card's base rate is ${card.cashback_rate ?? 0}%.`" :error="form.errors.rate">
                <input v-model.number="form.rate" type="number" min="0.01" max="100" step="0.01" required>
            </Field>

            <label class="flex items-center gap-2 text-sm text-fin-charcoal">
                <input v-model="hasCap" type="checkbox">
                Capped — spending past a limit earns the base rate
            </label>

            <div v-if="hasCap" class="grid gap-4 sm:grid-cols-2">
                <Field label="Up to" prefix="$" :error="form.errors.cap_amount">
                    <input v-model.number="form.cap_amount" type="number" min="1" step="1" required>
                </Field>
                <Field label="Resets" :error="form.errors.cap_period">
                    <select v-model="form.cap_period">
                        <option v-for="(period, key) in lists.card_reward_periods" :key="key" :value="key">{{ period.label }}</option>
                    </select>
                </Field>
            </div>

            <div class="mt-2 flex justify-end gap-2">
                <button v-if="reward" type="button" class="fin-btn fin-btn-danger mr-auto" @click="emit('remove', reward)">Remove</button>
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ reward ? 'Save changes' : 'Add' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
