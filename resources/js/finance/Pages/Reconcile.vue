<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconAlertTriangle, IconCircleCheck } from '@tabler/icons-vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Whether each account adds up over a month: what it started with, what its
 * transactions did to it, and so what it should hold, beside what it does.
 * Everything is worked out by ReconcileBoard; nothing is changed from here.
 */
const props = defineProps({
    month: String,
    // The months transactions are brought in for, newest first: { value: 'Y-m', label }.
    months: Array,
    review_from: String,
    // { id, name, type_label, is_owed, start, lines, expected, end, difference, unreviewed, ignored, state }.
    accounts: Array,
    // How many add up, of those that can be checked.
    reconciled: Number,
    checkable: Number,
});

const pickMonth = (event) => router.get('/finance/reconcile', { month: event.target.value }, { preserveScroll: true });
const day = (on) => asDate(on, { month: 'short', day: 'numeric' });
const signed = (value) => `${value < 0 ? '−' : '+'}${moneyExact(Math.abs(value))}`;
// Balance updates are corrected on their own month.
const glanceOf = (on) => `/finance/glance/${Number(on.slice(0, 4))}/${Number(on.slice(5, 7))}`;
</script>

<template>
    <FinShell title="Reconcile" subtitle="Each account's balance against what its transactions say it should be">
        <template #actions>
            <Link href="/finance/transactions" class="fin-btn fin-btn-quiet">Transactions</Link>
        </template>

        <div class="flex flex-col gap-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-fin-charcoal">
                    <template v-if="checkable"><span class="font-semibold text-fin-black">{{ reconciled }} of {{ checkable }}</span> {{ checkable === 1 ? 'account adds' : 'accounts add' }} up to the cent</template>
                    <template v-else>Nothing can be checked for this month yet</template>
                </p>
                <div class="fin-field">
                    <select :value="month" class="min-w-44" aria-label="Month" @change="pickMonth">
                        <option v-for="option in months" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                </div>
            </div>

            <p v-if="!accounts.length" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-8 text-center text-sm text-fin-grey-500">
                No accounts to reconcile. <Link href="/finance/connections" class="font-medium text-fin-green-700 underline">Connect a bank</Link> and match its accounts to your fleet.
            </p>

            <div class="grid items-start gap-4 lg:grid-cols-2">
                <Card v-for="account in accounts" :key="account.id" :title="account.name" :subtitle="account.is_owed ? `${account.type_label} · what is owed` : account.type_label">
                    <template #actions>
                        <span v-if="account.state === 'reconciled'" class="flex items-center gap-1 text-xs font-medium text-fin-green-700"><IconCircleCheck :size="16" /> Adds up</span>
                        <span v-else-if="account.state === 'off'" class="flex items-center gap-1 text-xs font-medium text-fin-red-600"><IconAlertTriangle :size="16" /> Off by {{ moneyExact(Math.abs(account.difference)) }}</span>
                    </template>

                    <dl class="flex flex-col gap-1.5 text-sm tabular-nums">
                        <div class="flex justify-between gap-4">
                            <dt class="text-fin-grey-600">{{ account.start ? `Balance on ${day(account.start.on)}` : 'Starting balance' }}</dt>
                            <dd class="text-fin-charcoal">{{ account.start ? moneyExact(account.start.amount) : 'Not recorded' }}</dd>
                        </div>
                        <div v-for="line in account.lines" :key="line.label" class="flex justify-between gap-4">
                            <dt class="text-fin-grey-600">{{ line.label }}</dt>
                            <dd class="text-fin-charcoal">{{ signed(line.amount) }}</dd>
                        </div>
                        <div v-if="account.expected !== null" class="flex justify-between gap-4 border-t border-fin-grey-200 pt-1.5">
                            <dt class="text-fin-grey-600">Should be</dt>
                            <dd class="font-medium text-fin-black">{{ moneyExact(account.expected) }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-fin-grey-600">{{ account.end ? `${account.end.is_bank ? 'The bank says' : 'Balance recorded'}, ${day(account.end.on)}` : 'Balance at the end' }}</dt>
                            <dd class="font-medium text-fin-black">{{ account.end ? moneyExact(account.end.amount) : 'Not recorded' }}</dd>
                        </div>
                        <div v-if="account.state === 'value' && account.difference" class="flex justify-between gap-4">
                            <dt class="text-fin-grey-600">Change in value, and anything paid in elsewhere</dt>
                            <dd class="text-fin-charcoal">{{ signed(account.difference) }}</dd>
                        </div>
                    </dl>

                    <p v-if="account.state === 'off'" class="mt-3 text-xs text-fin-grey-600">
                        {{ signed(account.difference) }} is unexplained. If the {{ day(account.start.on) }} balance was entered wrong, <Link :href="glanceOf(account.start.on)" class="font-medium text-fin-green-700 underline">correct that balance update</Link>.
                    </p>
                    <p v-if="account.unreviewed || account.ignored" class="mt-3 flex flex-wrap gap-x-3 text-xs text-fin-grey-500">
                        <Link v-if="account.unreviewed" :href="`/finance/transactions?tab=review&month=${month}`" class="font-medium text-fin-gold-600 underline">{{ account.unreviewed }} still to review</Link>
                        <span v-if="account.ignored">{{ account.ignored.count }} ignored, {{ signed(account.ignored.amount) }}, included above</span>
                    </p>
                </Card>
            </div>

            <p v-if="accounts.length" class="text-xs text-fin-grey-500">
                Transactions are brought in from {{ asDate(review_from) }}, so months before that can't be checked. A bank gives only the balance of an investment account, not what happened in it.
            </p>
        </div>
    </FinShell>
</template>
