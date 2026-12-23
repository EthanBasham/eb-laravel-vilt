<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowBackUp, IconArrowsExchange, IconArrowsSplit, IconCheck, IconChevronRight, IconEyeOff, IconLink, IconPlus, IconReceipt, IconScale } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import FinShell from '../Components/FinShell.vue';
import FlowPicker from '../Components/FlowPicker.vue';
import MakeExpenseDialog from '../Components/MakeExpenseDialog.vue';
import MatchDepositsDialog from '../Components/MatchDepositsDialog.vue';
import SplitChargeDialog from '../Components/SplitChargeDialog.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Bank transactions brought in through Plaid. Each arrives unreviewed with a
 * guess at what it was for, and already counts on At a Glance; approving it
 * makes it part of its expense's actual for the month it was charged.
 *
 * Picking another expense on a row and approving it moves it there. A
 * pending charge can be placed but not approved: its amount can still
 * change, and the choice carries over when it posts.
 *
 * To review is grouped: first what needs deciding (no guess, or a bill that
 * came to more than it was due and is probably two), then a group for each
 * expense guessed, to approve in one go, then transfers, whose two sides are
 * one row when both accounts are connected. A row whose expense was changed
 * is left out of its group's approval, and offers to take the same
 * merchant's others with it.
 *
 * A charge is checked against what its bill was due. A fixed bill that came
 * to something else, or a charge its bill was due for in another month, needs
 * a decision: a new price can be recorded, and the charge counted in the
 * month it was for. Bills with no charge at all are listed on top.
 *
 * A transfer names the account at its other end. One nobody can tell it for
 * needs a decision, and it is remembered for the merchant; money in that left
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
    // What a transaction can be put against: { id, name, category_label }.
    expenses: Array,
    incomes: Array,
    // What a transfer can be to or from: { id, name }.
    accounts: Array,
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

// What each row is set against, starting from its guess; and which are ticked.
const picks = ref({});
// The account at each transfer's other end: its id, 'none' for one not tracked, '' while not known.
const ends = ref({});
const endOf = (transaction) => transaction.counter_holding_id ?? (transaction.needs_end ? '' : 'none');
const selected = ref([]);

watch(() => props.transactions, (transactions) => {
    picks.value = Object.fromEntries(transactions.map((transaction) => [transaction.id, transaction.flow_id]));
    ends.value = Object.fromEntries(transactions.map((transaction) => [transaction.id, endOf(transaction)]));
    selected.value = selected.value.filter((id) => transactions.some((transaction) => transaction.id === id && transaction.status === 'unreviewed'));
}, { immediate: true });

const isReviewing = computed(() => ['review', 'deposits'].includes(props.tab));
// Still to decide about; a confirmed deposit can only be undone.
const isOpen = (transaction) => isReviewing.value && transaction.status === 'unreviewed';
const choicesFor = (transaction) => (transaction.amount < 0 && transaction.guessed_as !== 'expense' ? [...props.incomes, ...props.expenses] : props.expenses);
const open = computed(() => rows.value.filter(isOpen));
const selectedIds = computed(() => selected.value.flatMap((id) => idsOf(byId.value.get(id))));
const allSelected = computed({
    get: () => open.value.length > 0 && selected.value.length === open.value.length,
    set: (on) => { selected.value = on ? open.value.map((transaction) => transaction.id) : []; },
});

// Deposits confirmed together are one row, where the first of them would be;
// so are charges split together, and the two sides of a transfer (the money out).
const rows = computed(() => {
    const seen = new Set();
    const arrivals = new Set(props.transactions.map((transaction) => transaction.pair_id));

    return props.transactions.filter(({ id, match }) => !arrivals.has(id) && (!match || (!seen.has(match.id) && seen.add(match.id))));
});
const byId = computed(() => new Map(props.transactions.map((transaction) => [transaction.id, transaction])));
// A row's transactions: itself, and a transfer's other side.
const idsOf = (transaction) => (transaction.pair_id ? [transaction.id, transaction.pair_id] : [transaction.id]);

