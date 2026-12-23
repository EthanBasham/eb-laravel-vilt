<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowBackUp, IconArrowsExchange, IconArrowsSplit, IconCheck, IconEyeOff, IconLink, IconPlus, IconReceipt, IconScale } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import FinShell from '../Components/FinShell.vue';
import FlowPicker from '../Components/FlowPicker.vue';
import MakeExpenseDialog from '../Components/MakeExpenseDialog.vue';
import MatchDepositsDialog from '../Components/MatchDepositsDialog.vue';
import SplitChargeDialog from '../Components/SplitChargeDialog.vue';
import TransactionKindPicker from '../Components/TransactionKindPicker.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Bank transactions brought in through Plaid. Each arrives unreviewed with a
 * guess at what it was for, and already counts on At a Glance; approving it
 * makes it part of its expense's actual for the month it was charged.
 *
 * Each row up for review is one of a few kinds (TransactionKindPicker), each
 * with its own thing to fill in: an expense or income, the parts of a split,
 * the account a transfer went to, the expense a refund comes off, or who an
 * estimated tax payment was to (approving one records it on the Taxes page, or
 * links it to the one recorded there). Tax payments are rare, so that one has no
 * button: it is the last choice among the expenses. That is
 * kept on the row, starting from its guess, and nothing is saved by it: once
 * it has all it needs the row is ticked, and Approve sends every ticked row.
 * A guess that needs nothing more starts ticked.
 *
 * A pending charge can be placed but not approved: its amount can still
 * change, and the choice carries over when it posts.
 *
 * Every tab has a card for each account, named as the fleet names it, with its
 * transactions newest first, each row with its own guess. The two sides of a
 * transfer are one row, in the card of the account the money left, when both
 * accounts are connected. A row whose expense was changed offers to take the
 * same merchant's others with it.
 *
 * A charge is checked against what its bill was due. One its bill was due for
 * in another month says so on its row, and can be counted in that month. One
 * that came to something else says so only once reviewed, in Approved, where
 * the new price can be recorded. Bills with no charge at all are listed on top.
 *
 * A transfer names the account at its other end. One nobody can tell it for
 * asks which, and it is remembered for the merchant; money in that left
 * none of the user's accounts is a deposit, not a transfer. A loan's payment
 * is checked against what the loan was due, and listed on top when missing.
 *
 * Deposits are only checked: each set against an income shows whether it
 * brought in what the income was expected to put in the bank (its
 * take-home, for a paycheck). Confirming one records nothing. Deposits that
 * only add up together are matched to several incomes at once, then listed as
 * one; the page suggests a match when the totals agree to the cent.
 *
 * Amounts are Plaid's way round: positive is money out. They are shown the
 * other way, money in with a plus.
 */
const props = defineProps({
    tab: String,
    month: String,
    // The months with transactions, newest first: { value: 'Y-m', label }.
    months: Array,
    // How many are in each tab, whatever the month.
    counts: Object,
    // Approved ones the bank has since withdrawn.
    removed: Number,
    has_banks: Boolean,
    // The first day transactions are brought in from.
    review_from: String,
    transactions: Array,
    // What a transaction can be put against: { id, name, category_label }, and `is_essential` for an expense.
    expenses: Array,
    incomes: Array,
    // What a transfer can be to or from: { id, name }.
    accounts: Array,
    // Tax payments recorded with no charge yet, and who one can be to, by key.
    tax_payments: Array,
    jurisdictions: Object,
    // By day, what each income was due around then: { id, amount, payday? }, largest first.
    dues: Object,
    // Deposits that add up to several incomes: { ids, flow_ids, total }.
    suggestions: Array,
    // What bills were due, by expense: { is_exact, is_spaced, can_change, landings: [{ on, amount, charges }] }.
    bills: Object,
    // Bills and loan payments with no charge: { flow_id, holding_id, name, on, amount }; and how many are never looked for.
    missing: Array,
    skips: Number,
});

const tabs = [
    { key: 'review', label: 'To review' },
    { key: 'deposits', label: 'Deposits' },
    { key: 'approved', label: 'Approved' },
    { key: 'other', label: 'Transfers & ignored' },
];

const hrefOf = (tab, month = props.month) => `/finance/transactions?${new URLSearchParams({ tab, ...(month ? { month } : {}) })}`;
const pickMonth = (event) => router.get(hrefOf(props.tab, event.target.value || null), {}, { preserveScroll: true });

// What each row is to be, starting from its guess, and which are ticked. A
// draft keeps what was filled in for each kind, so that trying another kind
// loses nothing: { kind, flow_id, refund_id, end, lines, tax, isTouched }, `end`
// being the account at a transfer's other end: its id, 'none' for one not
// tracked, '' while not known.
const drafts = ref({});
const selected = ref([]);

