<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconChevronDown, IconPencil, IconPlus, IconRefresh, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import ActualInput from './ActualInput.vue';
import BalanceUpdateCorrection from './BalanceUpdateCorrection.vue';
import BalanceUpdateForm from './BalanceUpdateForm.vue';
import Card from './Card.vue';
import FlowForm from './FlowForm.vue';
import LineChart from './LineChart.vue';
import NeedWantMark from './NeedWantMark.vue';
import StatTile from './StatTile.vue';
import { asDate, colorOf, money, moneyExact, moneyShort, moneySigned } from '../lib/format';

/**
 * The month half of the glance page, below the year's card: the month's
 * income and expenses planned against what was recorded, a calendar of when
 * each lands, the cash on hand in the chosen accounts day by day, and the
 * month's balance updates. Every figure arrives finished from the server
 * (MonthGlanceBoard), as the page's `month_glance`.
 */
const props = defineProps({
    month: String,
    year: Number,
    label: String,
    is_current: Boolean,
    today: String,
    income: Array,
    expenses: Array,
    totals: Object,
    calendar: Object,
    // Loans refinanced this month.
    refinances: { type: Array, default: () => [] },
    cash: Object,
    balance_updates: Array,
    balance_sides: Array,
    accounts_inside: [Object, Array],
    // Balances from banks connected through Plaid, for this month's form.
    plaid_fills: { type: [Object, Array], default: () => ({}) },
    holdings: Array,
});

// The calendar, a week to a row from Sunday, the days before the 1st blank.
const weeks = computed(() => {
    const lead = new Date(`${props.month}-01T12:00:00`).getDay();
    const cells = [...Array(lead).fill(null), ...props.calendar.days];

    while (cells.length % 7) cells.push(null);

    return Array.from({ length: cells.length / 7 }, (_, index) => cells.slice(index * 7, index * 7 + 7));
});

const spreadPerDay = (direction) => props.calendar.spread.filter((row) => row.direction === direction).reduce((sum, row) => sum + row.per_day, 0);

const dayNumber = (date) => Number(date.slice(8));

// Cash on hand: one line per chosen account, by day of the month.
const cashSeries = computed(() => props.cash.accounts.map((account, index) => ({
    key: account.id,
    label: account.name,
    color: colorOf(index),
    points: account.series.map((day) => ({ x: dayNumber(day.date), y: day.balance })),
})));

const settings = ref({ account_ids: [...props.cash.selected], tax_payment_account_id: props.cash.tax_payment_account_id });

const saveSettings = () => {
    router.put('/finance/glance/settings', settings.value, { preserveScroll: true });
};

const toggleAccount = (id) => {
    const ids = settings.value.account_ids;

    settings.value.account_ids = ids.includes(id) ? ids.filter((other) => other !== id) : [...ids, id];
    saveSettings();
};

const sections = computed(() => [
    { key: 'income', title: 'Income', rows: props.income, direction: 'income' },
    { key: 'expenses', title: 'Expenses', rows: props.expenses, direction: 'expense' },
]);

/**
 * A tile led by what was recorded, with what was planned beneath it; until
 * anything is recorded, the plan leads. The household share, when there is
 * one, sits beside each figure in parentheses.
 */
const recordedTile = (actual, planned, actualHousehold = null, plannedHousehold = null, unreviewed = null) => {
    const household = (amount) => (amount === null ? '' : `(${money(amount)} household)`);
    const pending = unreviewed ? `· ${money(unreviewed)} unreviewed` : '';

    if (actual === null && !unreviewed) {
        return { value: money(planned), aside: household(plannedHousehold), hint: 'Planned · nothing recorded yet' };
    }

    return {
        value: money((actual ?? 0) + (unreviewed ?? 0)),
        aside: household(actualHousehold),
        hint: [`${money(planned)} planned`, household(plannedHousehold), pending].filter(Boolean).join(' '),
    };
};

