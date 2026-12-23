<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowLeft, IconChevronDown } from '@tabler/icons-vue';
import { computed } from 'vue';
import BalanceUpdateList from '../Components/BalanceUpdateList.vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import LineChart from '../Components/LineChart.vue';
import { asDate, asMonth, chartColors, money, moneySigned, signTone } from '../lib/format';

/**
 * Every balance update kept, a month to a row by the last taken in it. A
 * month opens to all of its updates, each with every account's balance.
 *
 * Which month is open is in the address, so it can be linked to. Opening one
 * is a partial reload: Inertia asks the server for `month` and `updates`
 * alone and keeps the `months` it has.
 */
const props = defineProps({
    // Newest first: { month, taken_at, assets, liabilities, net_worth, count, change, since }.
    months: Array,
    // The month open, "Y-m", and its updates.
    month: String,
    updates: Array,
});

const years = computed(() => {
    const byYear = new Map();
    props.months.forEach((row) => {
        const year = row.month.slice(0, 4);
        byYear.set(year, [...(byYear.get(year) ?? []), row]);
    });

    return Array.from(byYear, ([year, rows]) => ({ year, rows }));
});

// Months counted from year 0, so one with no update leaves its gap along the bottom.
const monthIndex = (month) => Number(month.slice(0, 4)) * 12 + Number(month.slice(5, 7)) - 1;
const indexLabel = (index) => asMonth(`${Math.floor(index / 12)}-${String((index % 12) + 1).padStart(2, '0')}-01`);

// Coloured as on the Overview's net worth chart.
const lines = computed(() => {
    const oldestFirst = props.months.toReversed();
    const points = (key) => oldestFirst.map((row) => ({ x: monthIndex(row.month), y: row[key] }));

    return [
        { label: 'Net worth', color: chartColors[0], area: true, points: points('net_worth') },
        { label: 'Assets', color: chartColors[1], points: points('assets') },
        { label: 'Liabilities', color: chartColors[4], points: points('liabilities') },
    ];
});

const toggle = (month) => router.get('/finance/fleet/history', month === props.month ? {} : { month }, {
    only: ['month', 'updates'], preserveState: true, preserveScroll: true, replace: true,
});

const monthName = (month) => asDate(`${month}-01`, { month: 'long' });
</script>

<template>
    <FinShell title="Balance history" subtitle="Each month's last balance update, which is its net worth. Open a month for every update taken in it.">
        <template #actions>
            <Link href="/finance/fleet" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Fleet</Link>
        </template>

        <div class="flex flex-col gap-5">
            <p v-if="!months.length" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-6 text-sm text-fin-grey-500">
                No balance updates yet. A quick balance update on <Link href="/finance/glance" class="text-fin-green-600 hover:underline">Month at a Glance</Link> saves one.
            </p>

            <!-- One month alone is a dot, not a trend. -->
            <Card v-if="months.length > 1" title="Net worth over time" subtitle="What you own, what you owe and the difference, at each month's last update.">
                <LineChart :series="lines" :height="260" :x-ticks="6" :format-x="indexLabel" :format-tip="money" />
            </Card>

            <Card v-for="{ year, rows } in years" :key="year" :title="year" flush>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Month</th>
                                <th class="px-3 py-2.5 font-medium">Last update</th>
                                <th class="px-3 py-2.5 text-right font-medium">Assets</th>
                                <th class="px-3 py-2.5 text-right font-medium">Liabilities</th>
                                <th class="px-3 py-2.5 text-right font-medium">Net worth</th>
                                <th class="px-5 py-2.5 text-right font-medium">Change</th>
                            </tr>
                        </thead>
                        <tbody v-for="row in rows" :key="row.month" class="border-b border-fin-grey-100 last:border-0">
                            <tr class="cursor-pointer hover:bg-fin-cream-50" @click="toggle(row.month)">
                                <td class="whitespace-nowrap px-5 py-2.5">
                                    <button type="button" class="flex items-center gap-2 font-medium text-fin-black" :aria-expanded="row.month === month" @click.stop="toggle(row.month)">
                                        <IconChevronDown :size="16" class="text-fin-grey-400 transition-transform" :class="{ '-rotate-90': row.month !== month }" />
                                        {{ monthName(row.month) }}
                                    </button>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-fin-charcoal">
                                    {{ asDate(row.taken_at, { month: 'short', day: 'numeric' }) }}
                                    <span v-if="row.count > 1" class="ml-1 text-xs text-fin-grey-500">of {{ row.count }}</span>
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums text-fin-grey-600">{{ money(row.assets) }}</td>
                                <td class="px-3 py-2.5 text-right tabular-nums text-fin-grey-600">{{ money(row.liabilities) }}</td>
                                <td class="px-3 py-2.5 text-right font-semibold tabular-nums text-fin-black">{{ money(row.net_worth) }}</td>
                                <td class="px-5 py-2.5 text-right tabular-nums" :class="row.change === null ? 'text-fin-grey-400' : signTone(row.change)">
                                    {{ row.change === null ? '—' : moneySigned(row.change) }}
                                    <span v-if="row.since" class="block text-xs text-fin-grey-500">since {{ asMonth(`${row.since}-01`) }}</span>
                                </td>
                            </tr>
                            <tr v-if="row.month === month">
                                <td colspan="6" class="border-t border-fin-grey-100 bg-fin-cream-50 py-0 pl-6 pr-0"><BalanceUpdateList :updates="updates" /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>
        </div>
    </FinShell>
</template>