// The recorded tax payment a charge looks to be: its amount, within days of it.
const daysApart = (a, b) => Math.abs(new Date(a) - new Date(b)) / 86400000;
const recordedFor = (transaction) => transaction.tax_payment ?? props.tax_payments.find((payment) => Math.abs(payment.amount - transaction.amount) < 0.005 && daysApart(payment.paid_on, transaction.on) <= 10);
// Who, which year and which installment a tax payment is for: as recorded, or
// the installment due nearest its day (the fourth is due the January after).
const taxOf = (transaction) => {
    const recorded = recordedFor(transaction);

    if (recorded) return { jurisdiction: recorded.jurisdiction, tax_year: recorded.tax_year, quarter: recorded.quarter };

    const year = Number(transaction.on.slice(0, 4));
    const installments = [year - 1, year].flatMap((taxYear) => [`${taxYear}-04-15`, `${taxYear}-06-15`, `${taxYear}-09-15`, `${taxYear + 1}-01-15`].map((due, index) => ({ due, tax_year: taxYear, quarter: index + 1 })));
    const nearest = installments.reduce((best, installment) => (daysApart(installment.due, transaction.on) < daysApart(best.due, transaction.on) ? installment : best));

    return { jurisdiction: '', tax_year: nearest.tax_year, quarter: nearest.quarter };
};
const isRecorded = (transaction) => {
    const recorded = recordedFor(transaction);
    const { tax } = drafts.value[transaction.id];

    return !!recorded && recorded.jurisdiction === tax.jurisdiction && recorded.tax_year === tax.tax_year && recorded.quarter === tax.quarter;
};
const quarters = { 1: 'Q1 (April)', 2: 'Q2 (June)', 3: 'Q3 (September)', 4: 'Q4 (January)' };
const taxYears = (transaction) => [...new Set([-1, 0, 1].map((by) => Number(transaction.on.slice(0, 4)) + by).concat(drafts.value[transaction.id].tax.tax_year))].sort();

const kindOf = (transaction) => {
    if (transaction.split) return 'split';
    if (transaction.guessed_as === 'transfer') return 'transfer';
    if (transaction.guessed_as === 'ignored') return 'ignore';
    if (transaction.guessed_as === 'tax_payment' && !transaction.is_pending) return 'tax_payment';

    return transaction.amount < 0 && transaction.guessed_as === 'expense' ? 'refund' : 'flow';
};
const draftOf = (transaction) => {
    const kind = kindOf(transaction);

    return {
        kind,
        flow_id: kind === 'refund' ? null : transaction.flow_id,
        refund_id: kind === 'refund' ? transaction.flow_id : null,
        end: transaction.counter_holding_id ?? (kind === 'transfer' && !transaction.needs_end ? 'none' : ''),
        lines: transaction.split ?? [],
        tax: taxOf(transaction),
        isTouched: false,
    };
};

// Whether a row has all its kind needs to be approved.
const isReady = (transaction) => {
    const draft = drafts.value[transaction.id];

    switch (draft.kind) {
        case 'flow': return !!draft.flow_id;
        case 'refund': return !!draft.refund_id;
        case 'split': return draft.lines.length > 1;
        case 'tax_payment': return !!draft.tax.jurisdiction;
        case 'transfer': return !!transaction.pair_id || draft.end !== '';
        default: return true;
    }
};
const change = (transaction, changes) => {
    Object.assign(drafts.value[transaction.id], changes, { isTouched: true });
    selected.value = [...selected.value.filter((id) => id !== transaction.id), ...(isReady(transaction) ? [transaction.id] : [])];
};

// What was filled in stays through anything else done on the page. A guess that
// needs nothing more is ticked when it first appears, so one the user unticks
// stays so; a pending one is not, as it can't be approved yet.
watch(() => props.transactions, (transactions) => {
    const wasReady = new Set(transactions.filter(({ id }) => drafts.value[id]).filter(isReady).map(({ id }) => id));
    const arrivals = new Set(transactions.map((transaction) => transaction.pair_id));

    drafts.value = Object.fromEntries(transactions.map((transaction) => {
        const draft = drafts.value[transaction.id];

        return [transaction.id, draft?.isTouched && transaction.status === 'unreviewed' ? draft : draftOf(transaction)];
    }));
    selected.value = transactions.filter((transaction) => {
        const { id, status, is_pending: isPending } = transaction;

        if (status !== 'unreviewed' || arrivals.has(id)) return false;

        return selected.value.includes(id) || (!isPending && !drafts.value[id].isTouched && !wasReady.has(id) && isReady(transaction));
    }).map(({ id }) => id);
}, { immediate: true });

const isReviewing = computed(() => ['review', 'deposits'].includes(props.tab));
// Still to decide about; a confirmed deposit can only be undone.
const isOpen = (transaction) => isReviewing.value && transaction.status === 'unreviewed';
const open = computed(() => rows.value.filter(isOpen));
const selectedIds = computed(() => selected.value.flatMap((id) => idsOf(byId.value.get(id))));
// Ticking a card's every row; the ticks on other cards stay.
const isAllSelected = (group) => group.rows.some(isOpen) && group.rows.filter(isOpen).every(({ id }) => selected.value.includes(id));
const selectAll = (group, on) => {
    const ids = group.rows.filter(isOpen).map(({ id }) => id);

    selected.value = [...selected.value.filter((id) => !ids.includes(id)), ...(on ? ids : [])];
};

// Deposits confirmed together are one row, where the first of them would be;
// so are charges split together, and the two sides of a transfer (the money out).
const rows = computed(() => {
    const seen = new Set();
    const arrivals = new Set(props.transactions.map((transaction) => transaction.pair_id));

    return props.transactions.filter(({ id, match }) => !arrivals.has(id) && (!match || (!seen.has(match.id) && seen.add(match.id))));
});
// The rows under the account each is on, by the account's name.
const accountGroups = computed(() => {
    const groups = new Map();

    rows.value.forEach((transaction) => {
        const group = groups.get(transaction.account_id) ?? { id: transaction.account_id, name: transaction.account, rows: [] };
        group.rows.push(transaction);
        groups.set(group.id, group);
    });

    return [...groups.values()].sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
});
const byId = computed(() => new Map(props.transactions.map((transaction) => [transaction.id, transaction])));
// A row's transactions: itself, and a transfer's other side.
const idsOf = (transaction) => (transaction.pair_id ? [transaction.id, transaction.pair_id] : [transaction.id]);