const busy = ref(false);
const visit = (method, url, data = {}) => router.visit(url, {
    method,
    data,
    preserveScroll: true,
    onStart: () => { busy.value = true; },
    onFinish: () => { busy.value = false; },
});
const send = (action, ids, flowId = null) => visit('post', '/finance/transactions/review', { action, ids, ...(flowId ? { flow_id: flowId } : {}) });
// Approves the ticked rows, each against what is picked on it; one whose pick was cleared waits.
const approveSelected = () => {
    const ticked = chosen.value.filter((transaction) => !isChanged(transaction) || picks.value[transaction.id]);
    const changed = ticked.filter(isChanged);

    if (ticked.length) visit('post', '/finance/transactions/review', { action: 'approve', ids: ticked.map(({ id }) => id), ...(changed.length ? { picks: Object.fromEntries(changed.map(({ id }) => [id, picks.value[id]])) } : {}) });
};

// What the bill a row is against was due: `isDifferent` when the charge came
// to something else (and is the month's only one for it), and `month` when it
// was due within days of the charge but in another month than it counts in.
const days = (a, b) => Math.abs(new Date(a) - new Date(b)) / 86400000;
const billOf = (transaction, flowId = picks.value[transaction.id]) => {
    const bill = props.bills[flowId];

    if (!bill || transaction.amount <= 0 || transaction.match) return null;

    const near = [...bill.landings].sort((a, b) => days(a.on, transaction.on) - days(b.on, transaction.on));
    const isElsewhere = bill.is_spaced && transaction.month === transaction.on.slice(0, 7) && near[0].on.slice(0, 7) !== transaction.month && near[0].charges === 0 && days(near[0].on, transaction.on) <= 5;
    const inMonth = near.filter((landing) => landing.on.slice(0, 7) === transaction.month);
    const landing = inMonth[0];

    if (isElsewhere) return { ...near[0], month: near[0].on.slice(0, 7) };
    if (!landing) return null;

    const others = landing.charges - (transaction.flow_id === flowId ? 1 : 0);
    const more = Math.round((transaction.amount - landing.amount) * 100) / 100;

    return { ...landing, more, isDifferent: more !== 0 && others < inMonth.length, isExact: bill.is_exact, canChange: bill.can_change && !transaction.is_pending };
};
const needsLook = (transaction) => {
    const bill = billOf(transaction, transaction.flow_id);

    return !!bill && (!!bill.month || (bill.isDifferent && bill.isExact));
};
const recordPrice = (transaction) => visit('post', `/finance/transactions/${transaction.id}/price`, { flow_id: picks.value[transaction.id] });

// The months a charge can count in: offered near the turn of one, or once moved.
const monthName = (key) => asDate(`${key}-01`, { month: 'long' });
const monthsFor = (transaction) => {
    const [year, month, day] = transaction.on.split('-').map(Number);
    const isMoved = transaction.month !== transaction.on.slice(0, 7);

    if (transaction.amount <= 0 || !['review', 'approved'].includes(props.tab) || transaction.is_removed || transaction.pair_id || kinds[transaction.guessed_as] || (!isMoved && day > 7 && day < 24)) return [];

    return [-1, 0, 1].map((by) => new Date(Date.UTC(year, month - 1 + by, 1)).toISOString().slice(0, 7));
};
const countIn = (transaction, month) => visit('put', `/finance/transactions/${transaction.id}/month`, { month });
const ask = (transaction, asks) => visit('put', `/finance/transactions/${transaction.id}/ask`, { asks });
const skipBill = (bill, month) => visit('post', '/finance/bill-skips', { ...(bill.holding_id ? { holding_id: bill.holding_id } : { flow_id: bill.flow_id }), month });

