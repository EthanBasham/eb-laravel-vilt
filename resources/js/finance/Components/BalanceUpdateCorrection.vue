<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { money } from '../lib/format';

/**
 * Corrects a kept balance update in place: each of its lines as it was
 * recorded, with an input for its figure. Only the figures change — the
 * accounts it lists and when it was taken stay as they were.
 *
 * The live update (the latest, taken this month) passes its corrections on
 * to today's balances; any other is a record, and only it changes.
 */
const props = defineProps({
    // The update, with its lines as [{ id, name, side, balance, is_changed }].
    update: { type: Object, required: true },
});

const emit = defineEmits(['close']);

const form = useForm({
    balances: Object.fromEntries(props.update.lines.map((line) => [line.id, line.balance])),
});

const totalOf = (side) => props.update.lines
    .filter((line) => line.side === side)
    .reduce((sum, line) => sum + (Number(form.balances[line.id]) || 0), 0);

const netWorth = computed(() => totalOf('asset') - totalOf('liability'));

// Focusing an input selects its figure, as on the quick balance update.
const selectAll = (event) => {
    const input = event.target;

    setTimeout(() => input.select());
};

const save = () => {
    form
        .transform((data) => ({ lines: Object.entries(data.balances).map(([id, balance]) => ({ id: Number(id), balance })) }))
        .put(`/finance/glance/balance-updates/${props.update.id}`, { preserveScroll: true, onSuccess: () => emit('close') });
};

const errorMessages = computed(() => [...new Set(Object.values(form.errors))]);
</script>

<template>
    <form class="flex flex-col gap-3 bg-fin-cream-50/60 px-14 py-3 text-xs" @submit.prevent="save">
        <p class="text-fin-grey-500">
            {{ update.is_live ? 'Correcting the latest update sets today\'s balances too.' : 'Only this record changes; today\'s balances stay as they are.' }}
        </p>

        <ul v-if="errorMessages.length" class="rounded-xl bg-fin-red-100 px-4 py-3 text-sm text-fin-red-600">
            <li v-for="message in errorMessages" :key="message">{{ message }}</li>
        </ul>

        <div class="grid gap-x-8 gap-y-1.5 sm:grid-cols-2">
            <label v-for="line in update.lines" :key="line.id" class="flex items-center justify-between gap-3">
                <span class="text-fin-charcoal">{{ line.name }}</span>
                <span class="fin-field has-prefix relative block w-32">
                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-fin-grey-400">{{ line.side === 'liability' ? '−$' : '$' }}</span>
                    <input
                        v-model.number="form.balances[line.id]" type="number" min="0" step="0.01" required
                        class="text-right tabular-nums" @focus="selectAll"
                    >
                </span>
            </label>
        </div>

        <div class="flex items-center justify-end gap-3">
            <span class="text-sm tabular-nums text-fin-grey-600">{{ money(totalOf('asset')) }} − {{ money(totalOf('liability')) }} = <span class="font-semibold text-fin-black">{{ money(netWorth) }}</span></span>
            <button type="button" class="fin-btn fin-btn-quiet" @click="emit('close')">Cancel</button>
            <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">Save figures</button>
        </div>
    </form>
</template>
