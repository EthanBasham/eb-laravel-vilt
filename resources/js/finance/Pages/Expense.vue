<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { IconArrowLeft, IconHistory, IconLinkOff, IconPencil, IconPlayerPlay, IconPlayerStop, IconTrash, IconTrendingUp } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import Field from '../Components/Field.vue';
import FinDialog from '../Components/FinDialog.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, asMonth, duration, money, moneyExact, moneySigned, percentSigned, today } from '../lib/format';

/**
 * An expense's own page: what it really cost, month by month, as recorded
 * on Month at a Glance — so its average and any creep in a subscription's
 * price show — and its history of terms: each price, frequency or stretch
 * it ran for. A change of price or frequency, a stop and a restart are each
 * recorded here as a term of their own, and every tool counts each term for
 * the days it ran.
 */
const props = defineProps({
    // The term running today, else the next to start, else the latest.
    expense: Object,
    // running, stopped or upcoming, with the day that applies.
    status: Object,
    // Its terms, newest first, each with what changed from the one before.
    terms: Array,
    // Newest year first, each with its months newest first.
    years: Array,
    summary: Object,
    // Other expenses that could be put in its history.
    candidates: Array,
    // What it can belong to, for editing a term here.
    holdings: Array,
});

const isStopped = computed(() => props.status.state === 'stopped');
const latest = computed(() => props.terms[0]);
const parentOf = (term) => (term.parent_id ? { id: term.parent_id, name: term.parent_name } : null);
const backHref = computed(() => (props.expense.parent_id ? '/finance/cashflow/household' : '/finance/cashflow'));
const backLabel = computed(() => (props.expense.parent_id ? 'Household expenses' : 'Income & expenses'));

// Editing a term, or recording the next one after the latest.
const editing = ref({ open: false, term: null });
const continuing = ref(false);

const statusTile = computed(() => ({
    running: { label: 'Costs now', value: moneyExact(props.expense.amount), hint: `${props.expense.frequency_label}${props.status.on ? `, until ${asDate(props.status.on)}` : ''}` },
    stopped: { label: 'Stopped', value: props.status.on ? asDate(props.status.on, { month: 'short', year: 'numeric' }) : '—', hint: `Last at ${moneyExact(props.expense.amount)} ${props.expense.frequency_label.toLowerCase()}` },
    upcoming: { label: 'Starts', value: asDate(props.status.on, { month: 'short', day: 'numeric' }), hint: `At ${moneyExact(props.expense.amount)} ${props.expense.frequency_label.toLowerCase()}` },
}[props.status.state]));

// When a term ran, in words.
const span = (term) => {
    if (term.frequency === 'once') return asDate(term.starts_on);
    if (!term.starts_on && !term.ends_on) return 'Always';
    if (!term.starts_on) return `Until ${asDate(term.ends_on)}`;
    if (!term.ends_on) return `Since ${asDate(term.starts_on)}`;

    return `${asDate(term.starts_on)} – ${asDate(term.ends_on)}`;
};
const termState = (term) => {
    if (term.starts_later) return 'Upcoming';

    return term.is_running ? 'Running' : null;
};
const changeLabel = (term) => {
    if (term.yearly_change === null || term.yearly_change === 0) return null;

    return term.yearly_change < 0 ? `saves ${money(-term.yearly_change)} a year` : `${money(term.yearly_change)} more a year`;
};
const previousFrequency = (index) => props.terms[index + 1]?.frequency_label.toLowerCase();

// Stopping it: the latest term ends on the day picked.
const stopping = ref(false);
const stopDialog = ref(null);
const stopForm = useForm({ ends_on: today() });
const openStop = () => {
    stopForm.reset();
    stopForm.clearErrors();
    stopForm.ends_on = today();
    stopping.value = true;
};
const stop = () => stopForm.put(`/finance/cashflow/expenses/${props.expense.id}/stop`, { preserveScroll: true, onSuccess: () => stopDialog.value?.close() });

const unlink = (term) => {
    if (window.confirm(`Take ${term.name} (${span(term)}) out of this history? It stays as an expense of its own.`)) {
        router.delete(`/finance/expense-terms/${term.id}`, { preserveScroll: true });
    }
};
const remove = (term) => {
    if (window.confirm(`Remove ${term.name} (${span(term)}) and what was recorded for it?`)) {
        router.delete(`/finance/flows/${term.id}`, { preserveScroll: true });
    }
};

// Other expenses put into its history: earlier records of the same thing.
const join = useForm({ flow_ids: [] });
const addToHistory = () => join.post(`/finance/cashflow/expenses/${props.expense.id}/joined`, { preserveScroll: true, onSuccess: () => join.reset() });