const busy = ref(false);
const problem = ref(null);
const visit = (method, url, data = {}, onSuccess = () => {}) => router.visit(url, {
    method,
    data,
    preserveScroll: true,
    preserveState: true,
    onSuccess,
    onError: (errors) => { problem.value = Object.values(errors)[0]; },
    onStart: () => { busy.value = true; problem.value = null; },
    onFinish: () => { busy.value = false; },
});
const send = (action, ids, flowId = null) => visit('post', '/finance/transactions/review', { action, ids, ...(flowId ? { flow_id: flowId } : {}) });
// What a row is sent as: a transfer seen from both accounts, or ignored, with its other side.
const decisionsFor = (transaction) => {
    const { kind, flow_id: flowId, refund_id: refundId, end, lines, tax } = drafts.value[transaction.id];
    const { id } = transaction;

    switch (kind) {
        case 'flow': return [{ id, as: 'flow', flow_id: flowId }];
        case 'tax_payment': return [{ id, as: 'tax_payment', ...tax }];
        case 'refund': return [{ id, as: 'refund', flow_id: refundId }];
        case 'split': return [{ id, as: 'split', lines }];
        case 'transfer': return transaction.pair_id ? idsOf(transaction).map((side) => ({ id: side, as: 'transfer' })) : [{ id, as: 'transfer', holding_id: end === 'none' ? null : end }];
        default: return idsOf(transaction).map((side) => ({ id: side, as: 'ignore' }));
    }
};
// Approves the ticked rows; one that still needs something picked waits.
const approveSelected = () => {
    const decided = ready.value.map(({ id }) => id);

    visit('post', '/finance/transactions/decide', { decisions: ready.value.flatMap(decisionsFor) }, () => {
        // A pending one is still here, with its choice now saved.
        decided.filter((id) => byId.value.has(id)).forEach((id) => { drafts.value[id] = draftOf(byId.value.get(id)); });
        selected.value = selected.value.filter((id) => !decided.includes(id));
    });
};

// The income or expense a row is against: as picked, while it is up for review.
const flowOf = (transaction) => {
    if (!isOpen(transaction)) return transaction.flow_id;

    return drafts.value[transaction.id].kind === 'flow' ? drafts.value[transaction.id].flow_id : null;
};

// What the bill a row is against was due: `isDifferent` when the charge came
// to something else (and is the month's only one for it), and `month` when it
// was due within days of the charge but in another month than it counts in.
const billOf = (transaction, flowId = flowOf(transaction)) => {
    const bill = props.bills[flowId];

    if (!bill || transaction.amount <= 0 || transaction.match) return null;

    const near = [...bill.landings].sort((a, b) => daysApart(a.on, transaction.on) - daysApart(b.on, transaction.on));
    const isElsewhere = bill.is_spaced && transaction.month === transaction.on.slice(0, 7) && near[0].on.slice(0, 7) !== transaction.month && near[0].charges === 0 && daysApart(near[0].on, transaction.on) <= 5;
    const inMonth = near.filter((landing) => landing.on.slice(0, 7) === transaction.month);
    const landing = inMonth[0];

    if (isElsewhere) return { ...near[0], month: near[0].on.slice(0, 7) };
    if (!landing) return null;

    const others = landing.charges - (transaction.flow_id === flowId ? 1 : 0);
    const more = Math.round((transaction.amount - landing.amount) * 100) / 100;

    return { ...landing, more, isDifferent: more !== 0 && others < inMonth.length, isExact: bill.is_exact, canChange: bill.can_change && !transaction.is_pending };
};
const recordPrice = (transaction) => visit('post', `/finance/transactions/${transaction.id}/price`, { flow_id: flowOf(transaction) });

// The months a charge can count in: offered near the turn of one, or once moved.
const monthName = (key) => asDate(`${key}-01`, { month: 'long' });
const monthsFor = (transaction) => {
    const [year, month, day] = transaction.on.split('-').map(Number);
    const isMoved = transaction.month !== transaction.on.slice(0, 7);

    if (transaction.amount <= 0 || !['review', 'approved'].includes(props.tab) || transaction.is_removed || transaction.pair_id || (isOpen(transaction) ? ['transfer', 'tax_payment', 'ignore'].includes(drafts.value[transaction.id].kind) : ['tax_payment', 'transfer', 'ignored'].includes(transaction.guessed_as)) || (!isMoved && day > 7 && day < 24)) return [];

    return [-1, 0, 1].map((by) => new Date(Date.UTC(year, month - 1 + by, 1)).toISOString().slice(0, 7));
};
const countIn = (transaction, month) => visit('put', `/finance/transactions/${transaction.id}/month`, { month });
const skipBill = (bill, month) => visit('post', '/finance/bill-skips', { ...(bill.holding_id ? { holding_id: bill.holding_id } : { flow_id: bill.flow_id }), month });

