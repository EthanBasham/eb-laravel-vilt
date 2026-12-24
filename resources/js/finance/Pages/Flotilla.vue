<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { IconArrowLeft, IconChartLine, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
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
import LoanRecordForm from '../Components/LoanRecordForm.vue';
import SummaryFigures from '../Components/SummaryFigures.vue';
import { asDate, money, moneyExact, moneySigned, percent, signTone } from '../lib/format';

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

const editing = ref(false);
// The holding being edited, or `{ side }` for a new one, or null.
const holdingForm = ref(null);

const flowForm = ref({ open: false, flow: null, direction: 'income' });
const addFlow = (direction) => { flowForm.value = { open: true, flow: null, direction }; };
const editFlow = (flow) => { flowForm.value = { open: true, flow, direction: flow.direction }; };

const income = computed(() => props.flows.filter((flow) => flow.direction === 'income'));
const expenses = computed(() => props.flows.filter((flow) => flow.direction === 'expense'));

// What the equity earns a year, and what each part of that comes to.
const equityReturn = computed(() => {
    const earned = props.flotilla.return_on_equity;

    if (!earned) {
        return '';
    }

    const signed = (value) => `${value < 0 ? '−' : '+'} ${percent(Math.abs(value), 1)}`;

    return `Earning ${percent(earned.total, 1)} a year: ${percent(earned.appreciation, 1)} appreciation ${signed(earned.principal)} principal ${signed(earned.cash_flow)} cash flow${props.flotilla.vacancy_rate ? ' after vacancy' : ''}`;
});

const figures = computed(() => [
    { label: 'Value', value: money(props.flotilla.value), hint: props.flotilla.asset ? `Growing ${percent(props.flotilla.asset.expected_rate)} a year` : 'No property recorded' },
    { label: 'Owed', value: money(props.flotilla.owed), hint: props.flotilla.loans.length ? `${props.flotilla.loans.length} ${props.flotilla.loans.length === 1 ? 'loan' : 'loans'} against it` : 'Owned outright' },
    { label: 'Equity', value: money(props.flotilla.equity), hint: equityReturn.value },
    {
        label: 'Monthly cash flow', value: moneySigned(props.flotilla.cash_flow), tone: signTone(props.flotilla.cash_flow),
        hint: props.flotilla.cash_yield !== null && (props.flows.length || props.flotilla.loans.length) ? `After loan payments, ${percent(props.flotilla.cash_yield)} cash yield a year` : 'Income less costs and loan payments',
    },
]);

// How it was bought, as far as it is recorded: the Real Estate Projector reads it.
const isRealEstate = computed(() => props.flotilla.kind === 'real_estate');
const purchase = computed(() => [
    { label: 'Bought for', value: props.flotilla.purchase_price === null ? null : money(props.flotilla.purchase_price), hint: props.flotilla.purchased_on ? asDate(props.flotilla.purchased_on) : null },
    { label: 'Cash put in', value: props.flotilla.cash_invested === null ? null : money(props.flotilla.cash_invested), hint: 'Down payment, closing costs, improvements' },
    { label: 'Land', value: props.flotilla.land_percent === null ? null : percent(props.flotilla.land_percent, 1), hint: 'of the price, never depreciated' },
    { label: 'First rented', value: props.flotilla.placed_in_service_on ? asDate(props.flotilla.placed_in_service_on) : null, hint: 'Depreciation starts' },
    { label: 'Vacancy', value: props.flotilla.vacancy_rate === null ? null : percent(props.flotilla.vacancy_rate, 1), hint: 'of rent' },
].filter((item) => item.value !== null));

const loanById = (id) => props.flotilla.loans.find((loan) => loan.id === id);

// The loan being refinanced, or the one of its records being edited.
const recordForm = ref({ open: false, loan: null, record: null });
const refinance = (loan) => { recordForm.value = { open: true, loan, record: null }; };
const editRecord = (entry) => { recordForm.value = { open: true, loan: loanById(entry.holding_id), record: entry }; };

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
            <Link v-if="isRealEstate" :href="`/finance/projectors/real-estate?flotilla=${flotilla.id}`" class="fin-btn fin-btn-quiet"><IconChartLine :size="16" /> Project it</Link>
            <button type="button" class="fin-btn fin-btn-quiet" @click="editing = true"><IconPencil :size="16" /> Edit</button>
            <button type="button" class="fin-btn fin-btn-danger" @click="removing = true"><IconTrash :size="16" /> Remove</button>
        </template>

        <div class="flex flex-col gap-5">
            <Card>
                <SummaryFigures :figures="figures" />

                <!-- The property is a holding of its own in the fleet. -->
                <div class="mt-5 flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-fin-grey-100 pt-4 text-sm text-fin-grey-600">
                    <template v-if="flotilla.asset">
                        <span>
                            The property:
                            <Link :href="`/finance/fleet/${flotilla.asset.id}`" class="font-medium text-fin-green-600 hover:underline">{{ flotilla.asset.name }}</Link><template v-if="flotilla.asset.institution">, {{ flotilla.asset.institution }}</template><template v-if="flotilla.asset.contribution">, with {{ moneyExact(flotilla.asset.contribution) }} added a month</template>
                        </span>
                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${flotilla.asset.name}`" @click="holdingForm = { holding: flotilla.asset }"><IconPencil :size="16" /></button>
                    </template>
                    <template v-else>
                        <span>No property recorded.</span>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="holdingForm = { side: 'asset' }"><IconPlus :size="16" /> Property</button>
                    </template>
                </div>
            </Card>

            <p v-if="flotilla.notes" class="max-w-3xl whitespace-pre-line rounded-xl bg-fin-cream-100 px-4 py-3 text-sm text-fin-charcoal">{{ flotilla.notes }}</p>

            <Card v-if="isRealEstate" title="How it was bought" subtitle="What its returns are measured against, and what depreciation is figured on." flush>
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="editing = true"><IconPencil :size="16" /> {{ purchase.length ? 'Edit' : 'Add' }}</button>
                </template>

                <p v-if="!purchase.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
                    Not recorded. Add the price and the cash put in, and the Real Estate Projector can show depreciation and the return on your cash.
                </p>
                <dl v-else class="grid gap-x-6 gap-y-4 border-t border-fin-grey-200 px-5 py-4 sm:grid-cols-3 xl:grid-cols-5">
                    <div v-for="item in purchase" :key="item.label">
                        <dt class="text-xs text-fin-grey-500">{{ item.label }}</dt>
                        <dd class="mt-0.5 font-medium text-fin-black">{{ item.value }}</dd>
                        <dd v-if="item.hint" class="text-xs text-fin-grey-500">{{ item.hint }}</dd>
                    </div>
                </dl>
            </Card>

            <LoanHistory
                :history="history" :loans="flotilla.loans"
                @edit-loan="(id) => holdingForm = { holding: loanById(id) }" @refinance="(id) => refinance(loanById(id))"
                @edit-record="editRecord" @edit-escrow="(id) => escrowLoan = loanById(id)"
            >
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="holdingForm = { side: 'liability' }"><IconPlus :size="16" /> Loan</button>
                </template>
            </LoanHistory>

            <div class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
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
        <LoanRecordForm :open="recordForm.open" :loan="recordForm.loan" :record="recordForm.record" @close="recordForm.open = false" />
        <EscrowForm :open="escrowLoan !== null" :loan="escrowLoan" @close="escrowLoan = null" />
        <HoldingForm :open="holdingForm !== null" :holding="holdingForm?.holding ?? null" :side="holdingForm?.side ?? 'liability'" :flotilla="asFlotilla" @close="holdingForm = null" />

        <!-- New income and costs hang off the property. -->
        <FlowForm
            :open="flowForm.open" :flow="flowForm.flow" :direction="flowForm.direction" :holding-id="flotilla.asset?.id ?? null"
            :value-of="flotilla.asset ? { name: flotilla.asset.name, value: flotilla.asset.value, rate: flotilla.asset.expected_rate } : null"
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