// A transfer's other end, asked for when its other side isn't here to say.
const isTransfer = (transaction) => (transaction.status === 'transfer' || (isOpen(transaction) && transaction.guessed_as === 'transfer' && !picks.value[transaction.id]));
const endsFor = (transaction) => props.accounts.filter((account) => account.id !== transaction.holding_id);
const isEndChanged = (transaction) => ends.value[transaction.id] !== endOf(transaction);
const sendTransfer = (transaction) => visit('post', '/finance/transactions/review', {
    action: 'transfer',
    ids: idsOf(transaction),
    // Left out unless it was said, and then worked out.
    ...(!transaction.pair_id && isEndChanged(transaction) ? { holding_id: ends.value[transaction.id] === 'none' ? null : ends.value[transaction.id] } : {}),
});
const pickEnd = (transaction) => { if (transaction.status === 'transfer') sendTransfer(transaction); };

// To review in groups; every other tab is one group with no heading.
const opened = ref(new Set());
const toggle = (key) => { opened.value.has(key) ? opened.value.delete(key) : opened.value.add(key); };
const isChanged = (transaction) => picks.value[transaction.id] !== transaction.flow_id;
const totalOf = (transactions) => transactions.reduce((sum, transaction) => sum + Math.round(transaction.amount * 100), 0) / 100;
const merchantsOf = (transactions) => {
    const names = [...new Set(transactions.map((transaction) => transaction.merchant))];

    return names.slice(0, 4).join(', ') + (names.length > 4 ? ` and ${names.length - 4} more` : '');
};
const kinds = {
    tax_payment: { name: 'Estimated tax payments', action: 'approve', verb: 'Confirm' },
    transfer: { name: 'Transfers', action: 'transfer', verb: 'Confirm' },
    ignored: { name: 'Ignored before', action: 'ignore', verb: 'Ignore' },
};
const groups = computed(() => {
    if (props.tab !== 'review') return [{ key: 'all', rows: rows.value }];

    const byKey = new Map();
    rows.value.forEach((transaction) => {
        const needsDeciding = transaction.split || transaction.needs_end || needsLook(transaction) || (!transaction.flow_id && !kinds[transaction.guessed_as]);
        const key = needsDeciding ? 'decide' : (transaction.flow_id ?? transaction.guessed_as);
        byKey.set(key, [...(byKey.get(key) ?? []), transaction]);
    });

    const order = (group) => (group.key === 'decide' ? 0 : typeof group.key === 'number' ? 1 : 2 + Object.keys(kinds).indexOf(group.key));

    return Array.from(byKey, ([key, transactions]) => {
        const ready = transactions.filter((transaction) => !transaction.is_pending && !isChanged(transaction) && !isEndChanged(transaction));

        return {
            key,
            rows: transactions,
            total: totalOf(transactions),
            merchants: merchantsOf(transactions),
            ...(key === 'decide' ? { name: 'Needs a decision' } : { action: 'approve', verb: 'Approve', name: transactions[0].flow_name, ...kinds[key], ready }),
        };
    }).sort((a, b) => order(a) - order(b) || b.total - a.total);
});
// What a bill's one charge differs from its plan by, to see before opening the group.
const planNote = ({ rows: [transaction, ...others] }) => {
    const bill = others.length ? null : billOf(transaction, transaction.flow_id);

    return bill?.isDifferent ? ` · ${moneyExact(Math.abs(bill.more))} ${bill.more > 0 ? 'more' : 'less'} than planned` : '';
};
const isShown = (group) => !group.name || group.key === 'decide' || opened.value.has(group.key);
const confirmGroup = (group) => send(group.action, group.ready.flatMap(idsOf));

// The same merchant's other charges, guessed the same as this one was, to
// put against what was just picked for it.
const alike = (transaction) => (props.tab === 'review' && isChanged(transaction) && picks.value[transaction.id]
    ? open.value.filter((other) => other.id !== transaction.id && other.merchant_key === transaction.merchant_key && other.flow_id === transaction.flow_id && !other.split && !other.is_pending && !isChanged(other))
    : []);
const approveAlike = (transaction) => send('approve', [transaction.id, ...alike(transaction).map((other) => other.id)], picks.value[transaction.id]);

