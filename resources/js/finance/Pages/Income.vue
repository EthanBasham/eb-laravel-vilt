<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowLeft, IconChevronLeft, IconChevronRight, IconClockPause, IconPencil, IconTrash } from '@tabler/icons-vue';
import { ref } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import IncomeDeferralForm from '../Components/IncomeDeferralForm.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, asMonth, heldMonths, money, moneyExact } from '../lib/format';

/**
 * A recurring income's own page: when it lands in a year, month by month,
 * and its deferrals — payments held back and paid together later, such as
 * quarterly contract pay taken in December. Month and Year at a Glance and
 * the year's tax follow what lands here.
 */
const props = defineProps({
    income: Object,
    year: Number,
    is_current: Boolean,
    // Each month of the year: its landings, what a deferral holds of it and until when.
    months: Array,
    summary: Object,
    // Its deferrals, each with what it holds in all.
    deferrals: Array,
    // What it can belong to, for editing it here.
    holdings: Array,
});

const editing = ref(false);
const deferralForm = ref({ open: false, deferral: null });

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
                                    <th class="px-5 py-2.5 text-right font-medium">Amount</th>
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
                                    </td>
                                    <td class="px-5 py-2.5 text-right font-medium" :class="month.landed ? 'text-fin-black' : ''">{{ month.landed ? moneyExact(month.landed) : '—' }}</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                    <td colspan="2" class="px-5 py-3 font-medium text-fin-black">{{ year }}</td>
                                    <td class="px-5 py-3 text-right font-semibold text-fin-black">{{ moneyExact(summary.landed) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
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

        <FlowForm :open="editing" :flow="income" direction="income" :holdings="holdings" @close="editing = false" />
        <IncomeDeferralForm :open="deferralForm.open" :deferral="deferralForm.deferral" :income="income" @close="deferralForm.open = false" />
    </FinShell>
</template>
