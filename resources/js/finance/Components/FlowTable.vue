<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { IconArrowRight, IconCreditCard, IconPencil, IconTrash } from '@tabler/icons-vue';
import { asDate, asMonth, heldMonths, moneyExact, percent, rateTextTone } from '../lib/format';

/**
 * A list of income streams or expenses, with edit and remove at the end of
 * each row. Shared by the income & expenses page and a holding's own page.
 *
 * A row marked `is_flotilla` is a flotilla's flows as one line, its loans'
 * payments included on the expense side: it links to the flotilla, where
 * they are itemised and edited, rather than being edited here. A household
 * expense links to its own page, where its items are set up. A loan's
 * payment is edited on the loan, so its row links there. A recurring income
 * links to its own page, where its payments can be deferred, and an expense
 * to its own, with what it really cost and its history of prices.
 */
const props = defineProps({
    flows: { type: Array, required: true },
    // Hide the "belongs to" column on a holding's page, where it is constant.
    showHolding: { type: Boolean, default: true },
    // For incomes: what a paycheck's taxes and deductions take a month, and
    // what is left to land in the bank.
    showTakeHome: { type: Boolean, default: false },
});

const emit = defineEmits(['edit']);

/*
 * What the list comes to a month today, as the page's totals count it: a
 * flow that has yet to start, has ended or is a one-time amount adds
 * nothing, though its row shows what it is worth a month.
 */
const monthlyTotal = computed(() => props.flows.reduce((sum, flow) => sum + (flow.current_monthly_amount ?? 0), 0));
const leftOut = computed(() => props.flows.filter((flow) => !flow.is_running || flow.frequency === 'once').length);

// Withheld from what is running now, so the totals stay on one footing.
const isCounted = (flow) => flow.is_running && flow.frequency !== 'once';
const withheldTotal = computed(() => props.flows.reduce((sum, flow) => sum + (isCounted(flow) ? (flow.withheld_monthly ?? 0) : 0), 0));
const landsMonthly = (flow) => flow.monthly_amount - (flow.withheld_monthly ?? 0);

// The profile's inflation rate, which an inflation-adjusted flow rises by.
const inflationRate = computed(() => usePage().props.inflation_rate);

const yearlyChange = (flow) => (flow.is_inflation_adjusted ? inflationRate.value : flow.annual_growth_rate) ?? 0;

// Signed even at nothing, so every row's change reads the same way: +0%.
const yearlyChangeLabel = (flow) => `${yearlyChange(flow) >= 0 ? '+' : ''}${percent(yearlyChange(flow), 1)}`;

// A recurring income has a page of its own, where its payments can be
// deferred; an expense has one with what it really cost and its history.
const hasPage = (flow) => flow.direction === 'income' && flow.frequency !== 'once' && !flow.is_flotilla && !flow.is_bucket;
const hasExpensePage = (flow) => flow.direction === 'expense' && !flow.is_flotilla && !flow.is_loan && !flow.is_itemized && !flow.is_escrow;

const remove = (flow) => {
    if (window.confirm(flow.items_count ? `Remove ${flow.name} and the ${flow.items_count} items inside it?` : `Remove ${flow.name}?`)) {
        router.delete(`/finance/flows/${flow.id}`, { preserveScroll: true });
    }
};
</script>

