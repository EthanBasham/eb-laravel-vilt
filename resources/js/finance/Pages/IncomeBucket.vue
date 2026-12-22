<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { IconArrowLeft, IconFolderPlus, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, money, moneyExact } from '../lib/format';

/**
 * An income bucket: one-time incomes under one name — every preaching job,
 * every speaking fee. One line on Income & expenses; set up here. Each item
 * is an ordinary one-time income, taxed as its own treatment says.
 */
const props = defineProps({
    bucket: Object,
    // Newest year first, each with its items, newest first.
    years: Array,
    summary: Object,
    // The latest item's category and tax, for a new one to start from.
    last_item: Object,
    // One-time incomes standing on their own, which could be moved in.
    candidates: Array,
});

const form = ref({ open: false, flow: null });
const addItem = () => { form.value = { open: true, flow: null }; };
const edit = (flow) => { form.value = { open: true, flow }; };
const editBucket = () => { form.value = { open: true, flow: props.bucket }; };

const parent = computed(() => ({ id: props.bucket.id, name: props.bucket.name, direction: 'income' }));

const remove = (item) => {
    if (window.confirm(`Remove ${item.name} on ${asDate(item.on)}?`)) {
        router.delete(`/finance/flows/${item.id}`, { preserveScroll: true });
    }
};

const removeBucket = () => {
    if (window.confirm(`Remove the ${props.bucket.name} bucket? Its ${props.summary.count} incomes stay, each standing on its own again.`)) {
        router.delete(`/finance/flows/${props.bucket.id}`, { onSuccess: () => router.visit('/finance/cashflow') });
    }
};

// Moving one-time incomes that stand on their own into the bucket.
const gather = useForm({ flow_ids: [] });
const allPicked = computed(() => props.candidates.length > 0 && gather.flow_ids.length === props.candidates.length);
const pickAll = () => { gather.flow_ids = allPicked.value ? [] : props.candidates.map((candidate) => candidate.id); };
const moveIn = () => gather.post(`/finance/cashflow/buckets/${props.bucket.id}/items`, { preserveScroll: true, onSuccess: () => gather.reset() });
</script>

<template>
    <FinShell :title="bucket.name" subtitle="An income bucket: one-time incomes under one name, one line on Income &amp; expenses.">
        <template #actions>
            <Link href="/finance/cashflow" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Income &amp; expenses</Link>
            <button type="button" class="fin-btn fin-btn-quiet" @click="editBucket"><IconPencil :size="16" /> Edit</button>
            <button type="button" class="fin-btn fin-btn-danger" @click="removeBucket"><IconTrash :size="16" /> Remove</button>
            <button type="button" class="fin-btn fin-btn-primary" @click="addItem"><IconPlus :size="16" /> Income</button>
        </template>

        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile feature :label="`${summary.year} in all`" :value="money(summary.year_total)" :hint="`Received and still to come`" />
                <StatTile label="Received" :value="money(summary.received)" :hint="`${summary.received_count} so far this year`" />
                <StatTile label="Still to come" :value="money(summary.to_come)" :hint="`${summary.to_come_count} booked this year`" />
                <StatTile label="Average each" :value="summary.average === null ? '—' : money(summary.average)" :hint="`Across all ${summary.count}`" />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-3">
                <div class="flex flex-col gap-5 xl:col-span-2">
                    <p v-if="!years.length" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-6 text-sm text-fin-grey-500">
                        Nothing in it yet. Add an income, or move in one-time incomes you already have.
                    </p>

                    <Card v-for="year in years" :key="year.year" :title="String(year.year)" :subtitle="`${year.count} ${year.count === 1 ? 'income' : 'incomes'}, ${moneyExact(year.total)}`" flush>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                        <th class="px-5 py-2.5 font-medium">Date</th>
                                        <th class="px-3 py-2.5 font-medium">Income</th>
                                        <th class="px-3 py-2.5 font-medium">Taxed as</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Amount</th>
                                        <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="item in year.items" :key="item.id" class="border-b border-fin-grey-100 last:border-0" :class="{ 'bg-fin-cream-50/60': !item.is_past }">
                                        <td class="whitespace-nowrap px-5 py-3 text-fin-charcoal">
                                            {{ asDate(item.on, { month: 'short', day: 'numeric' }) }}
                                            <span v-if="!item.is_past" class="ml-1.5 rounded-full bg-fin-gold-100 px-2 py-0.5 text-[11px] text-fin-gold-600">To come</span>
                                        </td>
                                        <td class="px-3 py-3">
                                            <span class="font-medium text-fin-black">{{ item.name }}</span>
                                            <Link v-if="item.has_paycheck" :href="`/finance/paychecks/${item.id}`" class="block text-xs text-fin-green-600 hover:underline">Taxes withheld</Link>
                                            <span v-if="item.account_name" class="block text-xs text-fin-grey-500">Paid into {{ item.account_name }}</span>
                                        </td>
                                        <td class="px-3 py-3 text-fin-grey-600">{{ item.taxation_label ?? 'Not taxed' }}</td>
                                        <td class="px-3 py-3 text-right">
                                            <span class="font-medium text-fin-black">{{ moneyExact(item.counted) }}</span>
                                            <span v-if="item.actual !== null && item.actual !== item.amount" class="block text-[11px] text-fin-grey-500" title="Recorded on Month at a Glance">Planned {{ moneyExact(item.amount) }}</span>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-3 text-right">
                                            <button type="button" class="fin-icon-btn" :aria-label="`Edit ${item.name}`" @click="edit(item)"><IconPencil :size="16" /></button>
                                            <button type="button" class="fin-icon-btn" :aria-label="`Remove ${item.name}`" @click="remove(item)"><IconTrash :size="16" /></button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </Card>
                </div>

                <Card title="Move incomes in" :subtitle="bucket.item_category ? `One-time incomes standing on their own. Each keeps its date, amount and account, and takes ${bucket.name}'s category and tax.` : 'One-time incomes standing on their own. Each keeps its date, amount, tax treatment and account.'" flush>
                    <p v-if="!candidates.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None left to move.</p>
                    <form v-else @submit.prevent="moveIn">
                        <label class="flex items-center gap-2 border-t border-fin-grey-100 px-5 py-2.5 text-xs font-medium text-fin-grey-600">
                            <input type="checkbox" :checked="allPicked" @change="pickAll">
                            All {{ candidates.length }}
                        </label>
                        <label v-for="candidate in candidates" :key="candidate.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-2.5 text-sm">
                            <input v-model="gather.flow_ids" type="checkbox" :value="candidate.id">
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-fin-black">{{ candidate.name }}</span>
                                <span class="block text-xs text-fin-grey-500">{{ asDate(candidate.on) }} · {{ candidate.category_label }}</span>
                            </span>
                            <span class="text-fin-charcoal">{{ moneyExact(candidate.amount) }}</span>
                        </label>
                        <div class="flex items-center justify-between gap-3 border-t border-fin-grey-100 px-5 py-3">
                            <span class="text-xs text-fin-red-600">{{ gather.errors.flow_ids ?? Object.values(gather.errors)[0] }}</span>
                            <button type="submit" class="fin-btn fin-btn-primary" :disabled="!gather.flow_ids.length || gather.processing"><IconFolderPlus :size="16" /> Move {{ gather.flow_ids.length || '' }} in</button>
                        </div>
                    </form>
                </Card>
            </div>
        </div>

        <FlowForm
            :open="form.open" :flow="form.flow" direction="income" :parent="form.flow ? null : parent"
            :category="form.flow ? null : (last_item?.category ?? null)" frequency="once"
            @close="form.open = false"
        />
    </FinShell>
</template>
