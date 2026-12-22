<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowLeft, IconCreditCard, IconHeartFilled, IconPencil, IconPigFilled, IconPlus, IconShieldFilled, IconTrash } from '@tabler/icons-vue';
import { ref } from 'vue';
import Card from '../Components/Card.vue';
import DonutChart from '../Components/DonutChart.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import NeedWantMark from '../Components/NeedWantMark.vue';
import { money, moneyExact, percent } from '../lib/format';

/**
 * Household expenses: one line on Income & expenses, set up here as either
 * a single estimate or the sum of its items. Every figure is what it comes
 * to a month today, as Income & expenses counts it.
 */
const props = defineProps({
    households: Array,
    // Income less taxes and the rental properties' costs: what the shares are of.
    base: Object,
    split: Array,
    payroll_savings: Number,
    categories: Array,
});

const hasShares = () => props.base.amount > 0;

/*
 * `parent` on the form makes a new flow an item of that household expense;
 * with neither a flow nor a parent it adds the household expense itself.
 */
const form = ref({ open: false, flow: null, parent: null, category: null });

const setUp = () => { form.value = { open: true, flow: null, parent: null, category: 'household' }; };
const addItem = (household) => { form.value = { open: true, flow: null, parent: { id: household.id, name: household.name }, category: null }; };
// An item is edited with its household expense, which its labels name.
const edit = (flow, household = null) => {
    form.value = { open: true, flow, parent: household ? { id: household.id, name: household.name } : null, category: null };
};

const remove = (flow) => {
    const items = flow.items?.length;

    if (window.confirm(items ? `Remove ${flow.name} and the ${items} items inside it?` : `Remove ${flow.name}?`)) {
        router.delete(`/finance/flows/${flow.id}`, { preserveScroll: true });
    }
};

// Only what is running now counts a month; a one-time amount never does.
const isCounted = (flow) => flow.is_running && flow.frequency !== 'once';

// How a share of income compares with its guideline. For needs and wants,
// under is good; for savings, over is.
const splitTone = (part) => {
    const good = part.key === 'savings' ? part.share >= part.target : part.share <= part.target;

    return good ? 'bg-fin-green-500' : 'bg-fin-gold-400';
};
</script>

