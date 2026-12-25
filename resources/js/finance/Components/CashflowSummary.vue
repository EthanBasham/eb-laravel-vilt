<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import BarList from './BarList.vue';
import Card from './Card.vue';
import { money, moneySigned, percent } from '../lib/format';

/**
 * Income and expenses at a glance, at the top of their page: a month as a
 * sum, what cards pay back, and what each side is made of.
 */
const props = defineProps({
    // Fleet::cashflow().
    cashflow: { type: Object, required: true },
    // As [{ label, value }], a month, largest first.
    income: { type: Array, required: true },
    expenses: { type: Array, required: true },
    // CardBoard::summary(); null with no card.
    cashback: { type: Object, default: null },
});

const figures = computed(() => [
    { label: 'Monthly income', value: money(props.cashflow.income), hint: 'Before tax' },
    { operator: '−', label: 'Estimated tax', value: money(props.cashflow.taxes), hint: `${percent(props.cashflow.tax_rate, 1)} of income` },
    { operator: '−', label: 'Monthly expenses', value: money(props.cashflow.expenses), hint: props.expenses.some((item) => item.label === 'Loan payments') ? 'Loan payments included' : '' },
    { operator: '=', label: 'Left each month', value: moneySigned(props.cashflow.net), hint: `${percent(props.cashflow.savings_rate, 1)} savings rate`, tone: props.cashflow.net < 0 ? 'text-fin-red-600' : 'text-fin-green-600' },
]);

// One scale for both lists, so an income can be read against a cost.
const scale = computed(() => Math.max(...[...props.income, ...props.expenses].map((item) => item.value), 1));
</script>

<template>
    <Card>
        <div class="flex flex-col gap-5 lg:flex-row lg:justify-between lg:gap-8">
            <!-- The signs only make sense on one line, so a narrow screen has the figures without them. -->
            <div class="grid grid-cols-2 gap-x-5 gap-y-4 md:flex md:items-start">
                <template v-for="figure in figures" :key="figure.label">
                    <span v-if="figure.operator" class="hidden pt-5 text-xl text-fin-grey-400 md:block" aria-hidden="true">{{ figure.operator }}</span>
                    <div>
                        <p class="text-xs font-medium text-fin-grey-500 md:whitespace-nowrap">{{ figure.label }}</p>
                        <p class="mt-0.5 text-2xl font-semibold tracking-tight whitespace-nowrap" :class="figure.tone ?? 'text-fin-black'">{{ figure.value }}</p>
                        <p class="text-xs text-fin-grey-500 md:whitespace-nowrap">{{ figure.hint }}</p>
                    </div>
                </template>
            </div>

            <!-- Apart from the sum, which leaves it out. -->
            <div v-if="cashback" class="border-t border-fin-grey-100 pt-5 lg:border-t-0 lg:border-l lg:border-fin-grey-200 lg:pt-0 lg:pl-8">
                <p class="text-xs font-medium text-fin-grey-500">Card cashback</p>
                <p class="mt-0.5 text-2xl font-semibold tracking-tight text-fin-black">{{ money(cashback.monthly_cashback) }}<span class="text-sm font-medium text-fin-grey-500">/mo</span></p>
                <p class="text-xs text-fin-grey-500">{{ money(cashback.annual_cashback) }} a year, on top of what's left</p>
                <Link href="/finance/cashflow/card-rewards" class="text-xs font-medium text-fin-green-600 hover:underline">Best card for each expense</Link>
            </div>
        </div>

        <div v-if="income.length || expenses.length" class="mt-5 grid gap-x-12 gap-y-6 border-t border-fin-grey-100 pt-5 lg:grid-cols-2">
            <section v-if="income.length">
                <h2 class="mb-2.5 text-xs font-medium text-fin-grey-500">Where it comes from</h2>
                <BarList inline :items="income" :scale="scale" />
            </section>
            <section v-if="expenses.length">
                <h2 class="mb-2.5 text-xs font-medium text-fin-grey-500">Where it goes</h2>
                <BarList inline :items="expenses" :scale="scale" color="var(--color-fin-chart-2)" />
            </section>
        </div>
    </Card>
</template>
