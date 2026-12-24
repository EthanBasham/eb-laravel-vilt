<script setup>
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { IconArrowLeft, IconHistory, IconPencil, IconPlus, IconRefresh, IconTrash } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import BalanceHistoryCard from '../Components/BalanceHistoryCard.vue';
import Card from '../Components/Card.vue';
import CardPanel from '../Components/CardPanel.vue';
import CardSummary from '../Components/CardSummary.vue';
import EscrowForm from '../Components/EscrowForm.vue';
import Field from '../Components/Field.vue';
import FinDialog from '../Components/FinDialog.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import FlowTable from '../Components/FlowTable.vue';
import HoldingForm from '../Components/HoldingForm.vue';
import HoldingSummary from '../Components/HoldingSummary.vue';
import LoanHistory from '../Components/LoanHistory.vue';
import LoanPaymentsCard from '../Components/LoanPaymentsCard.vue';
import LoanRecordForm from '../Components/LoanRecordForm.vue';
import MoneyList from '../Components/MoneyList.vue';
import { money, percent } from '../lib/format';

const props = defineProps({
    holding: Object,
    parent: Object,
    // The flotilla it sails in, as { id, name, kind }, if any.
    flotilla: Object,
    children: Array,
    positions: Array,
    flows: Array,
    // A loan back to its closing, newest first.
    history: Array,
    // Its balance at each balance update, by month, newest first.
    balance_history: Array,
    // How far its balance has moved this year, as { amount, since }.
    change: { type: Object, default: null },
    secured_by: Object,
    secured_debts: Array,
    // A credit card's rewards, charges and statements (CardBoard); null otherwise.
    card: { type: Object, default: null },
    // What a cash account takes in and pays out (CashAccountBoard), a loan's
    // payments and progress (LoanBoard), and what goes into a retirement
    // account against its limit (ContributionBoard); null on anything else.
    cash: { type: Object, default: null },
    loan: { type: Object, default: null },
    contributions: { type: Object, default: null },
    // The paycheck lines paid into it, which set its contribution.
    payroll: Array,
    summary: Object,
    assets: Array,
});

const isAsset = computed(() => props.holding.side === 'asset');
const classes = computed(() => usePage().props.lists.position_classes);

const types = computed(() => usePage().props.lists.holding_types);

// A compound type is one config gives a `holds` list — retirement accounts,
// today. It can hold other accounts; an account already inside one cannot.
const canHoldAccounts = computed(() => !props.parent && (types.value[props.holding.type]?.holds?.length ?? 0) > 0);
const isCompound = computed(() => props.children.length > 0);
const addingChild = ref(false);

/*
 * Positions are for accounts that hold investments directly. A house or a car
 * has none to itemise, and an account that holds other accounts is itemised
 * by them instead — so the card is offered to neither, unless positions are
 * already there to be seen.
 */
const takesPositions = computed(() => props.positions.length > 0
    || (!isCompound.value && (types.value[props.holding.type]?.investable || Boolean(props.parent))));

const cardSummary = ref(null);
const editing = ref(false);
const editingEscrow = ref(false);
// The loan record form: `record` is the one being edited, or null to record a refinance.
const recordForm = ref({ open: false, record: null });

// The flow form: `flowForm.flow` is the one being edited, or null with
// `direction` set when adding.
const flowForm = ref({ open: false, flow: null, direction: 'income' });
const addFlow = (direction) => { flowForm.value = { open: true, flow: null, direction }; };
const editFlow = (flow) => { flowForm.value = { open: true, flow, direction: flow.direction }; };

// The position form lives here rather than in a component of its own: this
// is the only page positions are edited on.
const positionDialog = ref(null);
const positionOpen = ref(false);
const position = ref(null);
const positionForm = useForm({ name: '', symbol: '', asset_class: 'index_fund', value: 0, expected_return: 7, expense_ratio: 0 });

const openPosition = (existing = null) => {
    position.value = existing;
    positionOpen.value = true;
};

