<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconCheck, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import StatTile from '../Components/StatTile.vue';
import IncomeShiftForm from '../Components/IncomeShiftForm.vue';
import TaxPaymentForm from '../Components/TaxPaymentForm.vue';
import { asDate, money, moneyExact, moneySigned, percent } from '../lib/format';

/**
 * Taxes: this year's estimate worked through from the incomes as they run
 * today, set against what the paychecks withhold and the estimated
 * payments recorded here,
 * and the years ahead as the incomes are projected.
 */
const props = defineProps({
    year: Number,
    filing_status: String,
    state: String,
    income: Object,
    estimate: Object,
    comparison: Array,
    jobs: Array,
    projection: Array,
    payments: Array,
    schedule: Array,
    jurisdictions: Object,
    shifts: Array,
    taxed_incomes: Array,
});

const shiftForm = ref({ open: false, shift: null });
const recordShift = () => { shiftForm.value = { open: true, shift: null }; };
const editShift = (shift) => { shiftForm.value = { open: true, shift }; };
const removeShift = (shift) => {
    if (window.confirm(`Remove the ${money(shift.amount)} shift of ${shift.flow_name}?`)) {
        router.delete(`/finance/income-shifts/${shift.id}`, { preserveScroll: true });
    }
};

const paidTotal = computed(() => props.comparison.reduce((sum, row) => sum + row.paid, 0));
const differenceTotal = computed(() => props.comparison.reduce((sum, row) => sum + row.difference, 0));
const hasPaid = computed(() => paidTotal.value > 0);

// Whether anything needs paying by hand this year: the schedule is shown
// only then, or once a payment has been recorded.
const owesEstimates = computed(() => props.schedule.some((row) => row.federal.due > 0 || row.state_local.due > 0));

const form = ref({ open: false, payment: null, preset: {} });
const record = (preset = {}) => { form.value = { open: true, payment: null, preset }; };
const edit = (payment) => { form.value = { open: true, payment, preset: {} }; };
const remove = (payment) => {
    if (window.confirm(`Remove the ${money(payment.amount)} payment of ${asDate(payment.paid_on)}?`)) {
        router.delete(`/finance/tax-payments/${payment.id}`, { preserveScroll: true });
    }
};

// A quarter's line: paid in full, late, or still to come.
const status = (row, group) => {
    const { due, paid } = row[group];
    if (due <= 0 && paid <= 0) return { label: '—', tone: 'text-fin-grey-400' };
    if (paid >= due - 0.5) return { label: 'Paid', tone: 'text-fin-green-600' };
    if (row.is_past) return { label: `${money(due - paid)} short`, tone: 'text-fin-red-600' };
    return { label: 'Due', tone: 'text-fin-grey-600' };
};
</script>