// The household expense a row starts, when the row before it was in another.
const householdStarting = (rows, index) => {
    const household = rows[index].household;

    return household && household.id !== rows[index - 1]?.household?.id ? household : null;
};

// What each household's rows come to, planned and recorded, by its id.
const householdTotals = computed(() => {
    const totals = {};

    props.expenses.filter((row) => row.household).forEach((row) => {
        const total = (totals[row.household.id] ??= { planned: 0, actual: null, unreviewed: 0 });

        total.planned += row.planned;
        if (row.actual !== null) total.actual = (total.actual ?? 0) + row.actual;
        total.unreviewed += row.unreviewed ?? 0;
    });

    return totals;
});

// The Transactions page, on one tab, for this month.
const reviewHref = (tab) => `/finance/transactions?tab=${tab}&month=${props.month}`;

const varianceClass = (variance) => (variance === null ? 'text-fin-grey-400' : (variance >= 0 ? 'text-fin-green-600' : 'text-fin-red-600'));

// A day the month's one-off amounts start on: today in this month, else the 1st.
const oneOffDate = computed(() => (props.is_current ? props.today : `${props.month}-01`));

const form = ref({ open: false, flow: null, direction: 'expense' });
const addOneOff = (direction) => { form.value = { open: true, flow: null, direction }; };
const edit = (flow) => { form.value = { open: true, flow, direction: flow.direction }; };

const updating = ref(false);

// Balances can be updated for this month or one gone by, not one to come.
const isPast = computed(() => !props.is_current && props.month < props.today.slice(0, 7));
const canUpdateBalances = computed(() => props.is_current || isPast.value);
const opened = ref(null);
// The update whose figures are being corrected, in place of its list.
const correcting = ref(null);

// Only a one-off is removed from here: a recurring flow would go from every
// month, so that is done on Income & expenses.
const removeOneOff = (flow) => {
    if (window.confirm(`Remove ${flow.name}?`)) {
        router.delete(`/finance/flows/${flow.id}`, { preserveScroll: true });
    }
};

const removeUpdate = (update) => {
    if (window.confirm(`Remove the balance update of ${asDate(update.taken_at)}? The balances themselves stay as they are.`)) {
        router.delete(`/finance/glance/balance-updates/${update.id}`, { preserveScroll: true });
    }
};

const timeOf = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
</script>

