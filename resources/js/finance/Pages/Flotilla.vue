<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { IconArrowLeft, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import EscrowForm from '../Components/EscrowForm.vue';
import FinDialog from '../Components/FinDialog.vue';
import FinShell from '../Components/FinShell.vue';
import FlotillaForm from '../Components/FlotillaForm.vue';
import FlowForm from '../Components/FlowForm.vue';
import FlowTable from '../Components/FlowTable.vue';
import HoldingForm from '../Components/HoldingForm.vue';
import LoanHistory from '../Components/LoanHistory.vue';
import RefinanceForm from '../Components/RefinanceForm.vue';
import StatTile from '../Components/StatTile.vue';
import { money, moneyExact, moneySigned, percent } from '../lib/format';

/**
 * One flotilla: its asset, the loans against it, and what it earns and
 * costs, under its one name.
 */
const props = defineProps({
    flotilla: Object,
    flows: Array,
    // Every holding in it, as { id, name }.
    holdings: Array,
    // Each of its loans back to its closing, newest first.
    history: Array,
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

const loanById = (id) => props.flotilla.loans.find((loan) => loan.id === id);

// The loan being refinanced, or the refinance being edited with its loan.
const refinanceForm = ref({ open: false, loan: null, refinance: null });
const refinance = (loan) => { refinanceForm.value = { open: true, loan, refinance: null }; };
const editRefinance = (entry) => { refinanceForm.value = { open: true, loan: loanById(entry.holding_id), refinance: entry }; };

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

            <Card title="What it is" subtitle="The property, a holding of its own in your fleet. What is borrowed against it is below." flush>
                <template v-if="!flotilla.asset" #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="holdingForm = { side: 'asset' }"><IconPlus :size="16" /> Property</button>
                </template>

                <p v-if="!flotilla.asset" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">No property recorded.</p>
                <div v-else class="flex flex-wrap items-center gap-x-6 gap-y-2 border-t border-fin-grey-200 px-5 py-4">
                    <div class="min-w-[14rem] flex-1">
                        <Link :href="`/finance/fleet/${flotilla.asset.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ flotilla.asset.name }}</Link>
                        <span class="block text-xs text-fin-grey-500">{{ [flotilla.asset.type_label, flotilla.asset.institution].filter(Boolean).join(' · ') }}</span>
                    </div>
                    <div class="text-right text-sm">
                        <span class="text-fin-charcoal">{{ percent(flotilla.asset.expected_rate) }}</span>
                        <span class="block text-xs text-fin-grey-500">growth a year</span>
                    </div>
                    <div v-if="flotilla.asset.contribution" class="text-right text-sm">
                        <span class="text-fin-charcoal">{{ moneyExact(flotilla.asset.contribution) }}</span>
                        <span class="block text-xs text-fin-grey-500">added a month</span>
                    </div>
                    <div class="text-right text-sm">
                        <span class="font-medium text-fin-black">{{ money(flotilla.asset.value) }}</span>
                        <span class="block text-xs text-fin-grey-500">value</span>
                    </div>
                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${flotilla.asset.name}`" @click="holdingForm = { holding: flotilla.asset }"><IconPencil :size="16" /></button>
                </div>
            </Card>

            <LoanHistory
                :history="history" :loans="flotilla.loans"
                @edit-loan="(id) => holdingForm = { holding: loanById(id) }" @refinance="(id) => refinance(loanById(id))"
                @edit-refinance="editRefinance" @edit-escrow="(id) => escrowLoan = loanById(id)"
            >
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="holdingForm = { side: 'liability' }"><IconPlus :size="16" /> Loan</button>
                </template>
            </LoanHistory>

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
        <RefinanceForm :open="refinanceForm.open" :loan="refinanceForm.loan" :refinance="refinanceForm.refinance" @close="refinanceForm.open = false" />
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