// A transfer's other end, asked for when its other side isn't here to say.
const isTransfer = (transaction) => (isOpen(transaction) ? drafts.value[transaction.id].kind === 'transfer' : transaction.status === 'transfer');
const endsFor = (transaction) => props.accounts.filter((account) => account.id !== transaction.holding_id);
const pickEnd = (transaction, value) => {
    const end = ['none', ''].includes(value) ? value : Number(value);

    if (isOpen(transaction)) {
        change(transaction, { end });
    } else {
        visit('post', '/finance/transactions/review', { action: 'transfer', ids: [transaction.id], holding_id: end === 'none' ? null : end });
    }
};

const changeTax = (transaction, changes) => change(transaction, { tax: { ...drafts.value[transaction.id].tax, ...changes } });

// The same merchant's other charges, guessed the same as this one was, to
// put against what was just picked for it.
const alike = (transaction) => {
    const draft = drafts.value[transaction.id];

    if (props.tab !== 'review' || !draft.isTouched || draft.kind !== 'flow' || !draft.flow_id || draft.flow_id === transaction.flow_id) return [];

    return open.value.filter((other) => other.id !== transaction.id && other.merchant_key === transaction.merchant_key && other.flow_id === transaction.flow_id && other.guessed_as === transaction.guessed_as && other.amount > 0 && !other.split && !other.is_pending && !drafts.value[other.id].isTouched);
};
const pickAlike = (transaction) => alike(transaction).forEach((other) => change(other, { kind: 'flow', flow_id: drafts.value[transaction.id].flow_id }));

// Splitting charges between expenses, and making one a new expense. Split
// opens its form, and the row becomes one when that is filled in.
const canSplit = (transaction) => transaction.amount > 0 && !transaction.is_pending;
const splitting = ref([]);
const splitRow = (transaction) => {
    const { flow_id: flowId, lines } = drafts.value[transaction.id];

    splitting.value = [{ ...transaction, flow_id: flowId, split: lines.length ? lines : null }];
};
const onSplit = (lines) => {
    if (lines) {
        change(byId.value.get(splitting.value[0].id), { kind: 'split', lines });
    } else {
        selected.value = [];
    }
};
const TAX_PAYMENT = { id: 'tax_payment', name: 'Estimated tax payment', category_label: 'Taxes' };
const choicesFor = (transaction) => {
    if (transaction.amount < 0) return props.incomes;

    return transaction.is_pending ? props.expenses : [...props.expenses, TAX_PAYMENT];
};
const pickFlow = (transaction, id) => change(transaction, id === TAX_PAYMENT.id ? { kind: 'tax_payment' } : { kind: 'flow', flow_id: id });
const pickKind = (transaction, kind) => {
    const draft = drafts.value[transaction.id];

    // Already the pressed one: a tax payment is picked among the expenses.
    if (kind === 'flow' && draft.kind === 'tax_payment') return;

    if (kind === 'split' && (draft.kind === 'split' || !draft.lines.length)) {
        splitRow(transaction);
    } else {
        change(transaction, { kind });
    }
};
const making = ref(null);
// Several charges paid together and split as one.
const canSplitChosen = computed(() => props.tab === 'review' && chosen.value.length > 1 && chosen.value.every(canSplit) && new Set(chosen.value.map((transaction) => transaction.month)).size === 1);
const expenseName = (id) => props.expenses.find((expense) => expense.id === id)?.name;
// Puts every ticked row against one expense.
const approveSelectedAs = (flowId) => { if (flowId) send('approve', selected.value, flowId); };

// Matching the ticked deposits by hand, and the suggested ones in one go.
const isMatching = ref(false);
const chosen = computed(() => props.transactions.filter((transaction) => selected.value.includes(transaction.id)));
const ready = computed(() => chosen.value.filter(isReady));
const canMatch = computed(() => props.tab === 'deposits' && chosen.value.every((transaction) => transaction.amount < 0 && !transaction.is_pending));
// What each income was due around the ticked deposits: the last one's day
// says, but an income paid several times a month is due each payday they cover.
const duesOfChosen = computed(() => {
    const days = [...new Set(chosen.value.map((transaction) => transaction.on))].sort();
    const paydays = new Map(days.flatMap((day) => props.dues[day] ?? []).filter((due) => due.payday).map((due) => [`${due.id}@${due.payday}`, due]));
    const totals = new Map();

    paydays.forEach(({ id, amount }) => totals.set(id, (totals.get(id) ?? 0) + amount));

    return [...(props.dues[days.at(-1)] ?? []).filter((due) => !due.payday), ...Array.from(totals, ([id, amount]) => ({ id, amount }))];
});
const incomeName = (id) => props.incomes.find((income) => income.id === id)?.name;
const payerOf = (suggestion) => props.transactions.find((transaction) => transaction.id === suggestion.ids[0])?.merchant;
const accept = ({ ids, flow_ids: flowIds }) => visit('post', '/finance/transactions/match', { ids, flow_ids: flowIds });

// A long name is cut short until it is pointed at, focused or tapped.
const LONGEST_NAME = 50;
const expanded = ref(null);
const shortName = ({ merchant }) => (merchant.length > LONGEST_NAME ? `${merchant.slice(0, LONGEST_NAME - 1).trimEnd()}…` : merchant);
const shortDate = (on) => asDate(on, { month: 'short', day: 'numeric' });
const partsOf = ({ match }) => match.transactions.map((part) => `${shortDate(part.on)} ${moneyExact(Math.abs(part.amount))}`).join(' + ');