watch(positionOpen, (open) => {
    if (!open) return;

    positionForm.clearErrors();

    if (position.value) {
        Object.keys(positionForm.data()).forEach((key) => {
            positionForm[key] = position.value[key] ?? '';
        });

        return;
    }

    positionForm.reset();
    positionForm.expected_return = classes.value[positionForm.asset_class].return;
});

const onClassChange = () => {
    if (!position.value) {
        positionForm.expected_return = classes.value[positionForm.asset_class].return;
    }
};

const savePosition = () => {
    const options = { preserveScroll: true, onSuccess: () => positionDialog.value?.close() };

    if (position.value) {
        positionForm.patch(`/finance/positions/${position.value.id}`, options);
    } else {
        positionForm.post(`/finance/fleet/${props.holding.id}/positions`, options);
    }
};

const removePosition = (existing) => {
    if (window.confirm(`Remove ${existing.name}?`)) {
        router.delete(`/finance/positions/${existing.id}`, { preserveScroll: true });
    }
};

const removeHolding = () => {
    if (window.confirm(`Remove ${props.holding.name}? Everything inside it — accounts, positions, income and expenses — goes with it.`)) {
        router.delete(`/finance/fleet/${props.holding.id}`);
    }
};

const income = computed(() => props.flows.filter((flow) => flow.direction === 'income'));
const expenses = computed(() => props.flows.filter((flow) => flow.direction === 'expense'));

/*
 * What this kind of account could have and doesn't yet: a button each at the
 * foot of the page, rather than an empty section. A cash account adds its
 * money in and out from those lists.
 */
const unused = computed(() => [
    { label: 'Account inside', isOffered: canHoldAccounts.value && !isCompound.value, add: () => { addingChild.value = true; } },
    { label: 'Position', isOffered: isAsset.value && takesPositions.value && !props.positions.length, add: () => openPosition() },
    { label: 'Income', isOffered: !props.card && !props.cash && !income.value.length, add: () => addFlow('income') },
    { label: 'Expense', isOffered: !props.card && !props.cash && !expenses.value.length, add: () => addFlow('expense') },
].filter(({ isOffered }) => isOffered));
</script>