// Splitting charges between expenses, and making one a new expense.
const canSplit = (transaction) => props.tab === 'review' && transaction.amount > 0 && !transaction.is_pending;
const splitting = ref([]);
const making = ref(null);
const canSplitChosen = computed(() => chosen.value.length > 0 && chosen.value.every(canSplit) && new Set(chosen.value.map((transaction) => transaction.month)).size === 1);
const expenseName = (id) => props.expenses.find((expense) => expense.id === id)?.name;
const acceptSplit = (transaction) => visit('post', '/finance/transactions/split', { ids: [transaction.id], lines: transaction.split });
// Puts every ticked row against one expense.
const approveSelectedAs = (flowId) => { if (flowId) send('approve', selected.value, flowId); };

// Matching the ticked deposits by hand, and the suggested ones in one go.
const isMatching = ref(false);
const chosen = computed(() => props.transactions.filter((transaction) => selected.value.includes(transaction.id)));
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

// Approves one row: as guessed, or moved to what was picked on it.
const approve = (transaction) => (isTransfer(transaction) ? sendTransfer(transaction) : send('approve', [transaction.id], isChanged(transaction) ? picks.value[transaction.id] : null));
const canApprove = (transaction) => !!picks.value[transaction.id] || transaction.guessed_as === 'tax_payment' || (isTransfer(transaction) && !transaction.is_pending && ends.value[transaction.id] !== '');