const varianceClass = (variance) => {
    if (variance === null || Math.abs(variance) < 0.005) return 'text-fin-grey-500';

    return variance > 0 ? 'text-fin-green-700' : 'text-fin-red-600';
};
const monthName = (month) => asDate(`${month}-01`, { month: 'long' });
</script>

<template>
    <FinShell :title="expense.name" :subtitle="`${expense.category_label}${expense.parent_name ? ` · in ${expense.parent_name}` : ''}`">
        <template #actions>
            <Link :href="backHref" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> {{ backLabel }}</Link>
            <button type="button" class="fin-btn fin-btn-quiet" @click="editing = { open: true, term: expense }"><IconPencil :size="16" /> Edit</button>
            <button v-if="isStopped" type="button" class="fin-btn fin-btn-primary" @click="continuing = true"><IconPlayerPlay :size="16" /> Restart</button>
            <template v-else>
                <button type="button" class="fin-btn fin-btn-quiet" @click="openStop"><IconPlayerStop :size="16" /> Stop</button>
                <button type="button" class="fin-btn fin-btn-primary" @click="continuing = true"><IconTrendingUp :size="16" /> Record a change</button>
            </template>
        </template>

        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile feature :label="`Last ${summary.window} months`" :value="money(summary.recent_total)" :hint="summary.recent_count ? `${summary.recent_count} ${summary.recent_count === 1 ? 'month' : 'months'} recorded` : 'Nothing recorded in that time'" />
                <StatTile label="Average a month" :value="summary.monthly_average === null ? '—' : moneyExact(summary.monthly_average)" :hint="summary.running_months ? `Over the ${summary.running_months} ${summary.running_months === 1 ? 'month' : 'months'} it ran` : 'It did not run in that time'" />
                <StatTile label="Average charge" :value="summary.average_charge === null ? '—' : moneyExact(summary.average_charge)" :hint="summary.recorded_count ? `${money(summary.recorded_total)} recorded since ${asMonth(`${summary.since}-01`)}` : 'Record what it cost on Month at a Glance'" />
                <StatTile :label="statusTile.label" :value="statusTile.value" :hint="statusTile.hint" :tone="isStopped ? 'gold' : 'neutral'" />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-3">
                <div class="flex flex-col gap-5 xl:col-span-2">
                    <p v-if="!years.length" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-6 text-sm text-fin-grey-500">
                        Nothing recorded yet. Record what it really cost each month on <Link href="/finance/glance" class="text-fin-green-600 hover:underline">Month at a Glance</Link><template v-if="!expense.is_exact">, or mark it exact to record its amount every month</template>.
                    </p>

                    <Card v-for="year in years" :key="year.year" :title="String(year.year)" :subtitle="year.actual === null ? `${moneyExact(year.planned)} planned` : `${moneyExact(year.actual)} recorded, ${moneyExact(year.planned)} planned`" flush>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                        <th class="px-5 py-2.5 font-medium">Month</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Planned</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Actual</th>
                                        <th class="px-3 py-2.5 text-right font-medium">Difference</th>
                                        <th class="px-5 py-2.5 text-right font-medium" title="From the month recorded before it">Change</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="month in year.months" :key="month.month" class="border-b border-fin-grey-100 last:border-0">
                                        <td class="whitespace-nowrap px-5 py-2.5 text-fin-charcoal">{{ monthName(month.month) }}</td>
                                        <td class="px-3 py-2.5 text-right text-fin-grey-600">{{ moneyExact(month.planned) }}</td>
                                        <td class="px-3 py-2.5 text-right font-medium" :class="month.actual === null ? 'text-fin-grey-400' : 'text-fin-black'">{{ month.actual === null ? '—' : moneyExact(month.actual) }}</td>
                                        <td class="px-3 py-2.5 text-right" :class="varianceClass(month.variance)">{{ month.variance === null ? '—' : moneySigned(month.variance) }}</td>
                                        <td class="px-5 py-2.5 text-right">
                                            <span v-if="month.change" class="rounded-full px-2 py-0.5 text-[11px] font-medium" :class="month.change > 0 ? 'bg-fin-red-100 text-fin-red-600' : 'bg-fin-green-50 text-fin-green-700'">
                                                {{ month.change > 0 ? '+' : '−' }}{{ moneyExact(Math.abs(month.change)) }}
                                            </span>
                                            <span v-else class="text-fin-grey-400">—</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </Card>
                </div>

                <div class="flex flex-col gap-5">
                    <Card title="History" subtitle="Each price, frequency and stretch it ran for. Every tool counts each one for the days it ran." flush>
                        <ul>
                            <li v-for="(term, index) in terms" :key="term.id" class="flex items-start gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-fin-black">
                                        {{ span(term) }}
                                        <span v-if="termState(term)" class="ml-1 rounded-full bg-fin-green-50 px-2 py-0.5 text-[11px] font-normal text-fin-green-700">{{ termState(term) }}</span>
                                    </span>
                                    <span class="block text-fin-charcoal">
                                        {{ moneyExact(term.amount) }} {{ term.frequency_label.toLowerCase() }}<template v-if="term.schedule_label"> · {{ term.schedule_label }}</template>
                                        <span v-if="term.change_percent !== null" class="ml-1 text-xs font-medium" :class="term.change_percent > 0 ? 'text-fin-red-600' : 'text-fin-green-700'">{{ percentSigned(term.change_percent) }}</span>
                                    </span>
                                    <span class="block text-xs text-fin-grey-500">
                                        <template v-if="term.frequency_changed">Was {{ previousFrequency(index) }}<template v-if="changeLabel(term)">: {{ changeLabel(term) }}</template>. </template>
                                        <template v-else-if="changeLabel(term)">{{ changeLabel(term).charAt(0).toUpperCase() + changeLabel(term).slice(1) }}. </template>
                                        <template v-if="term.break_months">After a break of {{ duration(term.break_months) }}. </template>
                                        <template v-if="term.name !== expense.name">As {{ term.name }}. </template>
                                        <template v-if="term.recorded_count">{{ moneyExact(term.recorded) }} recorded.</template>
                                    </span>
                                </span>
                                <span class="whitespace-nowrap">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${term.name}, ${span(term)}`" @click="editing = { open: true, term }"><IconPencil :size="16" /></button>
                                    <button v-if="terms.length > 1" type="button" class="fin-icon-btn" :aria-label="`Take ${term.name}, ${span(term)}, out of this history`" @click="unlink(term)"><IconLinkOff :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove ${term.name}, ${span(term)}`" @click="remove(term)"><IconTrash :size="16" /></button>
                                </span>
                            </li>
                        </ul>
                    </Card>

                    <Card v-if="candidates.length" title="Add earlier records" subtitle="Expenses entered separately for the same thing — before a price change, or before it was stopped and started again. Each keeps its dates and what was recorded for it." flush>
                        <form @submit.prevent="addToHistory">
                            <label v-for="candidate in candidates" :key="candidate.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-2.5 text-sm">
                                <input v-model="join.flow_ids" type="checkbox" :value="candidate.id">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-fin-black">{{ candidate.name }}</span>
                                    <span class="block text-xs text-fin-grey-500">{{ moneyExact(candidate.amount) }} {{ candidate.frequency_label.toLowerCase() }} · {{ span(candidate) }}</span>
                                </span>
                            </label>
                            <div class="flex items-center justify-between gap-3 border-t border-fin-grey-100 px-5 py-3">
                                <span class="text-xs text-fin-red-600">{{ join.errors.flow_ids ?? Object.values(join.errors)[0] }}</span>
                                <button type="submit" class="fin-btn fin-btn-primary" :disabled="!join.flow_ids.length || join.processing"><IconHistory :size="16" /> Add to history</button>
                            </div>
                        </form>
                    </Card>
                </div>
            </div>
        </div>

        <FlowForm :open="editing.open" :flow="editing.term" direction="expense" :parent="editing.term ? parentOf(editing.term) : null" :holdings="holdings" @close="editing.open = false" />
        <FlowForm :open="continuing" :continues="latest" :restarts="isStopped" :parent="parentOf(latest)" direction="expense" :holdings="holdings" @close="continuing = false" />

        <FinDialog ref="stopDialog" :open="stopping" :title="`Stop ${expense.name}`" small @close="stopping = false">
            <form class="flex flex-col gap-4" @submit.prevent="stop">
                <Field label="Last day" hint="Nothing lands after it. Restart it here whenever it comes back." :error="stopForm.errors.ends_on">
                    <input v-model="stopForm.ends_on" type="date" required>
                </Field>
                <div class="flex justify-end gap-2">
                    <button type="button" class="fin-btn fin-btn-quiet" @click="stopDialog?.close()">Cancel</button>
                    <button type="submit" class="fin-btn fin-btn-primary" :disabled="stopForm.processing">Stop it</button>
                </div>
            </form>
        </FinDialog>
    </FinShell>
</template>