<template>
    <FinShell title="Taxes" :subtitle="`${year} as it lands · ${filing_status}${state ? ` · ${state}` : ''}. An estimate for planning, not a return.`">
        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile feature label="Estimated tax" :value="money(estimate.total)" :hint="`${percent(estimate.effective_rate, 1)} of ${money(income.gross)} gross`" />
                <StatTile label="Federal bracket" :value="percent(estimate.marginal_rate, 0)" hint="What the next dollar of ordinary income is taxed at" />
                <StatTile label="Paid this year" :value="money(paidTotal)" :hint="hasPaid ? 'Withheld from paychecks at today\'s run rate, and estimated payments made' : 'Add your pay stub taxes, or record an estimated payment'" />
                <StatTile
                    label="Refund or owed" :value="hasPaid ? moneySigned(differenceTotal) : '—'"
                    :hint="hasPaid ? (differenceTotal >= 0 ? 'Paying in more than the estimate' : 'Paying in less than the estimate') : 'Needs what is paid'"
                    :tone="hasPaid ? (differenceTotal >= 0 ? 'good' : 'bad') : 'neutral'"
                />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-2">
                <Card title="How it is worked out" :subtitle="`What ${year} brings in, one-time amounts included.`" flush>
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="row in income.by_treatment" :key="row.label" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">{{ row.label }}</td>
                                <td class="px-5 py-2.5 text-right">{{ money(row.amount) }}</td>
                            </tr>
                            <tr v-if="income.before_tax_deductions" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Before-tax deductions <span class="block text-xs text-fin-grey-500">401(k), HSA, premiums: out of the wages above already</span></td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">{{ money(income.before_tax_deductions) }}</td>
                            </tr>
                            <tr v-if="income.shifted" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">
                                    {{ income.shifted < 0 ? 'Shifted to another year' : 'Shifted in from another year' }}
                                    <span class="block text-xs text-fin-grey-500">Income shifts below, already in the amounts above</span>
                                </td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">{{ moneySigned(income.shifted) }}</td>
                            </tr>
                            <tr v-if="income.rental_deductions" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Rental expenses <span class="block text-xs text-fin-grey-500">Each property's expenses, mortgage interest and depreciation, out of its rent above already, as far as its rent goes</span></td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">{{ money(income.rental_deductions) }}</td>
                            </tr>
                            <tr v-if="income.rental_loss || income.suspended_losses" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">
                                    Rental loss off other income
                                    <span class="block text-xs text-fin-grey-500">
                                        {{ income.rental_losses }}, as set in Settings<template v-if="income.suspended_losses"> · {{ money(income.suspended_losses) }} more carried into next year</template>
                                    </span>
                                </td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">{{ money(income.rental_loss) }}</td>
                            </tr>
                            <tr v-if="income.untaxed > 0" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Not taxed</td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">{{ money(income.untaxed) }}</td>
                            </tr>
                            <tr v-if="income.se_deduction" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Half of self-employment tax</td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">−{{ money(income.se_deduction) }}</td>
                            </tr>
                            <tr class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Standard deduction</td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">−{{ money(income.standard_deduction) }}</td>
                            </tr>
                            <tr v-if="income.qbi_deduction" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Qualified business income deduction <span class="block text-xs text-fin-grey-500">20% of contract and business income</span></td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">−{{ money(income.qbi_deduction) }}</td>
                            </tr>
                            <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                <td class="px-5 py-2.5 font-medium text-fin-black">Taxable ordinary income</td>
                                <td class="px-5 py-2.5 text-right font-medium">{{ money(income.taxable_ordinary) }}</td>
                            </tr>
                            <tr class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Federal income tax</td>
                                <td class="px-5 py-2.5 text-right">{{ money(estimate.income) }}</td>
                            </tr>
                            <tr v-if="estimate.capital_gains" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Capital gains tax</td>
                                <td class="px-5 py-2.5 text-right">{{ money(estimate.capital_gains) }}</td>
                            </tr>
                            <tr v-if="estimate.self_employment" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Self-employment tax</td>
                                <td class="px-5 py-2.5 text-right">{{ money(estimate.self_employment) }}</td>
                            </tr>
                            <tr class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">Social Security &amp; Medicare on wages</td>
                                <td class="px-5 py-2.5 text-right">{{ money(estimate.wage_payroll) }}</td>
                            </tr>
                            <tr class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-charcoal">State &amp; local</td>
                                <td class="px-5 py-2.5 text-right">{{ money(estimate.state_local) }}</td>
                            </tr>
                            <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                <td class="px-5 py-3 font-medium text-fin-black">Total</td>
                                <td class="px-5 py-3 text-right font-semibold">{{ money(estimate.total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </Card>

                <div class="flex flex-col gap-5">
                    <Card title="Paid against the estimate" subtitle="What your paychecks withhold, a year at today's run rate, and the estimated payments recorded for the year." flush>
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2 font-medium">Tax</th>
                                    <th class="px-3 py-2 text-right font-medium">Estimated</th>
                                    <th class="px-3 py-2 text-right font-medium">Paid</th>
                                    <th class="px-5 py-2 text-right font-medium">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in comparison" :key="row.key" class="border-b border-fin-grey-100 last:border-0">
                                    <td class="px-5 py-2.5 text-fin-charcoal">{{ row.label }}</td>
                                    <td class="px-3 py-2.5 text-right">{{ money(row.estimated) }}</td>
                                    <td class="px-3 py-2.5 text-right">
                                        {{ money(row.paid) }}
                                        <span v-if="row.paid_by_hand && row.withheld" class="block text-[11px] text-fin-grey-500">{{ money(row.withheld) }} withheld + {{ money(row.paid_by_hand) }} paid</span>
                                    </td>
                                    <td class="px-5 py-2.5 text-right font-medium" :class="row.difference >= 0 ? 'text-fin-green-600' : 'text-fin-red-600'">{{ moneySigned(row.difference) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="border-t border-fin-grey-100 px-5 py-3 text-xs text-fin-grey-500">Above nothing, more is going in than the estimate says is owed: a refund, roughly. Below, a bill.</p>
                    </Card>

                    <Card title="By income" subtitle="Each W-2 job's paycheck carries its own deductions and withholding." flush>
                        <p v-if="!jobs.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">No wages or contract income yet.</p>
                        <table v-else class="w-full text-sm">
                            <tbody>
                                <tr v-for="job in jobs" :key="job.id" class="border-t border-fin-grey-100">
                                    <td class="px-5 py-2.5">
                                        <Link v-if="job.has_paycheck" :href="`/finance/paychecks/${job.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ job.name }}</Link>
                                        <span v-else class="font-medium text-fin-black">{{ job.name }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ job.taxation_label }} · {{ money(job.gross) }} in {{ year }}<template v-if="job.before_tax"> · {{ money(job.before_tax) }} before tax</template></span>
                                    </td>
                                    <td class="px-5 py-2.5 text-right">
                                        <span v-if="job.paid">{{ money(job.paid) }}<span class="block text-[11px] text-fin-grey-500">{{ job.is_one_time ? 'withheld' : 'paid a year' }}</span></span>
                                        <Link v-else-if="job.has_paycheck" :href="`/finance/paychecks/${job.id}`" class="text-xs text-fin-green-600 hover:underline">Add what is withheld</Link>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </Card>
                </div>
            </div>

            <Card title="Estimated payments" :subtitle="owesEstimates ? `What withholding leaves for ${year}, a quarter at a time, and what you have paid. Due dates on a weekend or holiday move to the next business day.` : 'Withholding covers the estimate, so nothing needs paying by hand. Record a payment here if you make one.'" flush>
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="record()"><IconPlus :size="16" /> Record a payment</button>
                </template>

                <div v-if="owesEstimates" class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2 font-medium">Installment</th>
                                <th class="px-3 py-2 text-right font-medium">Federal due</th>
                                <th class="px-3 py-2 text-right font-medium">Paid</th>
                                <th class="px-3 py-2 text-right font-medium">State &amp; local due</th>
                                <th class="px-3 py-2 text-right font-medium">Paid</th>
                                <th class="px-5 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in schedule" :key="row.quarter" class="border-b border-fin-grey-100 last:border-0">
                                <td class="px-5 py-2.5 text-fin-charcoal">Q{{ row.quarter }} <span class="text-xs text-fin-grey-500">· due {{ asDate(row.due_on) }}</span></td>
                                <td class="px-3 py-2.5 text-right">{{ money(row.federal.due) }}</td>
                                <td class="px-3 py-2.5 text-right">
                                    {{ money(row.federal.paid) }}
                                    <span class="block text-[11px]" :class="status(row, 'federal').tone">{{ status(row, 'federal').label }}</span>
                                </td>
                                <td class="px-3 py-2.5 text-right">{{ money(row.state_local.due) }}</td>
                                <td class="px-3 py-2.5 text-right">
                                    {{ money(row.state_local.paid) }}
                                    <span class="block text-[11px]" :class="status(row, 'state_local').tone">{{ status(row, 'state_local').label }}</span>
                                </td>
                                <td class="whitespace-nowrap px-5 py-2.5 text-right">
                                    <button
                                        v-if="row.federal.paid < row.federal.due - 0.5" type="button" class="fin-btn fin-btn-quiet"
                                        @click="record({ quarter: row.quarter, jurisdiction: 'federal', amount: Math.round((row.federal.due - row.federal.paid) * 100) / 100 })"
                                    >
                                        <IconCheck :size="16" /> Record
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <table v-if="payments.length" class="w-full text-sm" :class="{ 'border-t border-fin-grey-200': owesEstimates }">
                    <caption class="px-5 pb-1 pt-4 text-left text-xs font-medium text-fin-grey-500">Recorded payments</caption>
                    <tbody>
                        <tr v-for="payment in payments" :key="payment.id" class="border-t border-fin-grey-100">
                            <td class="px-5 py-2.5 text-fin-charcoal">
                                {{ asDate(payment.paid_on) }}
                                <span class="block text-xs text-fin-grey-500">
                                    {{ payment.jurisdiction_label }} · {{ payment.tax_year }}<template v-if="payment.quarter"> Q{{ payment.quarter }}</template><template v-if="payment.notes"> · {{ payment.notes }}</template>
                                </span>
                            </td>
                            <td class="px-3 py-2.5 text-right">{{ moneyExact(payment.amount) }}</td>
                            <td class="whitespace-nowrap px-5 py-2.5 text-right">
                                <button type="button" class="fin-icon-btn" aria-label="Edit payment" @click="edit(payment)"><IconPencil :size="16" /></button>
                                <button type="button" class="fin-icon-btn" aria-label="Remove payment" @click="remove(payment)"><IconTrash :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </Card>

            <Card title="Income shifts" subtitle="Pay taxed in another year than it arrives: contract pay deferred to January, a bonus paid after the year it was earned. It moves the tax, not the cash." flush>
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" :disabled="!taxed_incomes.length" @click="recordShift()"><IconPlus :size="16" /> Shift income</button>
                </template>

                <p v-if="!shifts.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None. Every income is taxed in the year it is projected to arrive.</p>

                <table v-else class="w-full text-sm">
                    <tbody>
                        <tr v-for="shift in shifts" :key="shift.id" class="border-t border-fin-grey-100">
                            <td class="px-5 py-2.5 text-fin-charcoal">
                                {{ shift.flow_name }}
                                <span class="block text-xs text-fin-grey-500">Earned {{ shift.from_year }}, taxed {{ shift.to_year }}<template v-if="shift.notes"> · {{ shift.notes }}</template></span>
                            </td>
                            <td class="px-3 py-2.5 text-right">{{ moneyExact(shift.amount) }}</td>
                            <td class="whitespace-nowrap px-5 py-2.5 text-right">
                                <button type="button" class="fin-icon-btn" :aria-label="`Edit the shift of ${shift.flow_name}`" @click="editShift(shift)"><IconPencil :size="16" /></button>
                                <button type="button" class="fin-icon-btn" :aria-label="`Remove the shift of ${shift.flow_name}`" @click="removeShift(shift)"><IconTrash :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </Card>

            <Card title="The years ahead" subtitle="Your incomes as projected, before any outlook, on tables that rise with inflation. Income shifts move income between years." flush>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2 font-medium">Year</th>
                                <th class="px-3 py-2 text-right font-medium">Income</th>
                                <th class="px-3 py-2 text-right font-medium">Federal</th>
                                <th class="px-3 py-2 text-right font-medium">Payroll / SE</th>
                                <th class="px-3 py-2 text-right font-medium">State &amp; local</th>
                                <th class="px-3 py-2 text-right font-medium">Total</th>
                                <th class="px-5 py-2 text-right font-medium">Effective</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in projection" :key="row.year" class="border-b border-fin-grey-100 last:border-0">
                                <td class="px-5 py-2.5 text-fin-charcoal">{{ row.year }} <span class="text-xs text-fin-grey-500">· {{ row.age }}</span></td>
                                <td class="px-3 py-2.5 text-right">{{ money(row.income) }}</td>
                                <td class="px-3 py-2.5 text-right text-fin-grey-600">{{ money(row.federal) }}</td>
                                <td class="px-3 py-2.5 text-right text-fin-grey-600">{{ money(row.payroll) }}</td>
                                <td class="px-3 py-2.5 text-right text-fin-grey-600">{{ money(row.state_local) }}</td>
                                <td class="px-3 py-2.5 text-right font-medium text-fin-black">{{ money(row.total) }}</td>
                                <td class="px-5 py-2.5 text-right text-fin-grey-600">{{ percent(row.effective_rate, 1) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>
        </div>

        <IncomeShiftForm :open="shiftForm.open" :shift="shiftForm.shift" :incomes="taxed_incomes" :year="year" @close="shiftForm.open = false" />
        <TaxPaymentForm :open="form.open" :payment="form.payment" :preset="form.preset" :jurisdictions="jurisdictions" :year="year" @close="form.open = false" />
    </FinShell>
</template>
