<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowLeft, IconCreditCardOff } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import { asDate, money, moneyExact, percent } from '../lib/format';

/**
 * Which card each expense earns the most on, across every card. A card's own
 * page has the same for that card alone. Every figure is
 * CardBoard::overview()'s, caps counted.
 */
const props = defineProps({
    summary: Object,
    cards: Array,
    // On a card already, and better on another or in another category.
    moves: Array,
    // On no card.
    additions: Array,
    // On a card, with nothing better.
    settled: Array,
    // Said to be unable to go on a card.
    excluded: Array,
});

const view = ref('more');
const views = computed(() => [
    { key: 'more', label: 'Could earn more', count: props.moves.length + props.additions.length },
    { key: 'settled', label: 'On their best card', count: props.settled.length },
    { key: 'excluded', label: 'Can\'t go on a card', count: props.excluded.length },
]);

const groups = computed(() => [
    { key: 'moves', title: 'Move to a better card', hint: 'On a card already, but it could earn more.', rows: props.moves },
    { key: 'additions', title: 'Put on a card', hint: 'Not on a card, so earning nothing.', rows: props.additions },
].filter((group) => group.rows.length));
const gainOf = (rows) => rows.reduce((sum, row) => sum + row.annual_gain, 0);

const ratesOf = (card) => [
    card.cashback_rate === null ? null : `${percent(card.cashback_rate)} on everything`,
    ...card.rewards.map((reward) => `${percent(reward.rate)} ${reward.name}`),
].filter(Boolean).join(' · ');

// "3% in Dining", or after its cap, "2.7% in Groceries, past its cap".
const rate = (value, category, isCapped) => `${percent(value)}${category ? ` in ${category}` : ''}${isCapped ? ', past its cap' : ''}`;
const placeOf = (row) => [row.category_label, row.part_of].filter(Boolean).join(' · ');

// The bank has every charge for it on the suggested card: only the plan is behind.
const isChargedThere = (row) => !row.is_on_card && Boolean(row.evidence?.is_all_here);
const actionFor = (row) => {
    if (row.is_on_card) return 'Switch category';

    return row.card_name ? 'Move' : 'Charge to it';
};

// The expense being changed, so a second click can't send another.
const busy = ref(null);
const options = (id) => ({ preserveScroll: true, onStart: () => { busy.value = id; }, onFinish: () => { busy.value = null; } });
const charge = (row) => router.post(`/finance/fleet/${row.best_card_id}/charges`, { flow_id: row.flow_id }, options(row.flow_id));
const exclude = (row) => router.post(`/finance/flows/${row.flow_id}/card-exclusion`, {}, options(row.flow_id));
const bringBack = (row) => router.delete(`/finance/flows/${row.id}/card-exclusion`, options(row.id));
</script>