// Why a row was guessed as it is, until it is changed. Not worth saying: the
// category Plaid gave it, that the amount or name matches what was picked, or
// that the user picked it.
const reasonFor = (transaction) => {
    const { kind, isTouched } = drafts.value[transaction.id];
    const reason = transaction.guess_reason;

    return isTouched || kind === 'tax_payment' || /^(Matches |Named like |Plaid:|Your choice$)/.test(reason ?? '') ? null : reason;
};
const amountOf = (transaction) => (transaction.amount < 0 ? `+${moneyExact(-transaction.amount)}` : moneyExact(transaction.amount));
const paymentLabel = (payment) => `${payment.quarter ? `Q${payment.quarter} ` : ''}${payment.tax_year} · ${payment.jurisdiction_label}`;
const statusLabel = (transaction) => (transaction.is_removed ? 'Withdrawn by the bank' : ({ transfer: 'Transfer', ignored: 'Ignored', tax_payment: 'Estimated tax payment' })[transaction.status] ?? (props.tab === 'deposits' ? 'Confirmed' : null));
</script>

<template>
    <FinShell title="Transactions" subtitle="What your banks report, guessed and counted as it comes in, made official as you approve it">
        <template #actions>
            <Link href="/finance/reconcile" class="fin-btn fin-btn-quiet"><IconScale :size="16" /> Reconcile</Link>
            <Link href="/finance/connections" class="fin-btn fin-btn-quiet">Bank connections</Link>
        </template>

        <div class="flex flex-col gap-4">
            <div v-if="!has_banks" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-8 text-center text-sm text-fin-grey-500">
                <IconReceipt :size="28" class="mx-auto mb-2 text-fin-grey-400" />
                No banks connected yet. <Link href="/finance/connections" class="font-medium text-fin-green-700 underline">Connect one</Link> and its transactions will appear here.
            </div>

            <p v-if="removed" class="rounded-2xl border border-fin-gold-300 bg-fin-gold-100 px-5 py-3 text-sm text-fin-charcoal">
                Your bank withdrew {{ removed }} approved {{ removed === 1 ? 'transaction' : 'transactions' }}; {{ removed === 1 ? 'it no longer counts' : 'they no longer count' }}. See Approved.
            </p>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <nav class="flex flex-wrap gap-1 rounded-xl bg-fin-cream-100 p-1" aria-label="Transactions">
                    <Link
                        v-for="item in tabs"
                        :key="item.key"
                        :href="hrefOf(item.key)"
                        preserve-scroll
                        class="rounded-lg px-3 py-1.5 text-sm font-medium"
                        :class="item.key === tab ? 'bg-fin-white text-fin-black shadow-sm' : 'text-fin-grey-600 hover:text-fin-black'"
                        :aria-current="item.key === tab ? 'page' : undefined"
                    >
                        {{ item.label }} <span class="ml-1 text-xs tabular-nums text-fin-grey-500">{{ counts[item.key] }}</span>
                    </Link>
                </nav>

                <div class="fin-field">
                    <select :value="month ?? ''" aria-label="Month" @change="pickMonth">
                        <option value="">Every month</option>
                        <option v-for="option in months" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                </div>
            </div>

            <div v-for="suggestion in suggestions" :key="suggestion.ids.join()" class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-fin-green-500 bg-fin-green-50 px-5 py-4 text-sm">
                <div class="min-w-0 flex-1">
                    <p class="font-medium text-fin-black">
                        {{ suggestion.ids.length === 1 ? 'This deposit is' : `These ${suggestion.ids.length} deposits come to` }} {{ moneyExact(suggestion.total) }}, exactly what {{ suggestion.flow_ids.length === 1 ? 'this income was' : `these ${suggestion.flow_ids.length} incomes were` }} due
                    </p>
                    <p class="mt-1 text-fin-charcoal">{{ suggestion.flow_ids.map(incomeName).join(', ') }}</p>
                    <p class="mt-0.5 truncate text-xs text-fin-grey-500">{{ payerOf(suggestion) }}</p>
                </div>
                <button type="button" class="fin-btn fin-btn-primary" :disabled="busy" @click="accept(suggestion)"><IconCheck :size="16" /> Confirm match</button>
            </div>

            <section v-if="missing.length" class="rounded-2xl border border-fin-gold-300 bg-fin-gold-100 px-5 py-4 text-sm" aria-label="Bills not seen">
                <p class="font-medium text-fin-black">{{ missing.length === 1 ? 'A bill was due with no charge for it' : `${missing.length} bills were due with no charge for them` }}</p>
                <ul class="mt-2 flex flex-col gap-2">
                    <li v-for="bill in missing" :key="`${bill.flow_id ?? `loan-${bill.holding_id}`}@${bill.on}`" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                        <span class="text-fin-charcoal"><Link :href="bill.holding_id ? `/finance/fleet/${bill.holding_id}` : `/finance/cashflow/expenses/${bill.flow_id}`" class="font-medium underline">{{ bill.name }}</Link>, {{ moneyExact(bill.amount) }} on {{ asDate(bill.on, { month: 'short', day: 'numeric' }) }}</span>
                        <span class="flex gap-4">
                            <button type="button" class="font-medium text-fin-green-700 underline" :disabled="busy" :aria-label="`${bill.name} was paid another way`" @click="skipBill(bill, bill.on.slice(0, 7))">Paid another way</button>
                            <button type="button" class="font-medium text-fin-green-700 underline" :disabled="busy" :aria-label="`Never look for ${bill.name}`" @click="skipBill(bill, null)">Never look for it</button>
                        </span>
                    </li>
                </ul>
            </section>

            <p v-if="problem" class="rounded-2xl border border-fin-red-600 bg-fin-white px-5 py-3 text-sm text-fin-red-600" role="alert">{{ problem }}</p>

            <div v-if="isReviewing && selected.length" class="sticky top-2 z-10 flex flex-wrap items-center gap-2 rounded-xl border border-fin-green-200 bg-fin-green-50 px-4 py-2 text-sm">
                <span class="font-medium text-fin-black">{{ selected.length }} selected</span>
                <span v-if="ready.length < selected.length" class="text-fin-grey-600">{{ selected.length - ready.length }} still {{ selected.length - ready.length === 1 ? 'needs' : 'need' }} something picked</span>
                <button type="button" class="fin-btn fin-btn-primary" :disabled="busy || !ready.length" @click="approveSelected"><IconCheck :size="16" /> Approve</button>
                <FlowPicker v-if="tab === 'review'" class="w-52" :model-value="null" :choices="expenses" placeholder="Approve all as…" label="Approve everything selected as" @update:model-value="approveSelectedAs" />
                <button v-if="canSplitChosen" type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="splitting = chosen"><IconArrowsSplit :size="16" /> Split</button>
                <button v-if="canMatch" type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="isMatching = true"><IconLink :size="16" /> Match together</button>
                <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="send('transfer', selectedIds)"><IconArrowsExchange :size="16" /> Transfers</button>
                <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="send('ignore', selectedIds)"><IconEyeOff :size="16" /> Ignore</button>
                <button type="button" class="ml-auto font-medium text-fin-green-700 underline" @click="selected = []">Clear</button>
            </div>

            <p v-if="!transactions.length" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-8 text-center text-sm text-fin-grey-500">
                {{ tab === 'review' ? 'Nothing to review. New transactions arrive with each refresh.' : 'Nothing here.' }}
            </p>

            <section v-for="group in accountGroups" :key="group.id" class="overflow-hidden rounded-2xl border border-fin-grey-200 bg-fin-white" :aria-labelledby="`account-${group.id}`">
                <h2 :id="`account-${group.id}`" class="px-4 py-3 font-medium text-fin-black">{{ group.name }} <span class="text-sm font-normal tabular-nums text-fin-grey-500"><span class="mx-1.5">·</span> {{ group.rows.length }} {{ group.rows.length === 1 ? 'transaction' : 'transactions' }}</span></h2>
                <div class="relative overflow-x-auto">
                    <!-- Set widths, so that the columns line up from card to card. -->
                    <table class="w-full min-w-5xl table-fixed text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th v-if="isReviewing" class="w-12 px-4 py-2"><input v-if="group.rows.some(isOpen)" type="checkbox" :checked="isAllSelected(group)" :aria-label="`Select all in ${group.name}`" @change="selectAll(group, $event.target.checked)"></th>
                                <th class="w-32 px-4 py-2 font-medium">Date</th>
                                <th class="w-[20%] px-3 py-2 font-medium">Transaction</th>
                                <th class="w-[12%] px-3 py-2 text-right font-medium">Amount</th>
                                <th v-if="isReviewing" class="w-52 px-3 py-2 font-medium">Type</th>
                                <th class="px-3 py-2 font-medium">For</th>
                                <th class="w-16 px-4 py-2"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="transaction in group.rows" :key="transaction.id" class="border-b border-fin-grey-100 align-top last:border-0" :class="{ 'text-fin-grey-500': transaction.is_pending || transaction.is_removed, 'bg-fin-green-100': selected.includes(transaction.id) }">
                                <td v-if="isReviewing" class="px-4 py-2.5"><input v-if="isOpen(transaction)" v-model="selected" type="checkbox" :value="transaction.id" :aria-label="`Select ${transaction.merchant}`"></td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-fin-charcoal">
                                    {{ asDate(transaction.on, { month: 'short', day: 'numeric' }) }}
                                    <select
                                        v-if="monthsFor(transaction).length"
                                        :value="transaction.month"
                                        class="mt-0.5 block cursor-pointer border-0 bg-transparent py-0 pl-0 pr-6 text-xs"
                                        :class="transaction.month === transaction.on.slice(0, 7) ? 'text-fin-grey-500' : 'font-medium text-fin-green-700'"
                                        :disabled="busy"
                                        :aria-label="`Month ${transaction.merchant} counts in`"
                                        @change="countIn(transaction, $event.target.value)"
                                    >
                                        <option v-for="key in monthsFor(transaction)" :key="key" :value="key">in {{ monthName(key) }}</option>
                                    </select>
                                </td>
                                <td class="break-words px-3 py-2.5">
                                    <span
                                        class="font-medium text-fin-black"
                                        :tabindex="shortName(transaction) === transaction.merchant ? undefined : 0"
                                        @mouseenter="expanded = transaction.id"
                                        @mouseleave="expanded = null"
                                        @focus="expanded = transaction.id"
                                        @blur="expanded = null"
                                    >{{ expanded === transaction.id ? transaction.merchant : shortName(transaction) }}</span>
                                    <span v-if="transaction.is_pending" class="ml-1.5 rounded-full bg-fin-grey-100 px-2 py-0.5 text-xs text-fin-grey-600">Pending</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums" :class="transaction.amount < 0 ? 'text-fin-green-700' : 'text-fin-charcoal'">{{ transaction.match ? `${transaction.amount < 0 ? '+' : ''}${moneyExact(transaction.match.received)}` : amountOf(transaction) }}</td>
                                <td v-if="isReviewing" class="px-3 py-2.5">
                                    <TransactionKindPicker
                                        v-if="isOpen(transaction)"
                                        :kind="drafts[transaction.id].kind === 'tax_payment' ? 'flow' : drafts[transaction.id].kind"
                                        :is-money-in="transaction.amount < 0"
                                        :is-pending="transaction.is_pending"
                                        :disabled="busy"
                                        :label="`What ${transaction.merchant} is`"
                                        @pick="(kind) => pickKind(transaction, kind)"
                                    />
                                </td>
                                <td class="px-3 py-2.5">
                                    <template v-if="isOpen(transaction)">
                                        <FlowPicker
                                            v-if="drafts[transaction.id].kind === 'tax_payment'"
                                            :model-value="TAX_PAYMENT.id"
                                            :choices="choicesFor(transaction)"
                                            :label="`What ${transaction.merchant} was for`"
                                            @update:model-value="(id) => pickFlow(transaction, id)"
                                        />
                                        <template v-if="drafts[transaction.id].kind === 'flow'">
                                            <div class="flex items-center gap-2">
                                                <FlowPicker
                                                    class="min-w-0 flex-1"
                                                    :model-value="drafts[transaction.id].flow_id"
                                                    :choices="choicesFor(transaction)"
                                                    :dues="transaction.amount < 0 ? dues[transaction.on] : []"
                                                    :placeholder="transaction.amount < 0 ? 'Which income?' : 'Which expense?'"
                                                    :label="`What ${transaction.merchant} was for`"
                                                    @update:model-value="(id) => pickFlow(transaction, id)"
                                                />
                                                <button v-if="canSplit(transaction)" type="button" class="fin-btn fin-btn-quiet shrink-0" :disabled="busy" :aria-label="`Make ${transaction.merchant} a new expense`" title="Make this a new expense" @click="making = transaction"><IconPlus :size="16" /> New</button>
                                            </div>
                                            <button v-if="alike(transaction).length" type="button" class="mt-1 block text-left text-xs font-medium text-fin-green-700 underline" :disabled="busy" @click="pickAlike(transaction)">
                                                Pick {{ expenseName(drafts[transaction.id].flow_id) }} for {{ alike(transaction).length }} more from {{ transaction.merchant }}
                                            </button>
                                            <template v-if="drafts[transaction.id].flow_id === transaction.flow_id">
                                                <span v-if="transaction.differs" class="mt-1 block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.expected) }}, got {{ moneyExact(-transaction.amount) }}</span>
                                                <span v-else-if="transaction.expected" class="mt-1 block text-xs text-fin-green-700">As expected</span>
                                            </template>
                                        </template>
                                        <FlowPicker
                                            v-else-if="drafts[transaction.id].kind === 'refund'"
                                            :model-value="drafts[transaction.id].refund_id"
                                            :choices="expenses"
                                            placeholder="Take it off which expense?"
                                            :label="`Expense ${transaction.merchant} refunds`"
                                            @update:model-value="(flowId) => change(transaction, { refund_id: flowId })"
                                        />
                                        <div v-else-if="drafts[transaction.id].kind === 'tax_payment'" class="fin-field mt-2 flex flex-col gap-2">
                                            <select :value="drafts[transaction.id].tax.jurisdiction" :disabled="busy" :aria-label="`Who ${transaction.merchant} paid tax to`" @change="changeTax(transaction, { jurisdiction: $event.target.value })">
                                                <option value="" disabled>Paid to whom?</option>
                                                <option v-for="(name, key) in jurisdictions" :key="key" :value="key">{{ name }}</option>
                                            </select>
                                            <div class="grid grid-cols-[2fr_3fr] gap-2">
                                                <select :value="drafts[transaction.id].tax.tax_year" :disabled="busy" :aria-label="`Tax year ${transaction.merchant} is for`" @change="changeTax(transaction, { tax_year: Number($event.target.value) })">
                                                    <option v-for="year in taxYears(transaction)" :key="year" :value="year">{{ year }}</option>
                                                </select>
                                                <select :value="drafts[transaction.id].tax.quarter ?? ''" :disabled="busy" :aria-label="`Installment ${transaction.merchant} is`" @change="changeTax(transaction, { quarter: Number($event.target.value) || null })">
                                                    <option value="">No installment</option>
                                                    <option v-for="(name, key) in quarters" :key="key" :value="Number(key)">{{ name }}</option>
                                                </select>
                                            </div>
                                            <span class="text-xs text-fin-grey-500">{{ isRecorded(transaction) ? 'Already on your Taxes page; approving links the two.' : 'Approving adds it to your Taxes page.' }}</span>
                                        </div>
                                        <template v-else-if="drafts[transaction.id].kind === 'split'">
                                            <span v-for="line in drafts[transaction.id].lines" :key="line.flow_id" class="flex justify-between gap-4 text-fin-charcoal"><span>{{ expenseName(line.flow_id) }}</span><span class="tabular-nums">{{ moneyExact(line.amount) }}</span></span>
                                            <span v-if="!drafts[transaction.id].isTouched" class="mt-1 block text-xs text-fin-grey-500">More than {{ expenseName(transaction.split[0].flow_id) }} was due, so probably both</span>
                                            <button type="button" class="mt-1 text-xs font-medium text-fin-green-700 underline" :disabled="busy" :aria-label="`Change how ${transaction.merchant} is split`" @click="splitRow(transaction)">Change</button>
                                        </template>
                                        <span v-if="reasonFor(transaction)" class="mt-1 block text-xs text-fin-grey-500">{{ reasonFor(transaction) }}</span>
                                    </template>
                                    <template v-else-if="transaction.match">
                                        <span v-for="line in transaction.match.lines" :key="line.name" class="flex justify-between gap-4 text-fin-charcoal"><span>{{ line.name }}</span><span class="tabular-nums">{{ moneyExact(line.amount) }}</span></span>
                                        <span v-if="transaction.match.differs" class="block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.match.expected) }}, got {{ moneyExact(transaction.match.received) }}</span>
                                        <span v-else class="block text-xs text-fin-grey-500">{{ transaction.amount > 0 ? 'Split' : 'Confirmed together' }}</span>
                                        <span v-if="transaction.match.transactions.length > 1" class="block text-xs text-fin-grey-500">{{ partsOf(transaction) }}</span>
                                    </template>
                                    <template v-else>
                                        <span v-if="!isTransfer(transaction)" class="text-fin-charcoal">{{ transaction.flow_name ?? (transaction.tax_payment ? paymentLabel(transaction.tax_payment) : '—') }}</span>
                                        <span v-if="transaction.differs" class="block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.expected) }}, got {{ moneyExact(-transaction.amount) }}</span>
                                        <span v-if="statusLabel(transaction)" class="block text-xs" :class="transaction.is_removed ? 'text-fin-red-600' : 'text-fin-grey-500'">{{ statusLabel(transaction) }}</span>
                                    </template>
                                    <span v-if="transaction.pair_id && isTransfer(transaction)" class="mt-1 block text-xs text-fin-grey-500">To {{ byId.get(transaction.pair_id)?.account }}, {{ shortDate(byId.get(transaction.pair_id)?.on) }}</span>
                                    <div v-if="isTransfer(transaction) && !transaction.pair_id" class="fin-field">
                                        <select :value="drafts[transaction.id].end" :disabled="busy" :aria-label="`Account ${transaction.merchant} went ${transaction.amount > 0 ? 'to' : 'from'}`" @change="pickEnd(transaction, $event.target.value)">
                                            <option v-if="isOpen(transaction)" value="" disabled>Which account?</option>
                                            <option v-for="account in endsFor(transaction)" :key="account.id" :value="account.id">{{ account.name }}</option>
                                            <option value="none">Somewhere not tracked here</option>
                                        </select>
                                    </div>
                                    <span v-if="transaction.loan && transaction.status === 'transfer'" class="mt-1 block text-xs font-medium text-fin-charcoal">
                                        {{ moneyExact(Math.abs(transaction.amount - transaction.loan.planned)) }} {{ transaction.amount > transaction.loan.planned ? 'more' : 'less' }} than the {{ moneyExact(transaction.loan.planned) }} planned on <Link :href="`/finance/fleet/${transaction.loan.id}`" class="underline">{{ transaction.loan.name }}</Link>.
                                    </span>
                                    <template v-for="bill in [billOf(transaction)].filter(Boolean)" :key="bill.on">
                                        <span v-if="bill.month" class="mt-1 block text-xs font-medium text-fin-charcoal">
                                            Due {{ asDate(bill.on, { month: 'short', day: 'numeric' }) }}.
                                            <button type="button" class="text-fin-green-700 underline" :disabled="busy" @click="countIn(transaction, bill.month)">Count it in {{ monthName(bill.month) }}</button>
                                        </span>
                                        <span v-else-if="bill.isDifferent && !isOpen(transaction)" class="mt-1 block text-xs" :class="bill.isExact ? 'font-medium text-fin-charcoal' : 'text-fin-grey-500'">
                                            {{ moneyExact(Math.abs(bill.more)) }} {{ bill.more > 0 ? 'more' : 'less' }} than the {{ moneyExact(bill.amount) }} planned.
                                            <button v-if="bill.canChange && transaction.status === 'approved' && !transaction.is_removed" type="button" class="font-medium text-fin-green-700 underline" :disabled="busy" @click="recordPrice(transaction)">Record the {{ bill.more > 0 ? 'increase' : 'decrease' }}</button>
                                        </span>
                                    </template>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-right">
                                    <button v-if="!isOpen(transaction) && !transaction.is_removed" type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Put ${transaction.merchant} back up for review`" title="Undo" @click="send('undo', transaction.match ? transaction.match.transactions.map((deposit) => deposit.id) : [transaction.id])"><IconArrowBackUp :size="16" /></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <MatchDepositsDialog :open="isMatching" :deposits="chosen" :incomes="incomes" :dues="duesOfChosen" @close="isMatching = false" @matched="selected = []" />

            <SplitChargeDialog :open="splitting.length > 0" :charges="splitting" :expenses="expenses" @close="splitting = []" @split="onSplit" />
            <MakeExpenseDialog :open="making !== null" :charge="making" @close="making = null" />

            <p v-if="has_banks" class="text-xs text-fin-grey-500">
                Transactions from {{ asDate(review_from) }} on are brought in.
                <template v-if="tab === 'review' && skips">{{ skips }} {{ skips === 1 ? 'bill is' : 'bills are' }} never looked for. <button type="button" class="underline" :disabled="busy" @click="visit('delete', '/finance/bill-skips')">Look for {{ skips === 1 ? 'it' : 'them' }} again</button></template>
            </p>
        </div>
    </FinShell>
</template>
