<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowBackUp, IconArrowsExchange, IconCheck, IconEyeOff, IconLink, IconReceipt } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import FinShell from '../Components/FinShell.vue';
import FlowPicker from '../Components/FlowPicker.vue';
import MatchDepositsDialog from '../Components/MatchDepositsDialog.vue';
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
    // By day, what each income was due around then: { id, amount, payday? }, largest first.
    dues: Object,
    // Deposits that add up to several incomes: { ids, flow_ids, total }.
    suggestions: Array,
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
const selected = ref([]);

watch(() => props.transactions, (transactions) => {
    picks.value = Object.fromEntries(transactions.map((transaction) => [transaction.id, transaction.flow_id]));
    selected.value = selected.value.filter((id) => transactions.some((transaction) => transaction.id === id && transaction.status === 'unreviewed'));
}, { immediate: true });

const isReviewing = computed(() => ['review', 'deposits'].includes(props.tab));
// Still to decide about; a confirmed deposit can only be undone.
const isOpen = (transaction) => isReviewing.value && transaction.status === 'unreviewed';
const choicesFor = (transaction) => (transaction.amount < 0 && transaction.guessed_as !== 'expense' ? [...props.incomes, ...props.expenses] : props.expenses);
const open = computed(() => props.transactions.filter(isOpen));
const allSelected = computed({
    get: () => open.value.length > 0 && selected.value.length === open.value.length,
    set: (on) => { selected.value = on ? open.value.map((transaction) => transaction.id) : []; },
});

// Deposits confirmed together are one row, where the first of them would be.
const rows = computed(() => {
    const seen = new Set();

    return props.transactions.filter(({ match }) => !match || (!seen.has(match.id) && seen.add(match.id)));
});

const busy = ref(false);
const send = (action, ids, flowId = null) => {
    router.post('/finance/transactions/review', { action, ids, ...(flowId ? { flow_id: flowId } : {}) }, {
        preserveScroll: true,
        onStart: () => { busy.value = true; },
        onFinish: () => { busy.value = false; },
    });
};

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
const accept = ({ ids, flow_ids: flowIds }) => router.post('/finance/transactions/match', { ids, flow_ids: flowIds }, {
    preserveScroll: true,
    onStart: () => { busy.value = true; },
    onFinish: () => { busy.value = false; },
});

// Approves one row: as guessed, or moved to what was picked on it.
const approve = (transaction) => send('approve', [transaction.id], picks.value[transaction.id] !== transaction.flow_id ? picks.value[transaction.id] : null);

const amountOf = (transaction) => (transaction.amount < 0 ? `+${moneyExact(-transaction.amount)}` : moneyExact(transaction.amount));
const guessLabel = (transaction) => ({ transfer: 'Transfer', ignored: 'Ignore' })[transaction.guessed_as] ?? null;
const statusLabel = (transaction) => (transaction.is_removed ? 'Withdrawn by the bank' : ({ transfer: 'Transfer', ignored: 'Ignored' })[transaction.status] ?? (props.tab === 'deposits' ? 'Confirmed' : null));
</script>