<template>
    <FinShell :title="holding.name" :subtitle="[holding.type_label, holding.institution].filter(Boolean).join(' · ')">
        <template #actions>
            <Link v-if="parent" :href="`/finance/fleet/${parent.id}`" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> {{ parent.name }}</Link>
            <Link v-else-if="flotilla" :href="`/finance/flotillas/${flotilla.id}`" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> {{ flotilla.name }}</Link>
            <Link v-else href="/finance/fleet" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Fleet</Link>
            <button v-if="holding.has_loan_records" type="button" class="fin-btn fin-btn-quiet" @click="recordForm = { open: true, record: null }"><IconRefresh :size="16" /> Refinance</button>
            <button v-if="holding.has_escrow" type="button" class="fin-btn fin-btn-quiet" @click="editingEscrow = true"><IconHistory :size="16" /> Escrow history</button>
            <button v-if="card" type="button" class="fin-btn fin-btn-quiet" @click="cardSummary.addOffer()"><IconPlus :size="16" /> Offer</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="editing = true"><IconPencil :size="16" /> Edit</button>
            <button type="button" class="fin-btn fin-btn-danger" @click="removeHolding"><IconTrash :size="16" /> Remove</button>
        </template>

        <div class="flex flex-col gap-5">
            <CardSummary v-if="card" ref="cardSummary" :holding="holding" :card="card" @edit-flow="editFlow" />
            <HoldingSummary
                v-else :key="holding.id" :holding="holding" :parent="parent" :flotilla="flotilla" :children-count="children.length" :payroll="payroll"
                :secured-by="secured_by" :secured-debts="secured_debts" :summary="summary" :has-flows="flows.length > 0" :change="change"
                :cash="cash" :loan="loan" :contributions="contributions" :balance-history="balance_history" @edit="editing = true"
            />

            <p v-if="holding.notes" class="max-w-3xl whitespace-pre-line rounded-xl bg-fin-cream-100 px-4 py-3 text-sm text-fin-charcoal">{{ holding.notes }}</p>

            <Card
                v-if="isCompound" title="Accounts inside" flush
                subtitle="The accounts it is made of. It is worth their sum."
            >
                <template #actions>
                    <button v-if="canHoldAccounts" type="button" class="fin-btn fin-btn-quiet" @click="addingChild = true"><IconPlus :size="16" /> Account</button>
                </template>

                <div class="relative overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Account</th>
                                <th class="px-3 py-2.5 text-right font-medium">Growth</th>
                                <th class="px-3 py-2.5 text-right font-medium">Adding</th>
                                <th class="px-5 py-2.5 text-right font-medium">Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="child in children" :key="child.id" class="border-b border-fin-grey-100 last:border-0 hover:bg-fin-cream-50">
                                <td class="px-5 py-3">
                                    <Link :href="`/finance/fleet/${child.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ child.name }}</Link>
                                    <span class="block text-xs text-fin-grey-500">
                                        {{ child.type_label }}<template v-if="child.institution"> · {{ child.institution }}</template>
                                        <template v-if="child.positions_count"> · {{ child.positions_count }} positions</template>
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ percent(child.expected_rate) }}</td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ child.contribution ? money(child.contribution) : '—' }}</td>
                                <td class="px-5 py-3 text-right font-medium text-fin-black">{{ money(child.value) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <Card v-if="isAsset && positions.length" title="Positions" subtitle="What the account holds. Its value and growth are worked out from them." flush>
                <template #actions>
                    <button type="button" class="fin-btn fin-btn-quiet" @click="openPosition()"><IconPlus :size="16" /> Position</button>
                </template>

                <div class="relative overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Position</th>
                                <th class="px-3 py-2.5 font-medium">Class</th>
                                <th class="px-3 py-2.5 text-right font-medium">Return</th>
                                <th class="px-3 py-2.5 text-right font-medium">Fee</th>
                                <th class="px-3 py-2.5 text-right font-medium">Value</th>
                                <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in positions" :key="row.id" class="border-b border-fin-grey-100 last:border-0">
                                <td class="px-5 py-3">
                                    <span class="font-medium text-fin-black">{{ row.name }}</span>
                                    <span v-if="row.symbol" class="ml-2 rounded bg-fin-grey-100 px-1.5 py-0.5 text-[11px] font-medium text-fin-grey-600">{{ row.symbol }}</span>
                                </td>
                                <td class="px-3 py-3 text-fin-grey-600">{{ row.asset_class_label }}</td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ percent(row.expected_return) }}</td>
                                <td class="px-3 py-3 text-right text-fin-grey-600">{{ percent(row.expense_ratio) }}</td>
                                <td class="px-3 py-3 text-right font-medium text-fin-black">{{ money(row.value) }}</td>
                                <td class="whitespace-nowrap px-5 py-3 text-right">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${row.name}`" @click="openPosition(row)"><IconPencil :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove ${row.name}`" @click="removePosition(row)"><IconTrash :size="16" /></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <CardPanel v-if="card" :holding="holding" :card="card" @edit-flow="editFlow" />

            <div v-if="cash" class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
                <MoneyList
                    title="Money out" :subtitle="`${money(cash.monthly_out)} a month leaves this account.`" :rows="cash.out" add-label="Expense"
                    empty="Nothing is paid from here yet. Choose this account under &quot;Paid from&quot; on an expense, a loan or a card." @add="addFlow('expense')"
                />
                <MoneyList
                    title="Money in" :subtitle="`${money(cash.monthly_in)} a month is paid into it.`" :rows="cash.in" add-label="Income"
                    empty="Nothing is paid into it yet. Choose this account under &quot;Paid into&quot; on an income." @add="addFlow('income')"
                />
            </div>

            <div v-if="loan?.payments" class="grid grid-cols-1 items-start gap-5 xl:grid-cols-2">
                <LoanPaymentsCard :payments="loan.payments" />
                <BalanceHistoryCard :key="holding.id" :months="balance_history" is-owed />
            </div>

            <LoanHistory v-if="history.length" :history="history" @edit-record="(entry) => recordForm = { open: true, record: entry }" @edit-escrow="editingEscrow = true" />

            <!-- An income on a card still shows, though none can be added there, so nothing is counted unseen. -->
            <div v-if="income.length || (expenses.length && !card)" class="grid grid-cols-1 items-start gap-5" :class="income.length && expenses.length && !card ? 'xl:grid-cols-2' : ''">
                <Card v-if="income.length" title="Income it produces" :subtitle="`${money(summary.monthly_income)} a month`" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="addFlow('income')"><IconPlus :size="16" /> Income</button>
                    </template>

                    <FlowTable :flows="income" :show-holding="false" @edit="editFlow" />
                </Card>

                <Card v-if="expenses.length && !card" title="What it costs" :subtitle="`${money(summary.monthly_expenses)} a month`" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="addFlow('expense')"><IconPlus :size="16" /> Expense</button>
                    </template>

                    <FlowTable :flows="expenses" :show-holding="false" @edit="editFlow" />
                </Card>
            </div>

            <BalanceHistoryCard v-if="!loan?.payments" :key="holding.id" :months="balance_history" :is-owed="!isAsset" />

            <div v-if="unused.length" class="flex flex-wrap items-center gap-2 text-xs text-fin-grey-500">
                <span>Not used here yet:</span>
                <button v-for="section in unused" :key="section.label" type="button" class="fin-btn fin-btn-quiet" @click="section.add"><IconPlus :size="16" /> {{ section.label }}</button>
            </div>
        </div>

        <LoanRecordForm v-if="holding.has_loan_records" :open="recordForm.open" :loan="holding" :record="recordForm.record" @close="recordForm.open = false" />
        <EscrowForm :open="editingEscrow" :loan="holding" @close="editingEscrow = false" />
        <HoldingForm :open="editing" :holding="holding" :assets="assets" :parent="parent" :flotilla="flotilla" @close="editing = false" />
        <HoldingForm :open="addingChild" :parent="holding" @close="addingChild = false" />

        <FlowForm
            :open="flowForm.open" :flow="flowForm.flow" :direction="flowForm.direction"
            :holding-id="cash ? null : holding.id" :account-id="cash ? holding.id : null"
            :value-of="holding.type === 'real_estate' ? { name: holding.name, value: holding.value, rate: holding.expected_rate } : null"
            @close="flowForm.open = false"
        />

        <FinDialog ref="positionDialog" :open="positionOpen" :title="position ? `Edit ${position.name}` : 'Add a position'" @close="positionOpen = false">
            <form class="flex flex-col gap-4" @submit.prevent="savePosition">
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field class="sm:col-span-2" label="Name" :error="positionForm.errors.name">
                        <input v-model="positionForm.name" type="text" required maxlength="80" placeholder="e.g. Total Market ETF">
                    </Field>
                    <Field label="Symbol" hint="Optional" :error="positionForm.errors.symbol">
                        <input v-model="positionForm.symbol" type="text" maxlength="12">
                    </Field>
                </div>

                <Field label="Asset class" :error="positionForm.errors.asset_class">
                    <select v-model="positionForm.asset_class" @change="onClassChange">
                        <option v-for="(assetClass, key) in classes" :key="key" :value="key">{{ assetClass.label }}</option>
                    </select>
                </Field>

                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="Value" prefix="$" :error="positionForm.errors.value">
                        <input v-model.number="positionForm.value" type="number" min="0" step="0.01" required>
                    </Field>
                    <Field label="Expected return" suffix="% / yr" :error="positionForm.errors.expected_return">
                        <input v-model.number="positionForm.expected_return" type="number" step="0.01" required>
                    </Field>
                    <Field label="Expense ratio" suffix="% / yr" :error="positionForm.errors.expense_ratio">
                        <input v-model.number="positionForm.expense_ratio" type="number" min="0" step="0.001" required>
                    </Field>
                </div>

                <div class="mt-2 flex justify-end gap-2">
                    <button type="button" class="fin-btn fin-btn-quiet" @click="positionDialog?.close()">Cancel</button>
                    <button type="submit" class="fin-btn fin-btn-primary" :disabled="positionForm.processing">{{ position ? 'Save changes' : 'Add position' }}</button>
                </div>
            </form>
        </FinDialog>
    </FinShell>
</template>
