<script setup>
import { useForm } from '@inertiajs/vue3';
import { IconPlus, IconTrash } from '@tabler/icons-vue';
import { ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * A mortgage's escrow over time: each amount and the month it was first
 * paid. It changes most years, so this is where past years are filled in and
 * the next one's notice is entered ahead of time.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The loan, as its holding props.
    loan: { type: Object, default: null },
});

const emit = defineEmits(['close']);
const dialog = ref(null);

const form = useForm({ entries: [] });

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.entries = (props.loan?.escrow_entries ?? []).map((entry) => ({ ...entry }));

    if (!form.entries.length) form.entries.push({ from: null, amount: null });
}, { immediate: true });

// The first problem with any row, shown once under the list.
const error = () => Object.values(form.errors)[0] ?? '';

const save = () => {
    form.transform((data) => ({ entries: data.entries.map((entry) => ({ ...entry, from: entry.from || null })) }))
        .put(`/finance/fleet/${props.loan.id}/escrow`, { preserveScroll: true, onSuccess: () => dialog.value?.close() });
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="`Escrow of ${loan?.name ?? 'loan'}`" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <p class="text-sm text-fin-grey-600">Each amount is paid until the next one starts. Leave the first month blank if you don't know when it began, and use $0 for months with none.</p>

            <div v-for="(entry, index) in form.entries" :key="index" class="flex items-end gap-3">
                <Field class="flex-1" label="From">
                    <input v-model="entry.from" type="month">
                </Field>
                <Field class="flex-1" label="Escrow a month" prefix="$">
                    <input v-model.number="entry.amount" type="number" min="0" step="0.01" required>
                </Field>
                <button type="button" class="fin-icon-btn mb-1.5" :aria-label="`Remove escrow ${index + 1}`" @click="form.entries.splice(index, 1)"><IconTrash :size="16" /></button>
            </div>

            <p v-if="form.hasErrors" class="text-xs text-fin-red-600">{{ error() }}</p>

            <div>
                <button type="button" class="fin-btn fin-btn-quiet" @click="form.entries.push({ from: null, amount: null })"><IconPlus :size="16" /> Amount</button>
            </div>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">Save escrow</button>
            </div>
        </form>
    </FinDialog>
</template>
