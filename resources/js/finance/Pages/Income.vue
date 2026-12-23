<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowLeft, IconChevronLeft, IconChevronRight, IconClockPause, IconPencil, IconTrash, IconTrendingUp } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import IncomeAdjustmentForm from '../Components/IncomeAdjustmentForm.vue';
import IncomeDeferralForm from '../Components/IncomeDeferralForm.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, asMonth, heldMonths, money, moneyExact, moneySigned, percent, percentSigned } from '../lib/format';

/**
 * A recurring income's own page: when it lands in a year, month by month;
 * its changes in pay — raises, rent increases, hours cut for a while — and
 * how far they have moved it; and its deferrals — payments held back and
 * paid together later, such as quarterly contract pay taken in December.
 * What was recorded for it on Month at a Glance shows beside what was
 * planned, and each year's total beside the others.
 * Month and Year at a Glance and the year's tax follow what lands here.
 */
const props = defineProps({
    income: Object,
    year: Number,
    is_current: Boolean,
    // Each month of the year: its landings, what was recorded for it, what a deferral holds of it and until when.
    months: Array,
    summary: Object,
    // What was recorded each year, newest first: { year, actual, planned, variance, months }.
    recorded: Array,
    // Its changes in pay, oldest first.
    adjustments: Array,
    // How far the lasting changes in effect have moved its pay, or null.
    history: Object,
    // Its deferrals, each with what it holds in all.
    deferrals: Array,
    // What it can belong to, for editing it here.
    holdings: Array,
});

const editing = ref(false);
const deferralForm = ref({ open: false, deferral: null });
const adjustmentForm = ref({ open: false, adjustment: null });

const removeAdjustment = (adjustment) => {
    if (window.confirm(`Remove the change from ${asDate(adjustment.starts_on)}? The income's amount stays as it is.`)) {
        router.delete(`/finance/income-adjustments/${adjustment.id}`, { preserveScroll: true });
    }
};

// The newest first: the change most often looked for is the latest.
const newestAdjustments = computed(() => [...props.adjustments].reverse());
const startingIn = (month) => props.adjustments.filter((adjustment) => adjustment.starts_on.startsWith(month));
const changeLabel = (adjustment) => {
    if (adjustment.is_temporary) return `${moneyExact(adjustment.amount)} through ${asDate(adjustment.ends_on)}`;

    return `${adjustment.change > 0 ? 'Up' : 'Down'} to ${moneyExact(adjustment.amount)}`;
};
const isUpcoming = (adjustment) => !adjustment.is_temporary && !adjustment.is_applied;

const removeIncome = () => {
    if (window.confirm(`Remove ${props.income.name}?`)) {
        router.delete(`/finance/flows/${props.income.id}`);
    }
};

const removeDeferral = (deferral) => {
    if (window.confirm(`Remove this deferral? Payments due ${heldMonths(deferral)} land on schedule again.`)) {
        router.delete(`/finance/income-deferrals/${deferral.id}`, { preserveScroll: true });
    }
};

const yearHref = (year) => `/finance/cashflow/incomes/${props.income.id}?year=${year}`;
const varianceClass = (variance) => {
    if (variance === null || Math.abs(variance) < 0.005) return 'text-fin-grey-500';

    return variance > 0 ? 'text-fin-green-700' : 'text-fin-red-600';
};
const dayOf = (on) => asDate(on, { month: 'short', day: 'numeric' });
</script>