<template>
    <section class="flex flex-col gap-5" :aria-label="label">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-semibold text-fin-black">{{ label }}</h2>
            <button v-if="canUpdateBalances" type="button" class="fin-btn fin-btn-primary" @click="updating = !updating"><IconRefresh :size="16" /> Quick balance update</button>
        </div>

        <div class="flex flex-col gap-5">
            <BalanceUpdateForm
                v-if="updating && canUpdateBalances" :key="month"
                :sides="balance_sides" :accounts-inside="accounts_inside" :month="isPast ? month : null" :label="label" :fills="isPast ? {} : plaid_fills"
                @close="updating = false"
            />

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile label="Income" v-bind="recordedTile(totals.actual_income, totals.planned_income)" />
                <StatTile label="Expenses" v-bind="recordedTile(totals.actual_expenses, totals.planned_expenses, totals.actual_household, totals.planned_household, totals.unreviewed_expenses)" />
                <StatTile feature label="Planned to keep" :value="moneySigned(totals.planned_net)" />
                <StatTile label="Recorded so far" :value="`${totals.tracked} of ${totals.rows}`" hint="Lines with an actual figure" />
            </div>

            <ul v-if="refinances.length" class="flex flex-col gap-2">
                <li v-for="refinance in refinances" :key="refinance.id" class="rounded-xl bg-fin-cream-100 px-4 py-3 text-sm text-fin-charcoal">
                    <span class="font-medium text-fin-black">{{ refinance.loan_name }} refinanced {{ asDate(refinance.closed_on, { month: 'short', day: 'numeric' }) }}.</span>
                    Payment {{ moneyExact(refinance.old_payment) }} → {{ moneyExact(refinance.payment) }} from {{ asDate(refinance.first_payment_on, { month: 'short', year: 'numeric' }) }}.
                    <template v-if="refinance.cash_out > 0">{{ money(refinance.cash_out) }} cash out<template v-if="refinance.account_name"> into {{ refinance.account_name }}</template>: borrowed, so it isn't counted as income.</template>
                </li>
            </ul>

            <Card title="Calendar" subtitle="When each amount lands. Anything without a day of its own is spread across the month, and counted in each day's total." flush>
                <div class="grid gap-0 xl:grid-cols-[1fr_16rem]">
                    <div class="overflow-x-auto border-t border-fin-grey-100">
                        <table class="w-full min-w-[42rem] table-fixed text-xs">
                            <thead>
                                <tr class="bg-fin-cream-50 text-fin-grey-500">
                                    <th v-for="day in ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']" :key="day" class="py-2 font-medium">{{ day }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(week, index) in weeks" :key="index">
                                    <td v-for="(day, column) in week" :key="column" class="h-28 border border-fin-grey-100 p-1.5 align-top" :class="{ 'bg-fin-cream-50/60': !day, 'bg-fin-green-50': day?.date === today }">
                                        <template v-if="day">
                                            <div class="flex items-baseline justify-between">
                                                <span class="font-semibold" :class="day.date === today ? 'text-fin-green-700' : 'text-fin-charcoal'">{{ dayNumber(day.date) }}</span>
                                                <span class="tabular-nums" :class="day.net >= 0 ? 'text-fin-green-600' : 'text-fin-red-600'" :title="`${moneyExact(day.income)} in, ${moneyExact(day.expenses)} out`">{{ moneySigned(Math.round(day.net)) }}</span>
                                            </div>
                                            <ul class="mt-1 flex flex-col gap-0.5">
                                                <li
                                                    v-for="(landing, at) in day.landings.slice(0, 3)" :key="at"
                                                    class="truncate rounded px-1 py-0.5"
                                                    :class="landing.direction === 'income' ? 'bg-fin-green-100 text-fin-green-700' : 'bg-fin-red-100 text-fin-red-600'"
                                                    :title="`${landing.name}: ${moneyExact(landing.amount)}`"
                                                >{{ moneyShort(landing.amount) }} {{ landing.name }}</li>
                                                <li v-if="day.landings.length > 3" class="px-1 text-fin-grey-500" :title="day.landings.slice(3).map((landing) => `${landing.name}: ${moneyExact(landing.amount)}`).join('\n')">+{{ day.landings.length - 3 }} more</li>
                                            </ul>
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="border-t border-fin-grey-100 px-5 py-4 xl:border-l">
                        <h3 class="text-sm font-semibold text-fin-black">Spread across the month</h3>
                        <p class="mt-1 text-xs text-fin-grey-500">
                            Give these a day and they land on it instead.
                            <template v-if="calendar.spread.length">{{ moneyExact(spreadPerDay('expense')) }} a day out<template v-if="spreadPerDay('income')">, {{ moneyExact(spreadPerDay('income')) }} in</template>.</template>
                        </p>
                        <p v-if="!calendar.spread.length" class="mt-3 text-sm text-fin-grey-500">Everything this month has a day.</p>
                        <ul class="mt-3 flex flex-col gap-1.5 text-sm">
                            <li v-for="row in calendar.spread" :key="row.name" class="flex justify-between gap-3">
                                <span class="truncate text-fin-charcoal">{{ row.name }}</span>
                                <span class="whitespace-nowrap tabular-nums" :class="row.direction === 'income' ? 'text-fin-green-600' : 'text-fin-grey-600'">{{ moneyExact(row.amount) }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </Card>

            <Card title="Cash on hand" subtitle="Each chosen account's balance at the end of each day, from what is paid into and out of it.">
                <div class="mb-4 flex flex-col gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="text-xs font-medium text-fin-grey-500">Accounts</span>
                        <button
                            v-for="account in cash.choices" :key="account.id" type="button"
                            class="rounded-full border px-3 py-1 text-xs"
                            :class="settings.account_ids.includes(account.id) ? 'border-fin-green-500 bg-fin-green-50 text-fin-green-700' : 'border-fin-grey-200 text-fin-grey-600 hover:border-fin-grey-300'"
                            :title="account.type_label"
                            @click="toggleAccount(account.id)"
                        >{{ account.name }}</button>
                    </div>
                    <label class="flex flex-wrap items-center gap-2 text-xs text-fin-grey-600">
                        Estimated tax payments come out of
                        <select v-model="settings.tax_payment_account_id" class="!w-auto" @change="saveSettings">
                            <option :value="null">No account</option>
                            <option v-for="account in cash.choices" :key="account.id" :value="account.id">{{ account.name }}</option>
                        </select>
                    </label>
                </div>

                <template v-if="cash.accounts.length">
                    <LineChart :series="cashSeries" :x-ticks="10" :from-zero="false" :format-x="(x) => `${label.split(' ')[0].slice(0, 3)} ${x}`" />

                    <div class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        <div v-for="account in cash.accounts" :key="account.id" class="rounded-xl border border-fin-grey-200 px-4 py-3 text-sm">
                            <p class="font-semibold text-fin-black">{{ account.name }}</p>
                            <p class="text-xs text-fin-grey-500">Walked from {{ account.from }}</p>
                            <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-xs">
                                <dt class="text-fin-grey-500">Lowest</dt><dd class="text-right tabular-nums text-fin-charcoal">{{ money(account.low.balance) }} · {{ asDate(account.low.date, { month: 'short', day: 'numeric' }) }}</dd>
                                <dt class="text-fin-grey-500">Highest</dt><dd class="text-right tabular-nums text-fin-charcoal">{{ money(account.high.balance) }} · {{ asDate(account.high.date, { month: 'short', day: 'numeric' }) }}</dd>
                                <dt class="text-fin-grey-500">Swing</dt><dd class="text-right tabular-nums text-fin-charcoal">{{ money(account.swing) }}</dd>
                                <dt class="text-fin-grey-500">Month's end</dt><dd class="text-right tabular-nums font-medium text-fin-black">{{ money(account.closing) }}</dd>
                            </dl>
                        </div>
                    </div>
                </template>
                <p v-else class="py-6 text-center text-sm text-fin-grey-500">Pick an account above — checking, say — to follow its balance through the month.</p>
            </Card>

            <div class="grid items-start gap-5 xl:grid-cols-2">
                <Card v-for="section in sections" :key="section.key" :title="section.title" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="addOneOff(section.direction)"><IconPlus :size="16" /> One-off</button>
                    </template>

                    <p v-if="!section.rows.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">Nothing this month.</p>

                    <div v-else class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">Line</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Planned</th>
                                    <th class="w-36 px-3 py-2.5 text-right font-medium">Actual</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Difference</th>
                                    <th class="px-3 py-2.5"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <template v-for="(row, index) in section.rows" :key="row.id">
                                    <tr v-if="householdStarting(section.rows, index)" class="border-y border-fin-grey-200 bg-fin-cream-50/60 text-xs">
                                        <td class="px-5 py-2 font-semibold text-fin-charcoal">{{ row.household.name }}</td>
                                        <td class="px-3 py-2 text-right font-medium text-fin-charcoal">{{ moneyExact(householdTotals[row.household.id].planned) }}</td>
                                        <td class="px-3 py-2 text-right font-medium text-fin-charcoal">
                                            {{ householdTotals[row.household.id].actual === null ? '—' : moneyExact(householdTotals[row.household.id].actual) }}
                                            <span v-if="householdTotals[row.household.id].unreviewed" class="block font-normal text-fin-gold-600">+ {{ moneyExact(householdTotals[row.household.id].unreviewed) }} unreviewed</span>
                                        </td>
                                        <td colspan="2"></td>
                                    </tr>
                                    <tr class="border-b border-fin-grey-100 last:border-0">
                                        <td class="py-2.5" :class="row.household ? 'pl-8 pr-5' : 'px-5'">
                                            <NeedWantMark v-if="section.key === 'expenses'" :essential="row.is_essential" class="mr-2" />
                                            <Link v-if="row.direction === 'expense' && row.flow && !row.flow.is_itemized" :href="`/finance/cashflow/expenses/${row.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ row.name }}</Link>
                                            <Link v-else-if="row.flow && row.direction === 'income' && row.flow.frequency !== 'once'" :href="`/finance/cashflow/incomes/${row.id}?year=${year}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ row.name }}</Link>
                                            <span v-else class="font-medium text-fin-black">{{ row.name }}</span>
                                            <!-- Past one-time pay is off Income & expenses, so its paycheck is reached from here. -->
                                            <Link v-if="row.flow?.frequency === 'once' && row.flow.has_paycheck" :href="`/finance/paychecks/${row.id}`" class="block text-xs text-fin-green-600 hover:underline">Taxes withheld</Link>
                                            <span class="block text-xs text-fin-grey-500">
                                                {{ row.category_label }}<template v-if="row.landings.length"> · {{ row.landings.map((landing) => asDate(landing.on, { month: 'short', day: 'numeric' })).join(', ') }}</template><template v-if="row.escrow"> · includes {{ moneyExact(row.escrow) }} escrow</template><template v-if="row.is_unplanned"> · unplanned</template><template v-else-if="row.flow?.frequency === 'once'"> · one-off</template>
                                            </span>
                                        </td>
                                        <td class="px-3 py-2.5 text-right text-fin-charcoal">{{ moneyExact(row.planned) }}</td>
                                        <td class="px-3 py-2.5">
                                            <Link v-if="row.is_unassigned" :href="reviewHref('review')" class="block text-right text-fin-gold-600 hover:underline" title="Charges with nothing guessed for them yet">{{ moneyExact(row.unreviewed) }} to place</Link>
                                            <Link v-else-if="row.transaction_count && row.actual !== null" :href="reviewHref(row.is_loan ? 'other' : 'approved')" class="block text-right text-fin-charcoal hover:underline" title="The total of its approved bank transactions; change them on Transactions">
                                                {{ moneyExact(row.actual) }}
                                                <span class="block text-xs text-fin-grey-500">{{ row.transaction_count }} {{ row.transaction_count === 1 ? 'transaction' : 'transactions' }}</span>
                                            </Link>
                                            <ActualInput v-else-if="!row.is_loan" :row="row" :month="month" />
                                            <span v-else-if="row.is_checked && row.actual === null" class="block text-right text-xs text-fin-grey-500" title="Counts once the payment is confirmed on Transactions">{{ row.unreviewed ? '' : 'Not seen yet' }}</span>
                                            <span v-else-if="row.actual === null" class="block text-right text-xs text-fin-grey-400" title="Paid on the loans; update their balances instead">—</span>
                                            <span v-else class="block text-right text-fin-charcoal" title="Paid on the loans, as planned">{{ moneyExact(row.actual) }}</span>
                                            <Link v-if="row.unreviewed && !row.is_unassigned" :href="reviewHref('review')" class="mt-0.5 block text-right text-xs text-fin-gold-600 hover:underline" title="Bank charges guessed to this and not yet approved: counted in the difference">+ {{ moneyExact(row.unreviewed) }} unreviewed</Link>
                                        </td>
                                        <td class="px-3 py-2.5 text-right font-medium" :class="varianceClass(row.variance)">{{ row.variance === null ? '—' : moneySigned(row.variance) }}</td>
                                        <td class="whitespace-nowrap px-3 py-2.5 text-right">
                                            <button v-if="row.flow" type="button" class="fin-icon-btn" :aria-label="`Edit ${row.name}`" @click="edit(row.flow)"><IconPencil :size="16" /></button>
                                            <button v-if="row.flow?.frequency === 'once'" type="button" class="fin-icon-btn" :aria-label="`Remove ${row.name}`" @click="removeOneOff(row.flow)"><IconTrash :size="16" /></button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </Card>
            </div>

            <Card title="Balance updates" :subtitle="balance_updates.length ? 'The latest is this month\'s net worth; the earlier ones are kept to look back on.' : 'None this month. A quick balance update saves one.'" flush>
                <ul v-if="balance_updates.length">
                    <li v-for="update in balance_updates" :key="update.id" class="border-t border-fin-grey-100">
                        <div class="flex items-center gap-3 px-5 py-2.5 text-sm">
                            <button type="button" class="fin-icon-btn" :aria-label="`Show the balances of ${asDate(update.taken_at)}`" :aria-expanded="opened === update.id" @click="opened = opened === update.id ? null : update.id">
                                <IconChevronDown :size="16" class="transition-transform" :class="{ '-rotate-90': opened !== update.id }" />
                            </button>
                            <span class="flex-1">
                                <span class="font-medium text-fin-black">{{ asDate(update.taken_at, { month: 'short', day: 'numeric' }) }}</span>
                                <span class="ml-1 text-xs text-fin-grey-500">{{ timeOf(update.taken_at) }}</span>
                                <span v-if="update.is_used" class="ml-2 rounded-full bg-fin-green-100 px-2 py-0.5 text-[11px] text-fin-green-700">In use</span>
                            </span>
                            <span class="tabular-nums text-fin-grey-600">{{ money(update.assets) }} − {{ money(update.liabilities) }} =</span>
                            <span class="w-28 text-right font-semibold tabular-nums text-fin-black">{{ money(update.net_worth) }}</span>
                            <button type="button" class="fin-icon-btn" :aria-label="`Correct the balance update of ${asDate(update.taken_at)}`" :aria-pressed="correcting === update.id" @click="correcting = correcting === update.id ? null : update.id"><IconPencil :size="16" /></button>
                            <button type="button" class="fin-icon-btn" :aria-label="`Remove the balance update of ${asDate(update.taken_at)}`" @click="removeUpdate(update)"><IconTrash :size="16" /></button>
                        </div>
                        <BalanceUpdateCorrection v-if="correcting === update.id" :key="update.id" :update="update" @close="correcting = null" />
                        <div v-else-if="opened === update.id" class="grid gap-x-8 gap-y-1 bg-fin-cream-50/60 px-14 py-3 text-xs sm:grid-cols-2">
                            <p v-for="(line, index) in update.lines" :key="index" class="flex justify-between gap-3">
                                <span class="flex items-center gap-1.5 text-fin-charcoal">
                                    {{ line.name }}
                                    <span v-if="line.is_changed" class="text-fin-green-600" title="Typed in this update">•</span>
                                </span>
                                <span class="tabular-nums" :class="line.side === 'liability' ? 'text-fin-red-600' : 'text-fin-grey-600'">{{ line.side === 'liability' ? '−' : '' }}{{ moneyExact(line.balance) }}</span>
                            </p>
                        </div>
                    </li>
                </ul>
            </Card>
        </div>

        <FlowForm
            :open="form.open" :flow="form.flow" :direction="form.direction" :holdings="holdings"
            :frequency="form.flow ? null : 'once'" :starts-on="form.flow ? null : oneOffDate"
            :category="form.flow || form.direction !== 'income' ? null : 'contract'"
            records-actual
            @close="form.open = false"
        />
    </section>
</template>
