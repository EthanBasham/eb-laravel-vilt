<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import FinDialog from './FinDialog.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Makes a one-time expense of a charge nothing planned was for, and approves
 * the charge against it. The amount, day and account are the charge's.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    charge: { type: Object, default: null },
});

const emit = defineEmits(['close']);
const dialog = ref(null);
const page = usePage();
const form = useForm({ name: '', category: 'other_expense', is_essential: false });

const categories = computed(() => Object.entries(page.props.lists.flow_categories.expense).filter(([, category]) => !category.itemized));
const error = computed(() => Object.values(form.errors)[0]);

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    Object.assign(form, { name: props.charge.merchant, category: 'other_expense', is_essential: false });
}, { immediate: true });

// Each category says whether it is usually essential.
const onCategory = () => { form.is_essential = page.props.lists.flow_categories.expense[form.category]?.essential ?? false; };

const save = () => form.post(`/finance/transactions/${props.charge.id}/expense`, {
    preserveScroll: true,
    onSuccess: () => dialog.value?.close(),
});
</script>

<template>
    <FinDialog ref="dialog" :open="open" title="New one-time expense" @close="emit('close')">
        <form v-if="charge" class="flex flex-col gap-4 text-sm" @submit.prevent="save">
            <p class="flex justify-between gap-4 rounded-xl bg-fin-cream-50 px-4 py-3">
                <span class="truncate">{{ asDate(charge.on, { month: 'short', day: 'numeric' }) }} · {{ charge.merchant }}</span>
                <span class="tabular-nums">{{ moneyExact(charge.amount) }}</span>
            </p>

            <label class="fin-field flex flex-col gap-1">
                <span>Name</span>
                <input v-model="form.name" type="text" maxlength="255" required>
            </label>

            <label class="fin-field flex flex-col gap-1">
                <span>Category</span>
                <select v-model="form.category" @change="onCategory">
                    <option v-for="[value, category] in categories" :key="value" :value="value">{{ category.label }}</option>
                </select>
            </label>

            <label class="flex items-center gap-2">
                <input v-model="form.is_essential" type="checkbox">
                <span>Essential</span>
            </label>

            <p v-if="error" class="text-fin-red-600">{{ error }}</p>

            <div class="flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing || !form.name.trim()">Add and approve</button>
            </div>
        </form>
    </FinDialog>
</template>