<template>
    <FinShell :title="income.name" :subtitle="`${income.category_label} · ${moneyExact(income.amount)} ${income.frequency_label}${income.schedule_label ? ` · ${income.schedule_label}` : ''}`">
        <template #actions>
            <Link href="/finance/cashflow" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Income &amp; expenses</Link>
            <button type="button" class="fin-btn fin-btn-quiet" @click="editing = true"><IconPencil :size="16" /> Edit</button>
            <button type="button" class="fin-btn fin-btn-danger" @click="removeIncome"><IconTrash :size="16" /> Remove</button>
        </template>

        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile feature :label="`${year} as it lands`" :value="money(summary.landed)" hint="What the glance pages and the year's tax count" />
                <StatTile label="Run rate" :value="money(summary.run_rate)" hint="A year at today's amount, as Income & expenses counts it" />
                <StatTile label="Held back" :value="money(summary.held)" :hint="summary.held ? `Of ${year}'s payments, paid later` : 'Nothing deferred this year'" />
                <StatTile
                    label="Next payment" :value="summary.next ? money(summary.next.amount) : '—'"
                    :hint="summary.next ? (summary.next.on ? asDate(summary.next.on) : `Over ${asMonth(`${summary.next.month}-01`)}`) : 'None in the next two years'"
                />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-3">
                <Card :title="`${year}, month by month`" subtitle="When each payment lands. Held payments land together on the day they are paid." class="xl:col-span-2" flush>
                    <template #actions>
                        <Link :href="yearHref(year - 1)" class="fin-icon-btn" :aria-label="`${year - 1}`" preserve-scroll><IconChevronLeft :size="16" /></Link>
                        <Link v-if="!is_current" :href="yearHref(new Date().getFullYear())" class="fin-btn fin-btn-quiet" preserve-scroll>This year</Link>
                        <Link :href="yearHref(year + 1)" class="fin-icon-btn" :aria-label="`${year + 1}`" preserve-scroll><IconChevronRight :size="16" /></Link>
                    </template>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">Month</th>
                                    <th class="px-3 py-2.5 font-medium">Lands</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Planned</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Actual</th>
                                    <th class="px-5 py-2.5 text-right font-medium">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="month in months" :key="month.month" class="border-b border-fin-grey-100 last:border-0" :class="{ 'text-fin-grey-500': !month.landed && !month.held }">
                                    <td class="whitespace-nowrap px-5 py-2.5 text-fin-charcoal">{{ asDate(`${month.month}-01`, { month: 'long' }) }}</td>
                                    <td class="px-3 py-2.5">
                                        <span v-if="month.landings.length" class="text-fin-grey-600">
                                            {{ month.landings.map((landing) => landing.on ? dayOf(landing.on) : 'Over the month').join(', ') }}
                                        </span>
                                        <span v-else-if="!month.held">—</span>
                                        <span v-if="month.held" class="block text-xs text-fin-gold-600">{{ moneyExact(month.held) }} held until {{ asDate(month.held_until) }}</span>
                                        <span v-for="adjustment in startingIn(month.month)" :key="adjustment.id" class="block text-xs text-fin-grey-500">
                                            {{ changeLabel(adjustment) }} from {{ dayOf(adjustment.starts_on) }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2.5 text-right" :class="month.landed ? 'text-fin-charcoal' : ''">{{ month.landed ? moneyExact(month.landed) : '—' }}</td>
                                    <td class="px-3 py-2.5 text-right font-medium" :class="month.actual === null ? 'text-fin-grey-400' : 'text-fin-black'">{{ month.actual === null ? '—' : moneyExact(month.actual) }}</td>
                                    <td class="px-5 py-2.5 text-right" :class="varianceClass(month.variance)">{{ month.variance === null ? '—' : moneySigned(month.variance) }}</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                    <td colspan="2" class="px-5 py-3 font-medium text-fin-black">{{ year }}</td>
                                    <td class="px-3 py-3 text-right font-medium text-fin-charcoal">{{ moneyExact(summary.landed) }}</td>
                                    <td class="px-3 py-3 text-right font-semibold text-fin-black">{{ summary.actual === null ? '—' : moneyExact(summary.actual) }}</td>
                                    <td class="px-5 py-3 text-right" :class="varianceClass(summary.variance)" title="Over the months recorded">{{ summary.variance === null ? '—' : moneySigned(summary.variance) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </Card>

                <div class="flex flex-col gap-5">
                    <Card title="Recorded by year" subtitle="What really came in, as recorded on Month at a Glance, against what those months planned." flush>
                        <p v-if="!recorded.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">Nothing recorded yet. Record what came in each month on <Link href="/finance/glance" class="text-fin-green-600 hover:underline">Month at a Glance</Link>.</p>
                        <ul v-else>
                            <li v-for="row in recorded" :key="row.year" class="flex items-center justify-between gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                                <span>
                                    <Link :href="yearHref(row.year)" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline" :aria-current="row.year === year ? 'page' : undefined" preserve-scroll>{{ row.year }}</Link>
                                    <span class="block text-xs text-fin-grey-500">{{ row.months }} {{ row.months === 1 ? 'month' : 'months' }} recorded</span>
                                </span>
                                <span class="text-right tabular-nums">
                                    <span class="block font-medium text-fin-black">{{ moneyExact(row.actual) }}</span>
                                    <span class="block text-xs" :class="varianceClass(row.variance)">{{ Math.abs(row.variance) < 0.005 ? 'As planned' : `${moneySigned(row.variance)} against plan` }}</span>
                                </span>
                            </li>
                        </ul>
                    </Card>

                    <Card title="Changes in pay" subtitle="Raises, rent increases, hours cut for a while. Payments before a change land at what it paid then, so the glance pages plan what was really due." flush>
                        <template #actions>
                            <button type="button" class="fin-btn fin-btn-quiet" @click="adjustmentForm = { open: true, adjustment: null }"><IconTrendingUp :size="16" /> Record a change</button>
                        </template>
                        <p v-if="history" class="border-t border-fin-grey-100 px-5 py-3 text-sm text-fin-charcoal">
                            <span class="font-medium" :class="history.change_percent >= 0 ? 'text-fin-green-700' : 'text-fin-red-600'">{{ percentSigned(history.change_percent) }}</span>
                            since {{ asDate(history.since) }}: {{ moneyExact(history.from) }} to {{ moneyExact(history.to) }}<template v-if="history.yearly_percent !== null">, {{ percent(history.yearly_percent) }} a year</template>
                        </p>
                        <p v-if="!adjustments.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None recorded. Every payment is {{ moneyExact(income.amount) }}.</p>
                        <ul v-else>
                            <li v-for="adjustment in newestAdjustments" :key="adjustment.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-fin-black">
                                        {{ asDate(adjustment.starts_on) }}
                                        <span class="ml-1 font-normal" :class="adjustment.change >= 0 ? 'text-fin-green-700' : 'text-fin-red-600'">{{ percentSigned(adjustment.change_percent) }}</span>
                                        <span v-if="adjustment.is_temporary" class="ml-1 text-xs font-normal text-fin-gold-600">Temporary</span>
                                        <span v-else-if="isUpcoming(adjustment)" class="ml-1 text-xs font-normal text-fin-grey-500">Upcoming</span>
                                    </span>
                                    <span class="block text-xs text-fin-grey-500">
                                        {{ moneyExact(adjustment.previous_amount) }} to {{ moneyExact(adjustment.amount) }}<template v-if="adjustment.is_temporary"> through {{ asDate(adjustment.ends_on) }}</template><template v-if="adjustment.notes"> · {{ adjustment.notes }}</template>
                                    </span>
                                </span>
                                <span class="whitespace-nowrap">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit the change from ${asDate(adjustment.starts_on)}`" @click="adjustmentForm = { open: true, adjustment }"><IconPencil :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove the change from ${asDate(adjustment.starts_on)}`" @click="removeAdjustment(adjustment)"><IconTrash :size="16" /></button>
                                </span>
                            </li>
                        </ul>
                    </Card>

                    <Card title="Deferrals" subtitle="Payments held back and paid together later. The cash moves, and the tax on it: pay held into January is taxed next year." flush>
                        <template #actions>
                            <button type="button" class="fin-btn fin-btn-quiet" @click="deferralForm = { open: true, deferral: null }"><IconClockPause :size="16" /> Defer payments</button>
                        </template>
                        <p v-if="!deferrals.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None. Every payment lands on its schedule.</p>
                        <ul v-else>
                            <li v-for="deferral in deferrals" :key="deferral.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-fin-black">Due {{ heldMonths(deferral) }}</span>
                                    <span class="block text-xs text-fin-grey-500">{{ moneyExact(deferral.held) }} paid {{ asDate(deferral.paid_on) }}<template v-if="deferral.notes"> · {{ deferral.notes }}</template></span>
                                </span>
                                <span class="whitespace-nowrap">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit the deferral of payments due ${heldMonths(deferral)}`" @click="deferralForm = { open: true, deferral }"><IconPencil :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove the deferral of payments due ${heldMonths(deferral)}`" @click="removeDeferral(deferral)"><IconTrash :size="16" /></button>
                                </span>
                            </li>
                        </ul>
                    </Card>
                </div>
            </div>
        </div>

        <FlowForm :open="editing" :flow="income" direction="income" :holdings="holdings" @close="editing = false" />
        <IncomeAdjustmentForm :open="adjustmentForm.open" :adjustment="adjustmentForm.adjustment" :income="income" @close="adjustmentForm.open = false" />
        <IncomeDeferralForm :open="deferralForm.open" :deferral="deferralForm.deferral" :income="income" @close="deferralForm.open = false" />
    </FinShell>
</template>
