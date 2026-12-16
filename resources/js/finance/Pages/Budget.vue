<script setup>
import { Link } from '@inertiajs/vue3';
import { IconChevronLeft, IconChevronRight } from '@tabler/icons-vue';
import ActualInput from '../Components/ActualInput.vue';
import Card from '../Components/Card.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import NeedWantMark from '../Components/NeedWantMark.vue';
import StatTile from '../Components/StatTile.vue';
import { money, moneyExact, moneySigned } from '../lib/format';

const props = defineProps({
    month: String,
    label: String,
    previous: String,
    next: String,
    income: Array,
    expenses: Array,
    totals: Object,
});

const sections = [
    { key: 'income', title: 'Income', rows: () => props.income },
    { key: 'expenses', title: 'Expenses', rows: () => props.expenses },
];
</script>

<template>
    <FinShell title="Monthly Budget">
        <template #title-aside>
            <Link :href="`/finance/budget?month=${previous}`" class="fin-btn fin-btn-quiet printing:hidden" aria-label="Previous month"><IconChevronLeft :size="16" /></Link>
            <span class="min-w-32 text-center text-sm font-semibold text-fin-black">{{ label }}</span>
            <Link :href="`/finance/budget?month=${next}`" class="fin-btn fin-btn-quiet printing:hidden" aria-label="Next month"><IconChevronRight :size="16" /></Link>
        </template>

        <EmptyState v-if="!income.length && !expenses.length" title="Nothing planned for this month" body="The budget is built from your income and expenses. Add some and they appear here.">
            <Link href="/finance/cashflow" class="fin-btn fin-btn-primary">Go to income &amp; expenses</Link>
        </EmptyState>

        <div v-else class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile label="Planned income" :value="money(totals.planned_income)" />
                <StatTile label="Planned expenses" :value="money(totals.planned_expenses)" />
                <StatTile feature label="Planned to keep" :value="moneySigned(totals.planned_net)" />
                <StatTile label="Recorded so far" :value="`${totals.tracked} of ${totals.rows}`" hint="Lines with an actual figure" />
            </div>

            <div class="flex flex-col gap-5">
                <Card v-for="section in sections" :key="section.key" :title="section.title" flush>
                    <p v-if="!section.rows().length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">Nothing here this month.</p>

                    <div v-else class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">Line</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Planned</th>
                                    <th class="w-36 px-3 py-2.5 text-right font-medium">Actual</th>
                                    <th class="px-5 py-2.5 text-right font-medium">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in section.rows()" :key="row.id" class="border-b border-fin-grey-100 last:border-0">
                                    <td class="px-5 py-2.5">
                                        <NeedWantMark v-if="section.key === 'expenses'" :essential="row.is_essential" class="mr-2" />
                                        <span class="font-medium text-fin-black">{{ row.name }}</span>
                                        <span class="block text-xs text-fin-grey-500">
                                            {{ row.category_label }}<template v-if="row.holding_name"> · {{ row.holding_name }}</template>
                                        </span>
                                    </td>
                                    <td class="px-3 py-2.5 text-right text-fin-charcoal">{{ moneyExact(row.planned) }}</td>
                                    <td class="px-3 py-2.5">
                                        <ActualInput :row="row" :month="month" />
                                    </td>
                                    <td
                                        class="px-5 py-2.5 text-right font-medium"
                                        :class="row.variance === null ? 'text-fin-grey-400' : (row.variance >= 0 ? 'text-fin-green-600' : 'text-fin-red-600')"
                                    >
                                        {{ row.variance === null ? '—' : moneySigned(row.variance) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>
            </div>
        </div>
    </FinShell>
</template>
