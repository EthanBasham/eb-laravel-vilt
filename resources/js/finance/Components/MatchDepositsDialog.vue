<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import FinDialog from './FinDialog.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Confirms deposits together against the incomes they paid between them,
 * for when no one deposit pays any one income: a year's work on three
 * contracts sent as three payments. Only the totals are compared, and a
 * difference is shown but doesn't stop it.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    deposits: { type: Array, required: true },
    // { id, name, on }, `on` being a one-time income's day.
    incomes: { type: Array, required: true },
    // What each income was due around the last of the deposits: { id, amount }.
    dues: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'matched']);
const dialog = ref(null);
const search = ref('');
const form = useForm({ ids: [], flow_ids: [] });

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    form.ids = props.deposits.map((deposit) => deposit.id);
    form.flow_ids = [];
    search.value = '';
}, { immediate: true });

const dueOf = computed(() => new Map(props.dues.map((due) => [due.id, due.amount])));

// The incomes due then, and any ticked; the rest once searched for.
const listed = computed(() => {
    const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
    const rank = (income) => dueOf.value.get(income.id) ?? 0;

    return props.incomes
        .filter((income) => (words.length ? words.every((word) => income.name.toLowerCase().includes(word)) : dueOf.value.has(income.id) || form.flow_ids.includes(income.id)))
        .sort((a, b) => rank(b) - rank(a));
});

const cents = (amounts) => amounts.reduce((sum, amount) => sum + Math.round(amount * 100), 0);
const received = computed(() => cents(props.deposits.map((deposit) => -deposit.amount)) / 100);
const covered = computed(() => cents(form.flow_ids.map((id) => dueOf.value.get(id) ?? 0)) / 100);
const difference = computed(() => cents([received.value, -covered.value]) / 100);
const error = computed(() => Object.values(form.errors)[0]);

const save = () => form.post('/finance/transactions/match', {
    preserveScroll: true,
    onSuccess: () => {
        emit('matched');
        dialog.value?.close();
    },
});
</script>

<template>
    <FinDialog ref="dialog" :open="open" title="Match deposits to incomes" @close="emit('close')">
        <form class="flex flex-col gap-4 text-sm" @submit.prevent="save">
            <ul class="rounded-xl bg-fin-cream-50 px-4 py-2">
                <li v-for="deposit in deposits" :key="deposit.id" class="flex justify-between gap-4 py-1">
                    <span class="truncate">{{ asDate(deposit.on, { month: 'short', day: 'numeric' }) }} · {{ deposit.merchant }}</span>
                    <span class="tabular-nums">{{ moneyExact(-deposit.amount) }}</span>
                </li>
            </ul>

            <div>
                <p class="mb-2 font-medium text-fin-black">Which incomes did {{ deposits.length === 1 ? 'it' : 'they' }} pay?</p>
                <input v-model="search" type="text" placeholder="Search every income" aria-label="Search every income" autocomplete="off" @keydown.enter.prevent>
                <div class="mt-2 max-h-64 overflow-y-auto">
                    <label v-for="income in listed" :key="income.id" class="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-fin-cream-100">
                        <input v-model="form.flow_ids" type="checkbox" :value="income.id">
                        <span class="flex-1">{{ income.name }}<span v-if="income.on" class="ml-1.5 text-xs text-fin-grey-500">{{ asDate(income.on) }}</span></span>
                        <span class="tabular-nums text-fin-grey-500">{{ dueOf.has(income.id) ? `${moneyExact(dueOf.get(income.id))} due` : 'Nothing due then' }}</span>
                    </label>
                    <p v-if="!listed.length" class="px-2 py-2 text-fin-grey-500">{{ search ? 'No income by that name.' : 'No income was due around then. Search for one.' }}</p>
                </div>
            </div>

            <div class="flex items-baseline justify-between border-t border-fin-grey-200 pt-3" aria-live="polite">
                <span>{{ moneyExact(covered) }} due of {{ moneyExact(received) }} received</span>
                <span v-if="form.flow_ids.length && difference === 0" class="font-medium text-fin-green-700">Matches exactly</span>
                <span v-else-if="form.flow_ids.length" class="font-medium text-fin-red-600">{{ moneyExact(Math.abs(difference)) }} {{ difference > 0 ? 'more' : 'less' }} than due</span>
            </div>

            <p v-if="error" class="text-fin-red-600">{{ error }}</p>

            <div class="flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing || !form.flow_ids.length">Confirm match</button>
            </div>
        </form>
    </FinDialog>
</template>
