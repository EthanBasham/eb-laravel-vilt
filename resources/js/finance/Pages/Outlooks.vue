<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { IconCopy, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import Card from '../Components/Card.vue';
import CashflowSparkline from '../Components/CashflowSparkline.vue';
import EmptyState from '../Components/EmptyState.vue';
import Field from '../Components/Field.vue';
import FinDialog from '../Components/FinDialog.vue';
import FinShell from '../Components/FinShell.vue';
import LineChart from '../Components/LineChart.vue';
import { colorOf, money, moneyBrief, moneyBriefSigned, moneySigned, percent } from '../lib/format';
import { plansWarning } from '../lib/plans';

const props = defineProps({
    horizon: Object,
    has_flows: Boolean,
    baseline: Object,
    outlooks: Array,
});

const dialog = ref(null);
const open = ref(false);
const editing = ref(null);
// A new outlook assumes 2.5% inflation and an 8% market until told otherwise.
const form = useForm({ name: '', description: '', inflation_rate: 2.5, market_return_rate: 8 });

const show = (outlook = null) => {
    editing.value = outlook;
    open.value = true;
};

watch(open, (isOpen) => {
    if (!isOpen) return;

    form.clearErrors();

    if (editing.value) {
        form.name = editing.value.name;
        form.description = editing.value.description ?? '';
        form.inflation_rate = editing.value.inflation_rate;
        form.market_return_rate = editing.value.market_return_rate;

        return;
    }

    form.reset();
});

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (editing.value) {
        form.patch(`/finance/outlooks/${editing.value.id}`, options);
    } else {
        form.post('/finance/outlooks', options);
    }
};

const duplicate = (outlook) => router.post(`/finance/outlooks/${outlook.id}/duplicate`);

const remove = (outlook) => {
    if (window.confirm(`Remove ${outlook.name}? Your incomes and expenses are not touched.${plansWarning(outlook.plans)}`)) {
        router.delete(`/finance/outlooks/${outlook.id}`, { preserveScroll: true });
    }
};

// A left-over figure: ink when there is money left, bold red when there is not.
const tone = (amount) => (amount < 0 ? 'font-bold text-fin-red-600' : 'text-fin-black');

// A year on a chart axis, with the age it is reached at: "2038 (62)".
const ages = computed(() => Object.fromEntries(props.baseline.totals.map((year) => [year.year, year.age])));
const yearAndAge = (year) => (year in ages.value ? `${year} (${ages.value[year]})` : String(year));

const net = (totals) => totals.map((year) => ({ x: year.year, y: year.net }));

// What is left each year: the baseline dashed, a line per outlook over it.
const lines = computed(() => [
    { label: 'Nothing adjusted', color: 'var(--color-fin-grey-400)', dashed: true, points: net(props.baseline.totals) },
    ...props.outlooks.map((outlook, index) => ({ label: outlook.name, color: colorOf(index), points: net(outlook.totals) })),
]);
</script>

