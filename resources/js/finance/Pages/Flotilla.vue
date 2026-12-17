<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { IconArrowLeft, IconHistory, IconPencil, IconPlus, IconRefresh, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import EscrowForm from '../Components/EscrowForm.vue';
import FinDialog from '../Components/FinDialog.vue';
import FinShell from '../Components/FinShell.vue';
import FlotillaForm from '../Components/FlotillaForm.vue';
import FlowForm from '../Components/FlowForm.vue';
import FlowTable from '../Components/FlowTable.vue';
import HoldingForm from '../Components/HoldingForm.vue';
import RefinanceForm from '../Components/RefinanceForm.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, money, moneyExact, moneySigned, percent } from '../lib/format';

/**
 * One flotilla: its asset, the loans against it, and what it earns and
 * costs, under its one name.
 */
const props = defineProps({
    flotilla: Object,
    flows: Array,
    // Every holding in it, as { id, name }.
    holdings: Array,
    // Its loans' refinances, oldest first.
    refinances: Array,
    // Where cash taken out of a refinance can be paid in, as { id, name }.
    accounts: Array,
});

const armadaName = computed(() => (usePage().props.armadas ?? []).find((armada) => armada.id === props.flotilla.armada_id)?.name);
const asFlotilla = computed(() => ({ id: props.flotilla.id, name: props.flotilla.name, kind: props.flotilla.kind }));

// What it clears a month once the loans are paid.
const monthlyCashflow = computed(() => props.flotilla.monthly_net - props.flotilla.loan_payments);

const editing = ref(false);
// The holding being edited, or `{ side }` for a new one, or null.
const holdingForm = ref(null);

const flowForm = ref({ open: false, flow: null, direction: 'income' });
const addFlow = (direction) => { flowForm.value = { open: true, flow: null, direction }; };
const editFlow = (flow) => { flowForm.value = { open: true, flow, direction: flow.direction }; };

const income = computed(() => props.flows.filter((flow) => flow.direction === 'income'));
const expenses = computed(() => props.flows.filter((flow) => flow.direction === 'expense'));

// The loan being refinanced, or the refinance being edited with its loan.
const refinanceForm = ref({ open: false, loan: null, refinance: null });
const refinance = (loan) => { refinanceForm.value = { open: true, loan, refinance: null }; };
const editRefinance = (entry) => { refinanceForm.value = { open: true, loan: props.flotilla.loans.find((loan) => loan.id === entry.holding_id), refinance: entry }; };

// The loan whose escrow is being edited, amount by amount.
const escrowLoan = ref(null);

// Removing asks what to do with what is in it.
const removing = ref(false);
const removeDialog = ref(null);
const remove = (members) => router.delete(`/finance/flotillas/${props.flotilla.id}`, { data: { members } });
</script>

<template>
    <FinShell :title="flotilla.name" :subtitle="[flotilla.kind_label, armadaName].filter(Boolean).join(' · ')">
        <template #actions>
            <Link href="/finance/fleet" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Fleet</Link>
            <button type="button" class="fin-btn fin-btn-quiet" @click="editing = true"><IconPencil :size="16" /> Edit</button>
            <button type="button" class="fin-btn fin-btn-danger" @click="removing = true"><IconTrash :size="16" /> Remove</button>
        </template>

        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile feature label="Value" :value="money(flotilla.value)" :hint="flotilla.asset ? `Growing ${percent(flotilla.asset.expected_rate)} a year` : 'No property recorded'" />
                <StatTile label="Owed" :value="money(flotilla.owed)" :hint="flotilla.loans.length ? `${flotilla.loans.length} ${flotilla.loans.length === 1 ? 'loan' : 'loans'} against it` : 'Owned outright'" />
                <StatTile label="Equity" :value="money(flotilla.equity)" />
                <StatTile
                    label="Monthly cash flow" :value="moneySigned(monthlyCashflow)"
                    :hint="flotilla.cash_yield !== null && (flows.length || flotilla.loans.length) ? `After loan payments · ${percent(flotilla.cash_yield)} cash yield a year` : 'Income less costs and loan payments'"
                    :tone="monthlyCashflow >= 0 ? 'good' : 'bad'"
                />
            </div>

            <p v-if="flotilla.notes" class="max-w-3xl whitespace-pre-line rounded-xl bg-fin-cream-100 px-4 py-3 text-sm text-fin-charcoal">{{ flotilla.notes }}</p>

            <Card title="What it is" subtitle="The property and the loans secured against it. Each is a holding of its own in your fleet." flush>
                <template #actions>
                    <button v-if="!flotilla.asset" type="button" class="fin-btn fin-btn-quiet" @click="holdingForm = { side: 'asset' }"><IconPlus :size="16" /> Property</button>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="holdingForm = { side: 'liability' }"><IconPlus :size="16" /> Loan</button>
                </template>

                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                            <th class="px-5 py-2 font-medium">Holding</th>
                            <th class="px-3 py-2 text-right font-medium">Rate</th>
                            <th class="px-3 py-2 text-right font-medium">Monthly</th>
                            <th class="px-3 py-2 text-right font-medium">Value / owed</th>
                            <th class="py-2 pr-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="holding in [flotilla.asset, ...flotilla.loans].filter(Boolean)" :key="holding.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                            <td class="px-5 py-3">
                                <Link :href="`/finance/fleet/${holding.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ holding.name }}</Link>
                                <span class="block text-xs text-fin-grey-500">
                                    {{ holding.type_label }}<template v-if="holding.institution"> · {{ holding.institution }}</template>
                                    <template v-if="holding.credit_limit !== null"> · {{ money(holding.available_credit) }} available</template>
                                </span>
                            </td>
                            <td class="px-3 py-3 text-right text-fin-grey-600">{{ percent(holding.expected_rate) }}</td>
                            <td class="px-3 py-3 text-right text-fin-grey-600">
                                {{ holding.payment ? moneyExact(holding.payment) : '—' }}
                                <span v-if="holding.escrow" class="block text-xs text-fin-grey-500">{{ moneyExact(holding.contribution) }} + {{ moneyExact(holding.escrow) }} escrow</span>
                            </td>
                            <td class="px-3 py-3 text-right font-medium" :class="holding.side === 'asset' ? 'text-fin-black' : 'text-fin-red-600'">{{ money(holding.value) }}</td>
                            <td class="whitespace-nowrap py-3 pr-3 text-right">
                                <button v-if="holding.has_escrow" type="button" class="fin-icon-btn" :aria-label="`Escrow history of ${holding.name}`" title="Escrow history" @click="escrowLoan = holding"><IconHistory :size="16" /></button>
                                <button v-if="holding.side === 'liability'" type="button" class="fin-icon-btn" :aria-label="`Refinance ${holding.name}`" title="Record a refinance" @click="refinance(holding)"><IconRefresh :size="16" /></button>
                                <button type="button" class="fin-icon-btn" :aria-label="`Edit ${holding.name}`" @click="holdingForm = { holding }"><IconPencil :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </Card>

            <Card v-if="refinances.length" title="Refinances" subtitle="Each loan's history of terms. The payment, the rental interest deduction and the Glance pages follow it month by month." flush>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                            <th class="px-5 py-2 font-medium">Closed</th>
                            <th class="px-3 py-2 font-medium">Terms</th>
                            <th class="px-3 py-2 text-right font-medium">Paid off → new loan</th>
                            <th class="px-3 py-2 text-right font-medium">Cash out</th>
                            <th class="py-2 pr-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="entry in refinances" :key="entry.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                            <td class="px-5 py-3">
                                <span class="font-medium text-fin-black">{{ asDate(entry.closed_on, { month: 'short', day: 'numeric', year: 'numeric' }) }}</span>
                                <span class="block text-xs text-fin-grey-500">{{ entry.loan_name }} · first payment {{ asDate(entry.first_payment_on, { month: 'short', year: 'numeric' }) }}</span>
                            </td>
                            <td class="px-3 py-3 text-fin-grey-600">
                                {{ percent(entry.old_rate) }} → {{ percent(entry.new_rate) }}
                                <span class="block text-xs text-fin-grey-500">{{ moneyExact(entry.old_payment) }} → {{ moneyExact(entry.new_payment) }} a month<template v-if="entry.new_escrow">, plus {{ moneyExact(entry.new_escrow) }} escrow</template></span>
                            </td>
                            <td class="px-3 py-3 text-right text-fin-grey-600">{{ money(entry.payoff_amount) }} → {{ money(entry.new_amount) }}</td>
                            <td class="px-3 py-3 text-right">
                                <template v-if="entry.cash_out > 0">
                                    <span class="font-medium text-fin-black">{{ money(entry.cash_out) }}</span>
                                    <span class="block text-xs text-fin-grey-500">{{ entry.cash_out_rental_percent }}% to the property<template v-if="entry.account_name"> · into {{ entry.account_name }}</template></span>
                                </template>
                                <span v-else class="text-fin-grey-400">—</span>
                            </td>
                            <td class="py-3 pr-3 text-right">
                                <button type="button" class="fin-icon-btn" :aria-label="`Edit the refinance of ${entry.closed_on}`" @click="editRefinance(entry)"><IconPencil :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </Card>

            <div class="grid items-start gap-5 xl:grid-cols-2">
                <Card title="Income it produces" :subtitle="`${money(flotilla.monthly_income)} a month`" flush>
                    <template #actions>
                        <button v-if="flotilla.asset" type="button" class="fin-btn fin-btn-quiet" @click="addFlow('income')"><IconPlus :size="16" /> Income</button>
                    </template>

                    <p v-if="!income.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None. Rent, mostly.</p>
                    <FlowTable v-else :flows="income" :show-holding="false" @edit="editFlow" />
                </Card>

                <Card title="What it costs" :subtitle="`${money(flotilla.monthly_expenses)} a month, and ${money(flotilla.loan_payments)} in loan payments${flotilla.escrow ? `, ${money(flotilla.escrow)} of it escrow` : ''}`" flush>
                    <template #actions>
                        <button v-if="flotilla.asset" type="button" class="fin-btn fin-btn-quiet" @click="addFlow('expense')"><IconPlus :size="16" /> Expense</button>
                    </template>

                    <p v-if="!expenses.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None. Upkeep, management fees, and any insurance or property tax not paid through escrow.</p>
                    <FlowTable v-else :flows="expenses" :show-holding="false" @edit="editFlow" />
                </Card>
            </div>
        </div>

        <FlotillaForm :open="editing" :flotilla="flotilla" @close="editing = false" />
        <RefinanceForm :open="refinanceForm.open" :loan="refinanceForm.loan" :refinance="refinanceForm.refinance" :accounts="accounts" @close="refinanceForm.open = false" />
        <EscrowForm :open="escrowLoan !== null" :loan="escrowLoan" @close="escrowLoan = null" />
        <HoldingForm :open="holdingForm !== null" :holding="holdingForm?.holding ?? null" :side="holdingForm?.side ?? 'liability'" :flotilla="asFlotilla" @close="holdingForm = null" />

        <!-- New income and costs hang off the property. -->
        <FlowForm
            :open="flowForm.open" :flow="flowForm.flow" :direction="flowForm.direction" :holding-id="flotilla.asset?.id ?? null"
            @close="flowForm.open = false"
        />

        <FinDialog ref="removeDialog" :open="removing" :title="`Remove ${flotilla.name}?`" @close="removing = false">
            <p class="text-sm text-fin-charcoal">What should happen to what is in it — the property, {{ flotilla.loans.length ? 'its loans, ' : '' }}and the income and expenses hung off them?</p>

            <div class="mt-5 flex flex-col gap-2">
                <button type="button" class="fin-btn fin-btn-quiet justify-start text-left" @click="remove('ungroup')">
                    <span><span class="block font-medium">Ungroup: keep everything</span><span class="block text-xs text-fin-grey-500">They go back to your assets, liabilities and cashflow as they are.</span></span>
                </button>
                <button type="button" class="fin-btn fin-btn-danger justify-start text-left" @click="remove('delete')">
                    <span><span class="block font-medium">Delete everything</span><span class="block text-xs opacity-80">The property, its loans, and their income and expenses are removed.</span></span>
                </button>
            </div>

            <div class="mt-5 flex justify-end">
                <button type="button" class="fin-btn fin-btn-quiet" @click="removeDialog?.close()">Cancel</button>
            </div>
        </FinDialog>
    </FinShell>
</template>
