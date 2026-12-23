<script setup>
import { Link } from '@inertiajs/vue3';
import { IconChevronDown } from '@tabler/icons-vue';
import { ref } from 'vue';
import Card from './Card.vue';
import { asDate, asMonth, moneyExact } from '../lib/format';

/**
 * One account's balance as the balance updates recorded it: a month to a row
 * at its last, opening to every update taken in the month.
 */
const props = defineProps({
    // Newest first: { month, balance, change, since, updates: [{ id, taken_at, balance, change, is_typed }] }.
    months: { type: Array, required: true },
    // A debt, where a balance going up is the bad news.
    isOwed: { type: Boolean, default: false },
});

const opened = ref(null);
const toggle = (month) => { opened.value = opened.value === month ? null : month; };

const signed = (change) => (change === null ? '—' : `${change < 0 ? '−' : '+'}${moneyExact(Math.abs(change))}`);
const toneOf = (change) => {
    if (!change) return 'text-fin-grey-500';

    return change > 0 === props.isOwed ? 'text-fin-red-600' : 'text-fin-green-700';
};
const timeOf = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
</script>

<template>
    <Card title="Balance history" subtitle="Its last balance update each month. Open a month for every update taken in it." flush>
        <p v-if="!months.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
            None yet. A quick balance update on <Link href="/finance/glance" class="text-fin-green-600 hover:underline">Month at a Glance</Link> records one.
        </p>

        <div v-else class="max-h-[32rem] overflow-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                        <th class="px-5 py-2.5 font-medium">Month</th>
                        <th class="px-3 py-2.5 font-medium">Last update</th>
                        <th class="px-3 py-2.5 text-right font-medium">{{ isOwed ? 'Owed' : 'Balance' }}</th>
                        <th class="px-5 py-2.5 text-right font-medium">Change</th>
                    </tr>
                </thead>
                <tbody v-for="row in months" :key="row.month" class="border-b border-fin-grey-100 last:border-0">
                    <tr class="cursor-pointer hover:bg-fin-cream-50" @click="toggle(row.month)">
                        <td class="whitespace-nowrap px-5 py-2.5">
                            <button type="button" class="flex items-center gap-2 font-medium text-fin-black" :aria-expanded="opened === row.month" @click.stop="toggle(row.month)">
                                <IconChevronDown :size="16" class="text-fin-grey-400 transition-transform" :class="{ '-rotate-90': opened !== row.month }" />
                                {{ asMonth(`${row.month}-01`) }}
                            </button>
                        </td>
                        <td class="whitespace-nowrap px-3 py-2.5 text-fin-charcoal">
                            {{ asDate(row.updates[0].taken_at, { month: 'short', day: 'numeric' }) }}
                            <span v-if="row.updates.length > 1" class="ml-1 text-xs text-fin-grey-500">of {{ row.updates.length }}</span>
                        </td>
                        <td class="px-3 py-2.5 text-right font-semibold tabular-nums text-fin-black">{{ moneyExact(row.balance) }}</td>
                        <td class="px-5 py-2.5 text-right tabular-nums" :class="toneOf(row.change)">
                            {{ signed(row.change) }}
                            <span v-if="row.since" class="block text-xs text-fin-grey-500">since {{ asMonth(`${row.since}-01`) }}</span>
                        </td>
                    </tr>
                    <template v-if="opened === row.month">
                        <tr v-for="update in row.updates" :key="update.id" class="bg-fin-cream-50 text-xs">
                            <td class="whitespace-nowrap py-2 pl-11 pr-3 text-fin-charcoal">{{ asDate(update.taken_at, { month: 'short', day: 'numeric' }) }} <span class="text-fin-grey-500">{{ timeOf(update.taken_at) }}</span></td>
                            <td class="px-3 py-2 text-fin-grey-500">{{ update.is_typed ? 'Entered' : 'Carried over' }}</td>
                            <td class="px-3 py-2 text-right tabular-nums text-fin-charcoal">{{ moneyExact(update.balance) }}</td>
                            <td class="px-5 py-2 text-right tabular-nums" :class="toneOf(update.change)">{{ signed(update.change) }}</td>
                        </tr>
                        <tr class="bg-fin-cream-50 text-xs">
                            <td colspan="4" class="pb-3 pl-11 pr-5 pt-1"><Link :href="`/finance/fleet/history?month=${row.month}`" class="font-medium text-fin-green-700 hover:underline">See or correct every account in {{ row.updates.length === 1 ? 'this update' : 'these updates' }}</Link></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </Card>
</template>