<template>
    <FinShell title="Household expenses" subtitle="One line on Income &amp; expenses: a single estimate, or the sum of its items.">
        <template #actions>
            <Link href="/finance/cashflow" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Income &amp; expenses</Link>
        </template>

        <div class="grid items-start gap-5 xl:grid-cols-3">
            <div class="flex flex-col gap-5 xl:col-span-2">
                <Card
                    v-for="household in households" :key="household.id" :title="household.name" flush
                    :subtitle="household.is_itemised ? 'Itemised: it comes to what its items add up to, here and everywhere else.' : 'One estimate for now. Add items to itemise it — it then comes to their sum.'"
                >
                    <template #actions>
                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${household.name}`" @click="edit(household)"><IconPencil :size="16" /></button>
                        <button type="button" class="fin-icon-btn" :aria-label="`Remove ${household.name}`" @click="remove(household)"><IconTrash :size="16" /></button>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="addItem(household)"><IconPlus :size="16" /> Item</button>
                    </template>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">{{ household.is_itemised ? 'Item' : 'Line' }}</th>
                                    <th class="px-3 py-2.5 font-medium">Amount</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Per month</th>
                                    <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- Not itemised: the one estimate. -->
                                <tr v-if="!household.is_itemised" class="border-b border-fin-grey-100">
                                    <td class="px-5 py-1.5">
                                        <NeedWantMark :essential="household.is_essential" class="mr-2" />
                                        <span class="font-medium text-fin-black">Everything, estimated</span>
                                        <span class="ml-2 text-xs text-fin-grey-500">edit it to change the estimate</span>
                                    </td>
                                    <td class="px-3 py-1.5 text-fin-grey-600"><span class="text-fin-charcoal">{{ moneyExact(household.amount) }}</span> {{ household.frequency_label }}</td>
                                    <td class="px-3 py-1.5 text-right text-fin-charcoal">{{ moneyExact(household.current_monthly_amount) }}</td>
                                    <td class="px-5 py-1.5" />
                                </tr>

                                <tr v-for="item in household.items" :key="item.id" class="border-b border-fin-grey-100" :class="{ 'opacity-55': !isCounted(item) }">
                                    <td class="px-5 py-1.5">
                                        <NeedWantMark :essential="item.is_essential" class="mr-2" />
                                        <Link :href="`/finance/cashflow/expenses/${item.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ item.name }}</Link>
                                        <span class="ml-2 text-xs text-fin-grey-500">{{ item.category_label }}<template v-if="!item.is_running"> · {{ item.starts_later ? 'not started' : 'ended' }}</template></span>
                                        <span v-if="item.card_name" class="ml-2 inline-flex items-center gap-1 text-xs text-fin-grey-500" :title="item.is_card_inherited ? 'Charged where the household expenses are' : ''">
                                            <IconCreditCard :size="13" aria-hidden="true" />{{ item.card_name }}<span v-if="item.cashback_percent" class="font-medium text-fin-green-600">· {{ percent(item.cashback_percent) }} back</span>
                                        </span>
                                    </td>
                                    <td class="px-3 py-1.5 text-fin-grey-600">
                                        <span class="whitespace-nowrap"><span class="text-fin-charcoal">{{ moneyExact(item.amount) }}</span> {{ item.frequency_label }}<template v-if="item.schedule_label"> · {{ item.schedule_label }}</template></span>
                                    </td>
                                    <td class="px-3 py-1.5 text-right text-fin-charcoal">{{ item.frequency === 'once' ? '—' : moneyExact(item.current_monthly_amount) }}</td>
                                    <td class="whitespace-nowrap px-5 py-1.5 text-right">
                                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${item.name}`" @click="edit(item, household)"><IconPencil :size="16" /></button>
                                        <button type="button" class="fin-icon-btn" :aria-label="`Remove ${item.name}`" @click="remove(item)"><IconTrash :size="16" /></button>
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot v-if="household.is_itemised">
                                <tr class="bg-fin-cream-50/60 font-semibold text-fin-black">
                                    <td class="px-5 py-2.5" colspan="2">Total</td>
                                    <td class="px-3 py-2.5 text-right">{{ moneyExact(household.current_monthly_amount) }}</td>
                                    <td />
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </Card>

                <div v-if="!households.length" class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-dashed border-fin-grey-300 bg-fin-cream-100/60 px-5 py-4">
                    <p class="max-w-xl text-sm text-fin-grey-600">
                        <span class="font-semibold text-fin-black">Household expenses.</span>
                        Rather than list every bill under Income &amp; expenses, keep them here as one line that is either a single estimate or the sum of the items you give it.
                    </p>
                    <button type="button" class="fin-btn fin-btn-primary" @click="setUp"><IconPlus :size="16" /> Set up household expenses</button>
                </div>
            </div>

            <div class="flex flex-col gap-5">
                <Card title="Needs, wants, savings" subtitle="A month, against the 50 / 30 / 20 guideline, as shares of what the household has to spend.">
                    <dl class="mb-4 flex flex-col gap-1 rounded-xl bg-fin-cream-50 px-4 py-3 text-sm">
                        <div class="flex justify-between"><dt class="text-fin-grey-600">Income</dt><dd class="tabular-nums text-fin-charcoal">{{ money(base.income) }}</dd></div>
                        <div class="flex justify-between"><dt class="text-fin-grey-600">Income tax, estimated</dt><dd class="tabular-nums text-fin-charcoal">−{{ money(base.taxes) }}</dd></div>
                        <div v-if="base.properties" class="flex justify-between"><dt class="text-fin-grey-600">Rental property costs</dt><dd class="tabular-nums text-fin-charcoal">−{{ money(base.properties) }}</dd></div>
                        <div class="flex justify-between border-t border-fin-grey-200 pt-1 font-semibold text-fin-black"><dt>To spend</dt><dd class="tabular-nums">{{ money(base.amount) }}</dd></div>
                    </dl>

                    <p v-if="!hasShares()" class="mb-4 text-xs text-fin-gold-600">Nothing is left to spend after taxes and the rental properties, so there are no shares to compare.</p>

                    <ul class="flex flex-col gap-4">
                        <li v-for="part in split" :key="part.key">
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="inline-flex items-center gap-1.5 font-medium text-fin-black">
                                    <IconShieldFilled v-if="part.key === 'needs'" :size="14" class="text-fin-navy-500" aria-hidden="true" />
                                    <IconHeartFilled v-else-if="part.key === 'wants'" :size="14" class="text-fin-purple-500" aria-hidden="true" />
                                    <IconPigFilled v-else-if="part.key === 'savings'" :size="14" class="text-fin-pink-500" aria-hidden="true" />
                                    {{ part.label }}
                                </span>
                                <span class="tabular-nums text-fin-grey-500">
                                    <template v-if="part.share !== null"><span class="font-medium text-fin-black">{{ percent(part.share, 1) }}</span> · </template>{{ money(part.amount) }}
                                </span>
                            </div>
                            <!-- The tick marks the guideline; the bar is where you are. -->
                            <div v-if="part.share !== null" class="relative mt-1.5 h-2 rounded-full bg-fin-grey-100">
                                <div class="h-full rounded-full" :class="splitTone(part)" :style="{ width: `${Math.min(100, Math.max(0, part.share))}%` }" />
                                <span class="absolute -top-1 h-4 w-0.5 rounded bg-fin-charcoal" :style="{ left: `${part.target}%` }" />
                            </div>
                            <p class="mt-1 text-xs text-fin-grey-500">
                                Guideline {{ part.target }}%<template v-if="part.key === 'savings' && payroll_savings"> · includes {{ money(payroll_savings) }} saved through payroll</template>
                            </p>
                        </li>
                    </ul>
                </Card>

                <Card v-if="categories.length" title="Planned spending" subtitle="Needs and wants a month, by category. Rental properties are left out.">
                    <DonutChart :items="categories" center-label="Expenses" />
                </Card>
            </div>
        </div>

        <FlowForm :open="form.open" :flow="form.flow" :parent="form.parent" :category="form.category" direction="expense" @close="form.open = false" />
    </FinShell>
</template>