<template>
    <FinShell title="Card rewards" subtitle="Which card each expense earns the most on.">
        <template #actions>
            <Link href="/finance/cashflow" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Income &amp; expenses</Link>
        </template>

        <EmptyState v-if="!cards.length" title="No credit cards yet" body="Add a card to your fleet with its cashback rates, and this page says what to charge to it.">
            <Link href="/finance/fleet" class="fin-btn fin-btn-primary">Go to Fleet</Link>
        </EmptyState>

        <div v-else class="flex flex-col gap-5">
            <Card flush>
                <dl class="grid gap-x-8 gap-y-5 p-5 sm:grid-cols-3">
                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">Cashback now</dt>
                        <dd class="mt-0.5 text-2xl font-semibold tracking-tight text-fin-black">{{ money(summary.annual_cashback) }}<span class="text-sm font-medium text-fin-grey-500">/yr</span></dd>
                        <dd class="text-xs text-fin-grey-500">{{ summary.effective_rate === null ? 'Nothing is charged to a card' : `${percent(summary.effective_rate)} back on what is charged to cards` }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">On the best cards</dt>
                        <dd class="mt-0.5 text-2xl font-semibold tracking-tight text-fin-green-600">{{ money(summary.annual_cashback + summary.annual_gain) }}<span class="text-sm font-medium text-fin-grey-500">/yr</span></dd>
                        <dd class="text-xs text-fin-grey-500">{{ summary.annual_gain ? `Up to ${money(summary.annual_gain)} more` : 'Everything is where it earns the most' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-medium text-fin-grey-500">Not on a card</dt>
                        <dd class="mt-0.5 text-2xl font-semibold tracking-tight text-fin-black">{{ money(summary.uncharged) }}<span class="text-sm font-medium text-fin-grey-500">/mo</span></dd>
                        <dd class="text-xs text-fin-grey-500">Of {{ money(summary.chargeable) }} a month that could be</dd>
                    </div>
                </dl>

                <div class="relative overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                <th class="px-5 py-2.5 font-medium">Card</th>
                                <th class="px-3 py-2.5 text-right font-medium">Charged a month</th>
                                <th class="px-3 py-2.5 text-right font-medium">Back</th>
                                <th class="px-5 py-2.5 text-right font-medium">Cashback a year</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="card in cards" :key="card.id" class="border-b border-fin-grey-100 last:border-0">
                                <td class="min-w-52 px-5 py-3">
                                    <Link :href="`/finance/fleet/${card.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ card.name }}</Link>
                                    <span v-if="ratesOf(card)" class="block text-xs text-fin-grey-500">{{ ratesOf(card) }}</span>
                                    <span v-else class="block text-xs text-fin-gold-600">No cashback rate set, so nothing is suggested for it. Add one on its page.</span>
                                    <span v-for="cap in card.over_caps" :key="cap.id" class="block text-xs text-fin-gold-600">{{ cap.name }} is past its {{ money(cap.annual_cap) }} a year cap: the rest earns {{ percent(card.cashback_rate ?? 0) }}</span>
                                </td>
                                <td class="px-3 py-3 text-right text-fin-charcoal">{{ money(card.monthly_spend) }}</td>
                                <td class="px-3 py-3 text-right text-fin-charcoal">{{ percent(card.effective_rate) }}</td>
                                <td class="px-5 py-3 text-right font-medium text-fin-black">{{ money(card.annual_cashback) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <Card title="Expenses" subtitle="Loan payments aren't listed. Moving one here changes your plan: change the card with whoever charges you too." flush>
                <template #actions>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="item in views" :key="item.key" type="button" class="fin-pill" :aria-pressed="view === item.key" @click="view = item.key">{{ item.label }} · {{ item.count }}</button>
                    </div>
                </template>

                <template v-if="view === 'more'">
                    <p v-if="!groups.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">Nothing would earn more on another card right now.</p>
                    <div v-else class="relative overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">Expense</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Per month</th>
                                    <th class="px-3 py-2.5 font-medium">Now</th>
                                    <th class="px-3 py-2.5 font-medium">Best card</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Gain</th>
                                    <th class="px-5 py-2.5"><span class="sr-only">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody v-for="group in groups" :key="group.key" class="border-b border-fin-grey-100 last:border-0">
                                <tr class="border-b border-fin-grey-100 bg-fin-cream-50">
                                    <th scope="rowgroup" colspan="4" class="px-5 py-2.5 text-left font-semibold text-fin-black">{{ group.title }} <span class="ml-1 text-xs font-normal text-fin-grey-500">{{ group.hint }}</span></th>
                                    <td class="px-3 py-2.5 text-right font-semibold whitespace-nowrap text-fin-green-600">+{{ money(gainOf(group.rows)) }}/yr</td>
                                    <td />
                                </tr>
                                <tr v-for="row in group.rows" :key="row.flow_id" class="border-b border-fin-grey-100 last:border-0">
                                    <td class="min-w-52 px-5 py-3">
                                        <span class="font-medium text-fin-black">{{ row.name }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ placeOf(row) }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-right whitespace-nowrap text-fin-charcoal">{{ moneyExact(row.monthly_amount) }}</td>
                                    <td class="px-3 py-3 text-fin-charcoal">
                                        {{ row.card_name ?? row.evidence?.paid_from ?? row.account_name ?? 'Not set' }}
                                        <span class="block text-xs text-fin-grey-500">{{ row.card_name ? rate(row.percent, row.reward_name, row.is_capped) : 'Earns nothing' }}</span>
                                    </td>
                                    <td class="px-3 py-3">
                                        <span class="font-medium text-fin-black">{{ row.best_card_name }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ rate(row.best_percent, row.best_reward_name, row.best_is_capped) }}</span>
                                        <span v-if="isChargedThere(row)" class="block text-xs text-fin-green-700">Already charged there, last {{ asDate(row.evidence.last_on, { month: 'short', day: 'numeric' }) }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-right font-medium whitespace-nowrap text-fin-green-600">+{{ money(row.annual_gain) }}/yr</td>
                                    <td class="py-2 pr-5 pl-3">
                                        <div class="flex items-center justify-end gap-1 whitespace-nowrap">
                                            <button type="button" class="fin-btn fin-btn-quiet py-1" :disabled="busy !== null" :aria-label="`${actionFor(row)}: ${row.name}, ${row.best_card_name}`" @click="charge(row)">{{ actionFor(row) }}</button>
                                            <button v-if="!row.card_name" type="button" class="fin-icon-btn" :disabled="busy !== null" title="Can't go on a card" :aria-label="`${row.name}: can't go on a card`" @click="exclude(row)"><IconCreditCardOff :size="16" /></button>
                                            <!-- Keeps the buttons above and below in line. -->
                                            <span v-else class="w-[1.875rem]" aria-hidden="true" />
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <template v-else-if="view === 'settled'">
                    <p v-if="!settled.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">Nothing yet.</p>
                    <div v-else class="relative overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 font-medium">Expense</th>
                                    <th class="px-3 py-2.5 text-right font-medium">Per month</th>
                                    <th class="px-3 py-2.5 font-medium">Card</th>
                                    <th class="px-5 py-2.5 text-right font-medium">Cashback</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in settled" :key="row.id" class="border-b border-fin-grey-100 last:border-0">
                                    <td class="min-w-52 px-5 py-3">
                                        <span class="font-medium text-fin-black">{{ row.name }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ placeOf(row) }}</span>
                                    </td>
                                    <td class="px-3 py-3 text-right whitespace-nowrap text-fin-charcoal">{{ moneyExact(row.monthly_amount) }}</td>
                                    <td class="px-3 py-3 text-fin-charcoal">
                                        {{ row.card_name }}
                                        <span class="block text-xs text-fin-grey-500">{{ rate(row.effective_percent, row.card_reward_name, row.is_capped) }}</span>
                                    </td>
                                    <td class="px-5 py-3 text-right font-medium whitespace-nowrap text-fin-black">{{ money(row.annual_cashback) }}/yr</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <template v-else>
                    <p v-if="!excluded.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None. Mark one here when it can't be paid by card, or the fee for doing so is more than the cashback.</p>
                    <ul v-else>
                        <li v-for="row in excluded" :key="row.id" class="flex items-center gap-4 border-t border-fin-grey-100 px-5 py-3 text-sm">
                            <span class="min-w-0 flex-1">
                                <span class="font-medium text-fin-black">{{ row.name }}</span>
                                <span class="block text-xs text-fin-grey-500">{{ placeOf(row) }}</span>
                            </span>
                            <span class="whitespace-nowrap text-fin-charcoal">{{ moneyExact(row.monthly_amount) }}</span>
                            <button type="button" class="font-medium text-fin-green-600 hover:underline" :disabled="busy !== null" :aria-label="`Bring back ${row.name}`" @click="bringBack(row)">Bring back</button>
                        </li>
                    </ul>
                </template>
            </Card>
        </div>
    </FinShell>
</template>
