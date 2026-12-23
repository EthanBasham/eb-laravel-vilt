<script setup>
import { IconArrowBackUp, IconArrowsExchange, IconArrowsSplit, IconCurrencyDollar, IconEyeOff } from '@tabler/icons-vue';
import { computed } from 'vue';

/**
 * What a transaction is: an expense or income, a charge split between
 * expenses, a transfer, a refund, or one to ignore. Only money out can be
 * split, and only money in can be a refund.
 *
 * It only says what was pressed: Split waits for its parts to be filled in
 * before the row becomes one.
 */
const props = defineProps({
    kind: { type: String, required: true },
    isMoneyIn: { type: Boolean, default: false },
    isPending: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    label: { type: String, required: true },
});

const emit = defineEmits(['pick']);

const kinds = computed(() => [
    { key: 'flow', name: props.isMoneyIn ? 'Income' : 'Expense', icon: IconCurrencyDollar },
    { key: 'split', name: 'Split', icon: IconArrowsSplit, unfit: props.isMoneyIn ? 'only money out can be split' : props.isPending && 'not while it is pending' },
    { key: 'transfer', name: 'Transfer', icon: IconArrowsExchange },
    { key: 'refund', name: 'Refund', icon: IconArrowBackUp, unfit: !props.isMoneyIn && 'only money in can be a refund' },
    { key: 'ignore', name: 'Ignore', icon: IconEyeOff },
]);
</script>

<template>
    <div role="group" :aria-label="label" class="inline-flex gap-0.5 rounded-[0.625rem] border border-fin-grey-300 bg-fin-white p-0.5">
        <button
            v-for="item in kinds"
            :key="item.key"
            type="button"
            class="grid size-8 place-items-center rounded-lg disabled:cursor-not-allowed"
            :class="item.key === kind ? 'bg-fin-green-700 text-fin-white' : item.unfit ? 'text-fin-grey-300' : 'text-fin-grey-600 hover:bg-fin-cream-100 hover:text-fin-black'"
            :aria-pressed="item.key === kind"
            :aria-label="item.name"
            :title="item.unfit ? `${item.name}: ${item.unfit}` : item.name"
            :disabled="disabled || !!item.unfit"
            @click="emit('pick', item.key)"
        ><component :is="item.icon" :size="16" /></button>
    </div>
</template>