<template>
    <FinShell title="Outlooks" :subtitle="`What you assume about the future — optimistic, pessimistic, realistic — for the same incomes and expenses, from ${horizon.from} to ${horizon.to}. Give each a rate of its own, then move individual years by hand.`">
        <div class="flex flex-col gap-5">
            <p v-if="!has_flows" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
                There are no incomes or expenses to project yet. <Link href="/finance/cashflow" class="font-medium underline">Add some</Link> and every outlook picks them up.
            </p>

            <EmptyState v-if="!outlooks.length" title="No outlooks yet" body="Start with one — Optimistic, say, with raises every year — then copy it and change what differs.">
                <button type="button" class="fin-btn fin-btn-primary" @click="show()"><IconPlus :size="16" /> Add an outlook</button>
            </EmptyState>

            <template v-else>
                <Card v-if="has_flows" title="What is left each year" subtitle="Income less tax and expenses, in the dollars of each year. Green is money to spare and red is a shortfall; a ring marks where a line crosses between them. The dashed line is every flow as entered, with nothing adjusted.">
                    <LineChart :series="lines" :height="260" :x-ticks="6" :format-x="yearAndAge" zero-bands />
                </Card>

                <Card title="Outlooks" :subtitle="`Over the whole plan, ${horizon.from}–${horizon.to}. Left over is income less tax and expenses.`" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-primary" @click="show()"><IconPlus :size="16" /> Outlook</button>
                    </template>

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">Name</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right font-medium">Against nothing adjusted</th>
                                    <th class="px-3 py-2.5 font-medium">Left over <span class="font-normal">· whole plan [leanest year — best year]</span></th>
                                    <th class="px-3 py-2.5 font-medium">Income after tax against expenses</th>
                                    <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(outlook, index) in outlooks" :key="outlook.id" class="border-b border-fin-grey-100 align-middle last:border-0 hover:bg-fin-cream-50">
                                    <td class="px-5 py-3">
                                        <Link :href="`/finance/outlooks/${outlook.id}`" class="flex items-center gap-2 font-medium text-fin-black hover:underline">
                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(index) }" aria-hidden="true" />
                                            {{ outlook.name }}
                                        </Link>
                                        <span class="mt-0.5 block pl-[1.125rem] text-xs text-fin-grey-500">
                                            {{ outlook.description || (outlook.adjusted_count ? '' : 'Nothing adjusted yet.') }}
                                            <template v-if="outlook.adjusted_count">{{ outlook.description ? ' · ' : '' }}{{ outlook.adjusted_count }} adjusted</template>
                                            <span class="block">{{ percent(outlook.inflation_rate, 1) }} inflation · {{ percent(outlook.market_return_rate, 1) }} market return</span>
                                        </span>
                                    </td>
                                    <td class="px-3 py-3 text-right font-medium" :class="outlook.net_vs_baseline >= 0 ? 'text-fin-green-600' : 'text-fin-red-600'" :title="moneySigned(outlook.net_vs_baseline)">
                                        {{ outlook.net_vs_baseline === 0 ? '—' : moneyBriefSigned(outlook.net_vs_baseline) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3 text-fin-grey-500">
                                        <template v-if="outlook.left_over">
                                            <span :class="tone(outlook.left_over.total)" :title="money(outlook.left_over.total)">{{ moneyBrief(outlook.left_over.total) }}</span>
                                            [<span :class="tone(outlook.left_over.min.amount)" :title="money(outlook.left_over.min.amount)">{{ moneyBrief(outlook.left_over.min.amount) }}</span> ({{ outlook.left_over.min.year }})
                                            &mdash;
                                            <span :class="tone(outlook.left_over.max.amount)" :title="money(outlook.left_over.max.amount)">{{ moneyBrief(outlook.left_over.max.amount) }}</span> ({{ outlook.left_over.max.year }})]
                                        </template>
                                        <template v-else>—</template>
                                    </td>
                                    <td class="px-3 py-2">
                                        <CashflowSparkline v-if="outlook.totals.length" :totals="outlook.totals" />
                                    </td>
                                    <td class="whitespace-nowrap px-5 py-3 text-right">
                                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${outlook.name}`" @click="show(outlook)"><IconPencil :size="16" /></button>
                                        <button type="button" class="fin-icon-btn" :aria-label="`Copy ${outlook.name}`" @click="duplicate(outlook)"><IconCopy :size="16" /></button>
                                        <button type="button" class="fin-icon-btn" :aria-label="`Remove ${outlook.name}`" @click="remove(outlook)"><IconTrash :size="16" /></button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>
            </template>
        </div>

        <FinDialog ref="dialog" :open="open" :title="editing ? `Edit ${editing.name}` : 'Add an outlook'" @close="open = false">
            <form class="flex flex-col gap-4" @submit.prevent="save">
                <Field label="Name" :error="form.errors.name">
                    <input v-model="form.name" type="text" required maxlength="80" placeholder="e.g. Optimistic">
                </Field>
                <Field label="What it assumes" hint="Optional. A line to remember it by." :error="form.errors.description">
                    <input v-model="form.description" type="text" maxlength="200" placeholder="e.g. Raises every year, rent keeps pace">
                </Field>
                <div class="grid gap-4 sm:grid-cols-2">
                    <Field label="Inflation" suffix="% / yr" :error="form.errors.inflation_rate">
                        <input v-model="form.inflation_rate" type="number" step="0.1" required>
                    </Field>
                    <Field label="Stock market return" suffix="% / yr" :error="form.errors.market_return_rate">
                        <input v-model="form.market_return_rate" type="number" step="0.1" required>
                    </Field>
                </div>

                <div class="mt-2 flex justify-end gap-2">
                    <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                    <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ editing ? 'Save changes' : 'Add outlook' }}</button>
                </div>
            </form>
        </FinDialog>
    </FinShell>
</template>