const amountOf = (transaction) => (transaction.amount < 0 ? `+${moneyExact(-transaction.amount)}` : moneyExact(transaction.amount));
const guessLabel = (transaction) => ({ transfer: 'Transfer', ignored: 'Ignore', tax_payment: 'Estimated tax payment' })[transaction.guessed_as] ?? null;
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

            <div v-if="isReviewing && selected.length" class="flex flex-wrap items-center gap-2 rounded-xl bg-fin-green-50 px-4 py-2 text-sm">
                <span class="font-medium text-fin-black">{{ selected.length }} selected</span>
                <button type="button" class="fin-btn fin-btn-primary" :disabled="busy" @click="approveSelected"><IconCheck :size="16" /> Approve</button>
                <FlowPicker v-if="tab === 'review'" class="w-52" :model-value="null" :choices="expenses" placeholder="Approve all as…" label="Approve everything selected as" @update:model-value="approveSelectedAs" />
                <button v-if="canSplitChosen" type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="splitting = chosen"><IconArrowsSplit :size="16" /> Split</button>
                <button v-if="canMatch" type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="isMatching = true"><IconLink :size="16" /> Match together</button>
                <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="send('transfer', selectedIds)"><IconArrowsExchange :size="16" /> Transfers</button>
                <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="send('ignore', selectedIds)"><IconEyeOff :size="16" /> Ignore</button>
            </div>

            <div class="overflow-x-auto rounded-2xl border border-fin-grey-200 bg-fin-white">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                            <th v-if="isReviewing" class="w-10 px-4 py-2"><input v-model="allSelected" type="checkbox" aria-label="Select all"></th>
                            <th class="px-4 py-2 font-medium">Date</th>
                            <th class="px-3 py-2 font-medium">Transaction</th>
                            <th class="px-3 py-2 text-right font-medium">Amount</th>
                            <th class="px-3 py-2 font-medium">For</th>
                            <th class="px-4 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody v-if="!transactions.length">
                        <tr>
                            <td colspan="6" class="px-5 py-8 text-center text-fin-grey-500">
                                {{ tab === 'review' ? 'Nothing to review. New transactions arrive with each refresh.' : 'Nothing here.' }}
                            </td>
                        </tr>
                    </tbody>
                    <tbody v-for="group in groups" :key="group.key" class="border-b border-fin-grey-200 last:border-0">
                        <tr v-if="group.name" class="bg-fin-cream-50">
                            <td colspan="6" class="px-4 py-2.5">
                                <div class="flex flex-wrap items-center justify-between gap-3">
                                    <component
                                        :is="group.key === 'decide' ? 'div' : 'button'"
                                        :type="group.key === 'decide' ? undefined : 'button'"
                                        class="flex min-w-0 flex-1 items-center gap-2 text-left"
                                        :aria-expanded="group.key === 'decide' ? undefined : isShown(group)"
                                        @click="group.key !== 'decide' && toggle(group.key)"
                                    >
                                        <IconChevronRight v-if="group.key !== 'decide'" :size="16" class="shrink-0 text-fin-grey-400" :class="{ 'rotate-90': isShown(group) }" />
                                        <span class="min-w-0">
                                            <span class="block font-medium text-fin-black">{{ group.name }} <span class="ml-1 font-normal tabular-nums text-fin-grey-500">{{ group.rows.length }}<template v-if="group.action === 'approve'"> · {{ moneyExact(group.total) }}</template></span></span>
                                            <span v-if="group.key !== 'decide'" class="block truncate text-xs text-fin-grey-500">{{ group.merchants }}{{ planNote(group) }}</span>
                                        </span>
                                    </component>
                                    <button v-if="group.ready?.length" type="button" class="fin-btn fin-btn-quiet" :disabled="busy" :aria-label="`${group.verb} ${group.ready.length} for ${group.name}`" @click="confirmGroup(group)">
                                        <IconCheck :size="16" /> {{ group.verb }} {{ group.ready.length === group.rows.length && group.rows.length > 1 ? `all ${group.ready.length}` : group.ready.length }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <tr v-for="transaction in (isShown(group) ? group.rows : [])" :key="transaction.id" class="border-b border-fin-grey-100 align-top last:border-0" :class="{ 'text-fin-grey-500': transaction.is_pending || transaction.is_removed }">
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
                            <td class="px-3 py-2.5">
                                <span class="font-medium text-fin-black">{{ transaction.merchant }}</span>
                                <span v-if="transaction.is_pending" class="ml-1.5 rounded-full bg-fin-grey-100 px-2 py-0.5 text-xs text-fin-grey-600">Pending</span>
                                <span v-if="transaction.match" class="block text-xs text-fin-grey-500">
                                    {{ transaction.match.transactions.map((deposit) => `${asDate(deposit.on, { month: 'short', day: 'numeric' })} ${moneyExact(Math.abs(deposit.amount))}`).join(' + ') }}
                                </span>
                                <span v-else-if="transaction.pair_id" class="block text-xs text-fin-grey-500">{{ transaction.account }} → {{ byId.get(transaction.pair_id)?.account }}, {{ asDate(byId.get(transaction.pair_id)?.on, { month: 'short', day: 'numeric' }) }}</span>
                                <span v-else class="block text-xs text-fin-grey-500">{{ transaction.account }}<template v-if="transaction.name !== transaction.merchant"> · {{ transaction.name }}</template></span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums" :class="transaction.amount < 0 ? 'text-fin-green-700' : 'text-fin-charcoal'">{{ transaction.match ? `${transaction.amount < 0 ? '+' : ''}${moneyExact(transaction.match.received)}` : amountOf(transaction) }}</td>
                            <td class="min-w-60 px-3 py-2.5">
                                <template v-if="isOpen(transaction) && transaction.split">
                                    <span v-for="line in transaction.split" :key="line.flow_id" class="flex justify-between gap-4 text-fin-charcoal"><span>{{ expenseName(line.flow_id) }}</span><span class="tabular-nums">{{ moneyExact(line.amount) }}</span></span>
                                    <span class="mt-1 block text-xs text-fin-grey-500">More than {{ expenseName(transaction.split[0].flow_id) }} was due, so probably both</span>
                                    <span class="mt-2 flex flex-wrap gap-2">
                                        <button type="button" class="fin-btn fin-btn-primary" :disabled="busy" @click="acceptSplit(transaction)"><IconCheck :size="16" /> Confirm split</button>
                                        <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="splitting = [transaction]">Change</button>
                                    </span>
                                </template>
                                <template v-else-if="isOpen(transaction)">
                                    <FlowPicker
                                        v-model="picks[transaction.id]"
                                        class="max-w-80"
                                        :choices="choicesFor(transaction)"
                                        :dues="transaction.amount < 0 ? dues[transaction.on] : []"
                                        :placeholder="guessLabel(transaction) ?? 'Not known yet'"
                                        :label="`What ${transaction.merchant} was for`"
                                    />
                                    <button v-if="alike(transaction).length" type="button" class="mt-1 block text-left text-xs font-medium text-fin-green-700 underline" :disabled="busy" @click="approveAlike(transaction)">
                                        Approve this and {{ alike(transaction).length }} more from {{ transaction.merchant }} as {{ expenseName(picks[transaction.id]) }}
                                    </button>
                                    <span v-if="transaction.is_asked" class="mt-1 block text-xs text-fin-grey-500">You decide every {{ transaction.merchant }} charge. <button type="button" class="font-medium underline" :disabled="busy" @click="ask(transaction, false)">Guess them again</button></span>
                                    <button v-else-if="transaction.amount > 0 && (transaction.is_remembered || (isChanged(transaction) && picks[transaction.id]))" type="button" class="mt-1 block text-left text-xs text-fin-grey-500 underline" :disabled="busy" @click="ask(transaction, true)">Ask me about every {{ transaction.merchant }} charge</button>
                                    <span v-if="transaction.tax_payment" class="mt-1 block text-xs text-fin-green-700">{{ paymentLabel(transaction.tax_payment) }}</span>
                                    <span v-if="transaction.guess_reason" class="mt-1 block text-xs text-fin-grey-500">{{ transaction.guess_reason }}</span>
                                    <span v-if="transaction.differs" class="mt-1 block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.expected) }}, got {{ moneyExact(-transaction.amount) }}</span>
                                    <span v-else-if="transaction.expected" class="mt-1 block text-xs text-fin-green-700">As expected</span>
                                </template>
                                <template v-else-if="transaction.match">
                                    <span v-for="line in transaction.match.lines" :key="line.name" class="flex justify-between gap-4 text-fin-charcoal"><span>{{ line.name }}</span><span class="tabular-nums">{{ moneyExact(line.amount) }}</span></span>
                                    <span v-if="transaction.match.differs" class="block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.match.expected) }}, got {{ moneyExact(transaction.match.received) }}</span>
                                    <span v-else class="block text-xs text-fin-grey-500">{{ transaction.amount > 0 ? 'Split' : 'Confirmed together' }}</span>
                                </template>
                                <template v-else>
                                    <span v-if="!isTransfer(transaction)" class="text-fin-charcoal">{{ transaction.flow_name ?? (transaction.tax_payment ? paymentLabel(transaction.tax_payment) : '—') }}</span>
                                    <span v-if="transaction.differs" class="block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.expected) }}, got {{ moneyExact(-transaction.amount) }}</span>
                                    <span v-if="statusLabel(transaction)" class="block text-xs" :class="transaction.is_removed ? 'text-fin-red-600' : 'text-fin-grey-500'">{{ statusLabel(transaction) }}</span>
                                </template>
                                <label v-if="isTransfer(transaction) && !transaction.pair_id" class="fin-field mt-2 flex max-w-80 items-center gap-2 text-xs text-fin-grey-500">
                                    {{ transaction.amount > 0 ? 'To' : 'From' }}
                                    <select v-model="ends[transaction.id]" class="min-w-0 flex-1" :disabled="busy" :aria-label="`Account ${transaction.merchant} went ${transaction.amount > 0 ? 'to' : 'from'}`" @change="pickEnd(transaction)">
                                        <option v-if="transaction.needs_end" value="" disabled>Which account?</option>
                                        <option v-for="account in endsFor(transaction)" :key="account.id" :value="account.id">{{ account.name }}</option>
                                        <option value="none">Somewhere not tracked here</option>
                                    </select>
                                </label>
                                <span v-if="transaction.loan && isTransfer(transaction)" class="mt-1 block text-xs font-medium text-fin-charcoal">
                                    {{ moneyExact(Math.abs(transaction.amount - transaction.loan.planned)) }} {{ transaction.amount > transaction.loan.planned ? 'more' : 'less' }} than the {{ moneyExact(transaction.loan.planned) }} planned on <Link :href="`/finance/fleet/${transaction.loan.id}`" class="underline">{{ transaction.loan.name }}</Link>.
                                </span>
                                <template v-for="bill in [billOf(transaction)].filter(Boolean)" :key="bill.on">
                                    <span v-if="bill.month" class="mt-1 block text-xs font-medium text-fin-charcoal">
                                        Due {{ asDate(bill.on, { month: 'short', day: 'numeric' }) }}.
                                        <button type="button" class="text-fin-green-700 underline" :disabled="busy" @click="countIn(transaction, bill.month)">Count it in {{ monthName(bill.month) }}</button>
                                    </span>
                                    <span v-else-if="bill.isDifferent && !transaction.split" class="mt-1 block text-xs" :class="bill.isExact ? 'font-medium text-fin-charcoal' : 'text-fin-grey-500'">
                                        {{ moneyExact(Math.abs(bill.more)) }} {{ bill.more > 0 ? 'more' : 'less' }} than the {{ moneyExact(bill.amount) }} planned.
                                        <button v-if="bill.canChange && !transaction.is_removed" type="button" class="font-medium text-fin-green-700 underline" :disabled="busy" @click="recordPrice(transaction)">{{ isOpen(transaction) ? 'Approve and record' : 'Record' }} the {{ bill.more > 0 ? 'increase' : 'decrease' }}</button>
                                    </span>
                                </template>
                            </td>
                            <td class="whitespace-nowrap px-4 py-2.5 text-right">
                                <template v-if="isOpen(transaction)">
                                    <button v-if="canSplit(transaction)" type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Split ${transaction.merchant} between expenses`" title="Split between expenses" @click="splitting = [transaction]"><IconArrowsSplit :size="16" /></button>
                                    <button v-if="canSplit(transaction) && !transaction.flow_id" type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Make ${transaction.merchant} a new expense`" title="New expense" @click="making = transaction"><IconPlus :size="16" /></button>
                                    <button
                                        v-if="!transaction.split"
                                        type="button"
                                        class="fin-icon-btn"
                                        :disabled="busy || !canApprove(transaction)"
                                        :aria-label="transaction.is_pending ? `Keep this choice for ${transaction.merchant}` : `Approve ${transaction.merchant}`"
                                        :title="transaction.is_pending ? 'Keep this choice for when it posts' : 'Approve'"
                                        @click="approve(transaction)"
                                    ><IconCheck :size="16" /></button>
                                    <button v-if="!isTransfer(transaction)" type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`${transaction.merchant} is a transfer`" title="Transfer" @click="send('transfer', idsOf(transaction))"><IconArrowsExchange :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Ignore ${transaction.merchant}`" title="Ignore" @click="send('ignore', idsOf(transaction))"><IconEyeOff :size="16" /></button>
                                </template>
                                <button v-else-if="!transaction.is_removed" type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Put ${transaction.merchant} back up for review`" title="Undo" @click="send('undo', transaction.match ? transaction.match.transactions.map((deposit) => deposit.id) : [transaction.id])"><IconArrowBackUp :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <MatchDepositsDialog :open="isMatching" :deposits="chosen" :incomes="incomes" :dues="duesOfChosen" @close="isMatching = false" @matched="selected = []" />

            <SplitChargeDialog :open="splitting.length > 0" :charges="splitting" :expenses="expenses" @close="splitting = []" @split="selected = []" />
            <MakeExpenseDialog :open="making !== null" :charge="making" @close="making = null" />

            <p v-if="has_banks" class="text-xs text-fin-grey-500">
                Transactions from {{ asDate(review_from) }} on are brought in.
                <template v-if="tab === 'review' && skips">{{ skips }} {{ skips === 1 ? 'bill is' : 'bills are' }} never looked for. <button type="button" class="underline" :disabled="busy" @click="visit('delete', '/finance/bill-skips')">Look for {{ skips === 1 ? 'it' : 'them' }} again</button></template>
            </p>
        </div>
    </FinShell>
</template>
