<script setup>
import { useForm } from '@inertiajs/vue3';
import { IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import FinDialog from './FinDialog.vue';
import FlowPicker from './FlowPicker.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Splits a charge, or several paid together, between expenses: rent and the
 * water bill paid as one. The parts become each expense's actual, so they
 * have to add up exactly; until its amount is typed, the last part is
 * whatever the others leave.
 *
 * One charge's parts are handed back (`split`) for its row to hold until it
 * is approved. Several charges have no one row to hold them, so they are
 * approved here.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    charges: { type: Array, required: true },
    // { id, name, category_label }.
    expenses: { type: Array, required: true },
});

const emit = defineEmits(['close', 'split']);
const dialog = ref(null);
const form = useForm({ ids: [], lines: [] });

let nextKey = 0;
const lineOf = (flowId = null, amount = null, isTyped = false) => ({ key: nextKey++, flow_id: flowId, amount, isTyped });

const cents = (amounts) => amounts.reduce((sum, amount) => sum + Math.round(Number(amount || 0) * 100), 0);
const total = computed(() => cents(props.charges.map((charge) => charge.amount)));
const left = computed(() => total.value - cents(form.lines.map((line) => line.amount)));
const error = computed(() => Object.values(form.errors)[0]);
const isReady = computed(() => left.value === 0 && form.lines.length > 1 && form.lines.every((line) => line.flow_id && Number(line.amount) > 0));

watch(() => props.open, (open) => {
    if (!open) return;

    const [charge] = props.charges;

    form.clearErrors();
    form.ids = props.charges.map(({ id }) => id);
    form.lines = props.charges.length === 1 && charge.split
        ? charge.split.map((line, index) => lineOf(line.flow_id, line.amount, index < charge.split.length - 1))
        : [lineOf(charge.flow_id), lineOf()];
}, { immediate: true });

const fillRest = () => {
    const rest = form.lines.findLast((line) => !line.isTyped);

    if (!rest) return;

    const amount = total.value - cents(form.lines.filter((line) => line !== rest).map((line) => line.amount));
    rest.amount = amount > 0 && form.lines.some((line) => line.isTyped) ? amount / 100 : null;
};
const onTyped = (line) => {
    line.isTyped = line.amount !== null && line.amount !== '';
    fillRest();
};
const add = () => {
    form.lines.push(lineOf());
    fillRest();
};
const remove = (index) => {
    form.lines.splice(index, 1);
    fillRest();
};

const partsOf = (lines) => lines.map(({ flow_id: flowId, amount }) => ({ flow_id: flowId, amount: Number(amount) }));
const isOne = computed(() => props.charges.length === 1);
const save = () => {
    if (isOne.value) {
        emit('split', partsOf(form.lines));
        dialog.value?.close();

        return;
    }

    form.transform(({ ids, lines }) => ({ ids, lines: partsOf(lines) })).post('/finance/transactions/split', {
        preserveScroll: true,
        onSuccess: () => {
            emit('split', null);
            dialog.value?.close();
        },
    });
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" title="Split between expenses" @close="emit('close')">
        <form class="flex flex-col gap-4 text-sm" @submit.prevent="save">
            <ul class="rounded-xl bg-fin-cream-50 px-4 py-2">
                <li v-for="charge in charges" :key="charge.id" class="flex justify-between gap-4 py-1">
                    <span class="truncate">{{ asDate(charge.on, { month: 'short', day: 'numeric' }) }} · {{ charge.merchant }}</span>
                    <span class="tabular-nums">{{ moneyExact(charge.amount) }}</span>
                </li>
            </ul>

            <div class="flex flex-col gap-2">
                <div v-for="(line, index) in form.lines" :key="line.key" class="flex items-center gap-2">
                    <FlowPicker v-model="line.flow_id" class="min-w-0 flex-1" :choices="expenses" placeholder="Pick an expense" :label="`Part ${index + 1}`" />
                    <div class="w-32 shrink-0">
                        <input v-model="line.amount" type="number" step="0.01" min="0.01" inputmode="decimal" placeholder="Amount" class="text-right tabular-nums" :aria-label="`Amount of part ${index + 1}`" @input="onTyped(line)">
                    </div>
                    <button type="button" class="fin-icon-btn" :disabled="form.lines.length <= 2" :aria-label="`Remove part ${index + 1}`" title="Remove" @click="remove(index)"><IconTrash :size="16" /></button>
                </div>
                <button type="button" class="fin-btn fin-btn-quiet self-start" @click="add"><IconPlus :size="16" /> Another expense</button>
            </div>

            <div class="flex items-baseline justify-between border-t border-fin-grey-200 pt-3" aria-live="polite">
                <span>{{ moneyExact((total - left) / 100) }} of {{ moneyExact(total / 100) }}</span>
                <span v-if="left === 0" class="font-medium text-fin-green-700">Adds up</span>
                <span v-else class="font-medium text-fin-red-600">{{ moneyExact(Math.abs(left) / 100) }} {{ left > 0 ? 'left to place' : 'too much' }}</span>
            </div>

            <p v-if="error" class="text-fin-red-600">{{ error }}</p>

            <div class="flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing || !isReady">{{ isOne ? 'Use this split' : 'Approve split' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
