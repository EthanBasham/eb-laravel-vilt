<script setup>
import { Link } from '@inertiajs/vue3';
import { IconPlus } from '@tabler/icons-vue';
import Card from './Card.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * What goes into a cash account, or out of it, a month: incomes and
 * expenses, loan payments, cards on autopay and transfers alike. Rows are
 * CashAccountBoard's; one with no amount moves whatever it finds.
 */
defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, required: true },
    rows: { type: Array, required: true },
    empty: { type: String, required: true },
    addLabel: { type: String, required: true },
});

const emit = defineEmits(['add']);

const noteOf = (row) => [row.note, row.next_on ? `${row.is_once ? 'on' : 'next'} ${asDate(row.next_on, { month: 'short', day: 'numeric' })}` : null].filter(Boolean).join(', ');
</script>

<template>
    <Card :title="title" :subtitle="subtitle" flush>
        <template #actions>
            <button type="button" class="fin-btn fin-btn-quiet" @click="emit('add')"><IconPlus :size="16" /> {{ addLabel }}</button>
        </template>

        <p v-if="!rows.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">{{ empty }}</p>
        <ul v-else>
            <li v-for="row in rows" :key="row.key" class="flex items-center gap-4 border-t border-fin-grey-100 px-5 py-2.5 text-sm">
                <span class="min-w-0 flex-1">
                    <Link v-if="row.url" :href="row.url" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ row.name }}</Link>
                    <span v-else class="font-medium text-fin-black">{{ row.name }}</span>
                    <span class="block text-xs text-fin-grey-500">{{ noteOf(row) }}</span>
                </span>
                <span class="shrink-0 text-right">
                    <span class="font-semibold" :class="row.amount === null ? 'text-fin-grey-500' : 'text-fin-black'">{{ row.amount === null ? 'Varies' : moneyExact(row.amount) }}</span>
                    <span v-if="row.is_once" class="block text-xs text-fin-grey-500">Not in the total</span>
                </span>
            </li>
        </ul>
    </Card>
</template>