<template>
    <FinShell title="Transactions" subtitle="What your banks report, guessed and counted as it comes in, made official as you approve it">
        <template #actions>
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

            <div v-if="isReviewing && selected.length" class="flex flex-wrap items-center gap-2 rounded-xl bg-fin-green-50 px-4 py-2 text-sm">
                <span class="font-medium text-fin-black">{{ selected.length }} selected</span>
                <button type="button" class="fin-btn fin-btn-primary" :disabled="busy" @click="send('approve', selected)"><IconCheck :size="16" /> Approve as guessed</button>
                <button v-if="canMatch" type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="isMatching = true"><IconLink :size="16" /> Match together</button>
                <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="send('transfer', selected)"><IconArrowsExchange :size="16" /> Transfers</button>
                <button type="button" class="fin-btn fin-btn-quiet" :disabled="busy" @click="send('ignore', selected)"><IconEyeOff :size="16" /> Ignore</button>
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
                    <tbody>
                        <tr v-if="!transactions.length">
                            <td colspan="6" class="px-5 py-8 text-center text-fin-grey-500">
                                {{ tab === 'review' ? 'Nothing to review. New transactions arrive with each refresh.' : 'Nothing here.' }}
                            </td>
                        </tr>
                        <tr v-for="transaction in rows" :key="transaction.id" class="border-b border-fin-grey-100 align-top last:border-0" :class="{ 'text-fin-grey-500': transaction.is_pending || transaction.is_removed }">
                            <td v-if="isReviewing" class="px-4 py-2.5"><input v-if="isOpen(transaction)" v-model="selected" type="checkbox" :value="transaction.id" :aria-label="`Select ${transaction.merchant}`"></td>
                            <td class="whitespace-nowrap px-4 py-2.5 text-fin-charcoal">{{ asDate(transaction.on, { month: 'short', day: 'numeric' }) }}</td>
                            <td class="px-3 py-2.5">
                                <span class="font-medium text-fin-black">{{ transaction.merchant }}</span>
                                <span v-if="transaction.is_pending" class="ml-1.5 rounded-full bg-fin-grey-100 px-2 py-0.5 text-xs text-fin-grey-600">Pending</span>
                                <span v-if="transaction.match" class="block text-xs text-fin-grey-500">
                                    {{ transaction.match.transactions.map((deposit) => `${asDate(deposit.on, { month: 'short', day: 'numeric' })} ${moneyExact(-deposit.amount)}`).join(' + ') }}
                                </span>
                                <span v-else class="block text-xs text-fin-grey-500">{{ transaction.account }}<template v-if="transaction.name !== transaction.merchant"> · {{ transaction.name }}</template></span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums" :class="transaction.amount < 0 ? 'text-fin-green-700' : 'text-fin-charcoal'">{{ transaction.match ? `+${moneyExact(transaction.match.received)}` : amountOf(transaction) }}</td>
                            <td class="min-w-60 px-3 py-2.5">
                                <template v-if="isOpen(transaction)">
                                    <FlowPicker
                                        v-model="picks[transaction.id]"
                                        class="max-w-80"
                                        :choices="choicesFor(transaction)"
                                        :dues="transaction.amount < 0 ? dues[transaction.on] : []"
                                        :placeholder="guessLabel(transaction) ?? 'Not known yet'"
                                        :label="`What ${transaction.merchant} was for`"
                                    />
                                    <span v-if="transaction.guess_reason" class="mt-1 block text-xs text-fin-grey-500">{{ transaction.guess_reason }}</span>
                                    <span v-if="transaction.differs" class="mt-1 block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.expected) }}, got {{ moneyExact(-transaction.amount) }}</span>
                                    <span v-else-if="transaction.expected" class="mt-1 block text-xs text-fin-green-700">As expected</span>
                                </template>
                                <template v-else-if="transaction.match">
                                    <span v-for="line in transaction.match.lines" :key="line.name" class="flex justify-between gap-4 text-fin-charcoal"><span>{{ line.name }}</span><span class="tabular-nums">{{ moneyExact(line.amount) }}</span></span>
                                    <span v-if="transaction.match.differs" class="block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.match.expected) }}, got {{ moneyExact(transaction.match.received) }}</span>
                                    <span v-else class="block text-xs text-fin-grey-500">Confirmed together</span>
                                </template>
                                <template v-else>
                                    <span class="text-fin-charcoal">{{ transaction.flow_name ?? '—' }}</span>
                                    <span v-if="transaction.differs" class="block text-xs font-medium text-fin-red-600">Expected {{ moneyExact(transaction.expected) }}, got {{ moneyExact(-transaction.amount) }}</span>
                                    <span v-if="statusLabel(transaction)" class="block text-xs" :class="transaction.is_removed ? 'text-fin-red-600' : 'text-fin-grey-500'">{{ statusLabel(transaction) }}</span>
                                </template>
                            </td>
                            <td class="whitespace-nowrap px-4 py-2.5 text-right">
                                <template v-if="isOpen(transaction)">
                                    <button
                                        type="button"
                                        class="fin-icon-btn"
                                        :disabled="busy || !picks[transaction.id]"
                                        :aria-label="transaction.is_pending ? `Keep this choice for ${transaction.merchant}` : `Approve ${transaction.merchant}`"
                                        :title="transaction.is_pending ? 'Keep this choice for when it posts' : 'Approve'"
                                        @click="approve(transaction)"
                                    ><IconCheck :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`${transaction.merchant} is a transfer`" title="Transfer" @click="send('transfer', [transaction.id])"><IconArrowsExchange :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Ignore ${transaction.merchant}`" title="Ignore" @click="send('ignore', [transaction.id])"><IconEyeOff :size="16" /></button>
                                </template>
                                <button v-else-if="!transaction.is_removed" type="button" class="fin-icon-btn" :disabled="busy" :aria-label="`Put ${transaction.merchant} back up for review`" title="Undo" @click="send('undo', transaction.match ? transaction.match.transactions.map((deposit) => deposit.id) : [transaction.id])"><IconArrowBackUp :size="16" /></button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <MatchDepositsDialog :open="isMatching" :deposits="chosen" :incomes="incomes" :dues="duesOfChosen" @close="isMatching = false" @matched="selected = []" />

            <p v-if="has_banks" class="text-xs text-fin-grey-500">Transactions from {{ asDate(review_from) }} on are brought in.</p>
        </div>
    </FinShell>
</template>