<template>
    <div class="relative overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs font-medium text-fin-grey-500">
                    <th class="px-5 py-2.5 font-medium">Name</th>
                    <th class="px-3 py-2.5 font-medium">Category</th>
                    <th class="px-3 py-2.5 font-medium">Amount</th>
                    <th class="px-3 py-2.5 text-right font-medium">Per month</th>
                    <template v-if="showTakeHome">
                        <th class="px-3 py-2.5 text-right font-medium">Taxes &amp; deductions</th>
                        <th class="px-3 py-2.5 text-right font-medium">Lands</th>
                    </template>
                    <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="flow in flows" :key="flow.id" class="border-b border-fin-grey-100 last:border-0">
                    <td class="px-5 py-3">
                        <Link v-if="flow.is_flotilla" :href="`/finance/flotillas/${flow.flotilla_id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flow.name }}</Link>
                        <Link v-else-if="flow.is_bucket" :href="`/finance/cashflow/buckets/${flow.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flow.name }}</Link>
                        <Link v-else-if="flow.is_itemized" href="/finance/cashflow/household" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flow.name }}</Link>
                        <Link v-else-if="flow.is_loan" :href="`/finance/fleet/${flow.holding_id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flow.name }}</Link>
                        <Link v-else-if="hasPage(flow)" :href="`/finance/cashflow/incomes/${flow.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flow.name }}</Link>
                        <Link v-else-if="hasExpensePage(flow)" :href="`/finance/cashflow/expenses/${flow.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flow.name }}</Link>
                        <span v-else class="font-medium text-fin-black">{{ flow.name }}</span>
                        <span v-if="!flow.is_running" class="ml-2 whitespace-nowrap rounded-full bg-fin-gold-100 px-2 py-0.5 text-[11px] text-fin-gold-600">
                            {{ flow.starts_later ? `Starts ${asMonth(flow.starts_on)}` : 'Ended' }}
                        </span>
                        <span v-if="showHolding && flow.holding_name" class="ml-2 whitespace-nowrap rounded-full bg-fin-navy-100 px-2 py-0.5 text-[11px] text-fin-navy-700">{{ flow.holding_name }}</span>
                        <span v-if="flow.account_name" class="block text-xs text-fin-grey-500">{{ flow.direction === 'income' ? 'Paid into' : 'Paid from' }} {{ flow.account_name }}</span>
                        <span v-else-if="flow.card_name" class="flex items-center gap-1 text-xs text-fin-grey-500">
                            <IconCreditCard :size="13" aria-hidden="true" />
                            {{ flow.card_name }}
                            <span v-if="flow.cashback_percent" class="font-medium text-fin-green-600" :title="flow.card_reward_name ? `${flow.card_reward_name} bonus category` : (flow.cashback_source === 'custom' ? 'A rate of its own' : 'The card\'s base rate')">· {{ percent(flow.cashback_percent) }} back</span>
                        </span>
                        <span v-for="deferral in flow.deferrals ?? []" :key="deferral.id" class="block text-xs text-fin-gold-600">
                            Deferred: {{ heldMonths(deferral, '-') }}, paid {{ asDate(deferral.paid_on) }}
                        </span>
                        <Link v-if="flow.has_paycheck && !flow.is_flotilla" :href="`/finance/paychecks/${flow.id}`" class="block text-xs text-fin-green-600 hover:underline">
                            {{ flow.frequency === 'once' ? 'Taxes withheld' : 'Paycheck: deductions, taxes, benefits' }}
                        </Link>
                    </td>
                    <td class="px-3 py-3 text-fin-grey-600">
                        {{ flow.category_label }}
                        <span v-if="flow.direction === 'income' && !flow.is_flotilla" class="block text-xs text-fin-grey-500">{{ flow.taxation_label ?? 'Not taxed' }}<template v-if="flow.taxation && flow.taxed_portion < 100"> · {{ flow.taxed_portion }}% of it</template></span>
                    </td>
                    <!-- A flow with items inside has no amount or schedule of its own: it is their sum. -->
                    <td v-if="flow.is_flotilla" class="px-3 py-3 text-fin-grey-600">
                        <Link :href="`/finance/flotillas/${flow.flotilla_id}`" class="text-fin-green-600 hover:underline">{{ flow.items_count }} {{ flow.items_count === 1 ? 'item' : 'items' }}</Link>
                        <span class="block text-xs text-fin-grey-500">
                            <template v-if="flow.loan_payments">Includes {{ moneyExact(flow.loan_payments) }} in loan payments</template>
                            <template v-else>Itemised on its page</template>
                        </span>
                    </td>
                    <td v-else-if="flow.is_loan" class="px-3 py-3 text-fin-grey-600">
                        <span class="whitespace-nowrap"><span class="text-fin-charcoal">{{ moneyExact(flow.monthly_amount) }}</span> a month</span>
                        <span v-if="flow.escrow" class="block text-xs text-fin-grey-500">Includes {{ moneyExact(flow.escrow) }} escrow</span>
                    </td>
                    <td v-else-if="flow.is_bucket" class="px-3 py-3 text-fin-grey-600">
                        <Link :href="`/finance/cashflow/buckets/${flow.id}`" class="text-fin-green-600 hover:underline">{{ flow.items_count }} one-time {{ flow.items_count === 1 ? 'income' : 'incomes' }}</Link>
                        <span class="block text-xs text-fin-grey-500">
                            {{ moneyExact(flow.bucket_year_amount) }} this year<template v-if="flow.bucket_next_on"> · next {{ asDate(flow.bucket_next_on, { month: 'short', day: 'numeric' }) }}</template>
                        </span>
                    </td>
                    <td v-else-if="flow.items_count" class="px-3 py-3 text-fin-grey-600">
                        <Link href="/finance/cashflow/household" class="text-fin-green-600 hover:underline">{{ flow.items_count }} {{ flow.items_count === 1 ? 'item' : 'items' }}</Link>
                        <span class="block text-xs text-fin-grey-500">Set up on its page</span>
                    </td>
                    <!-- A share of an income has no amount of its own: it follows the income. -->
                    <td v-else-if="flow.percent_of_id" class="px-3 py-3 text-fin-grey-600">
                        <span class="whitespace-nowrap"><span class="text-fin-charcoal">{{ flow.percent }}%</span> of {{ flow.percent_of_name }}</span>
                        <span class="block text-xs text-fin-grey-500">{{ moneyExact(flow.monthly_amount) }} a month</span>
                    </td>
                    <!-- A share of its property's value rises as the property grows. -->
                    <td v-else-if="flow.follows_value" class="px-3 py-3 text-fin-grey-600">
                        <span class="whitespace-nowrap"><span class="text-fin-charcoal">{{ flow.percent }}%</span> of {{ flow.holding_name }}'s value a year</span>
                        <span class="block text-xs text-fin-grey-500">{{ moneyExact(flow.monthly_amount) }} a month</span>
                    </td>
                    <td v-else class="px-3 py-3 text-fin-grey-600">
                        <span class="whitespace-nowrap">
                            <span class="text-fin-charcoal">{{ moneyExact(flow.amount) }}</span>
                            {{ flow.frequency_label }}<template v-if="flow.frequency === 'hourly'"> · {{ flow.hours_per_week }} h/wk</template><template v-else-if="flow.schedule_label"> · {{ flow.schedule_label }}</template>
                            <sup v-if="flow.frequency !== 'once' && flow.growth_mode === 'static'" class="ml-0.5 text-[10px] font-medium text-fin-grey-500" title="Never changes">static</sup>
                            <sup
                                v-else-if="flow.frequency !== 'once'"
                                class="ml-0.5 text-[10px] font-medium"
                                :class="rateTextTone(flow.direction, yearlyChange(flow))"
                                :title="flow.is_inflation_adjusted ? 'Follows inflation' : 'Fixed yearly change'"
                            >{{ yearlyChangeLabel(flow) }}<template v-if="flow.is_inflation_adjusted"> infl.</template></sup>
                        </span>
                        <Link v-if="flow.is_itemized" href="/finance/cashflow/household" class="block text-xs text-fin-green-600 hover:underline">An estimate · itemise it</Link>
                    </td>
                    <td class="px-3 py-3 text-right font-medium text-fin-black">{{ flow.frequency === 'once' || flow.is_bucket ? '—' : moneyExact(flow.monthly_amount) }}</td>
                    <template v-if="showTakeHome">
                        <td class="px-3 py-3 text-right text-fin-grey-600">
                            <Link v-if="flow.withheld_monthly && flow.frequency !== 'once'" :href="`/finance/paychecks/${flow.id}`" class="text-fin-red-600 hover:underline">−{{ moneyExact(flow.withheld_monthly) }}</Link>
                            <span v-else class="text-fin-grey-400" :title="flow.has_paycheck ? 'Nothing recorded on its paycheck yet' : 'Nothing withheld from it'">—</span>
                        </td>
                        <td class="px-3 py-3 text-right font-medium text-fin-green-600">{{ flow.frequency === 'once' || flow.is_bucket ? '—' : moneyExact(landsMonthly(flow)) }}</td>
                    </template>
                    <td v-if="flow.is_flotilla" class="whitespace-nowrap px-5 py-3 text-right">
                        <Link :href="`/finance/flotillas/${flow.flotilla_id}`" class="fin-icon-btn" :aria-label="`Open ${flow.name}`"><IconArrowRight :size="16" /></Link>
                    </td>
                    <td v-else-if="flow.is_loan" class="whitespace-nowrap px-5 py-3 text-right">
                        <Link :href="`/finance/fleet/${flow.holding_id}`" class="fin-icon-btn" :aria-label="`Open the loan of ${flow.name}`"><IconArrowRight :size="16" /></Link>
                    </td>
                    <td v-else class="whitespace-nowrap px-5 py-3 text-right">
                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${flow.name}`" @click="emit('edit', flow)"><IconPencil :size="16" /></button>
                        <button type="button" class="fin-icon-btn" :aria-label="`Remove ${flow.name}`" @click="remove(flow)"><IconTrash :size="16" /></button>
                    </td>
                </tr>
            </tbody>
            <tfoot v-if="flows.length > 1">
                <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                    <td :colspan="3" class="px-5 py-3 font-medium text-fin-black">
                        Total
                        <span v-if="leftOut" class="ml-2 text-xs font-normal text-fin-red-600">
                            Running now — leaves out {{ leftOut }} one-time, ended or not yet started
                        </span>
                    </td>
                    <td class="px-3 py-3 text-right font-semibold text-fin-black">{{ moneyExact(monthlyTotal) }}</td>
                    <template v-if="showTakeHome">
                        <td class="px-3 py-3 text-right font-semibold text-fin-red-600">{{ withheldTotal ? `−${moneyExact(withheldTotal)}` : '—' }}</td>
                        <td class="px-3 py-3 text-right font-semibold text-fin-green-600">{{ moneyExact(monthlyTotal - withheldTotal) }}</td>
                    </template>
                    <td class="px-5 py-3"></td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
