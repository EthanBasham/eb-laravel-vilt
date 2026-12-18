<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { IconArrowRight, IconBulb, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import BarList from '../Components/BarList.vue';
import Card from '../Components/Card.vue';
import EmptyState from '../Components/EmptyState.vue';
import FinShell from '../Components/FinShell.vue';
import FlowForm from '../Components/FlowForm.vue';
import FlowTable from '../Components/FlowTable.vue';
import StatTile from '../Components/StatTile.vue';
import TransferForm from '../Components/TransferForm.vue';
import { money, moneyExact, moneySigned, percent } from '../lib/format';

const props = defineProps({
    income: Array,
    expenses: Array,
    cashflow: Object,
    income_by_category: Array,
    expenses_by_category: Array,
    holdings: Array,
    transfers: Array,
    // Each card's spend and cashback, and expenses that would earn more
    // elsewhere (CardBoard::summary); null with no card.
    card_rewards: { type: Object, default: null },
});

const form = ref({ open: false, flow: null, direction: 'income', category: null });
const add = (direction) => { form.value = { open: true, flow: null, direction, category: null }; };
const edit = (flow) => { form.value = { open: true, flow, direction: flow.direction, category: null }; };

// Automated transfers. They need two accounts to run between.
const transferForm = ref({ open: false, transfer: null });
const canTransfer = computed(() => (usePage().props.accounts ?? []).length > 1);
const nextOrder = computed(() => Math.max(0, ...props.transfers.map((transfer) => transfer.sort_order)) + 1);

const removeTransfer = (transfer) => {
    if (window.confirm(`Remove ${transfer.name}?`)) {
        router.delete(`/finance/transfers/${transfer.id}`, { preserveScroll: true });
    }
};

// What a transfer moves, in a line: "Everything above $6,000", "$300 a month".
const moves = (transfer) => {
    const limit = transfer.amount === null ? '' : `, at most ${money(transfer.amount)} a month`;

    if (transfer.kind === 'fixed') return `${money(transfer.amount)} a month`;
    if (transfer.kind === 'top_up') return `Refills the destination to ${money(transfer.keep_balance)}${limit}`;

    return `Everything above ${money(transfer.keep_balance)}${limit}`;
};
</script>

<template>
    <FinShell title="Income & expenses" subtitle="Everything that comes in or goes out on a schedule — a salary, an hourly contract, a pension that has not started yet, a streaming subscription.">
        <template #actions>
            <button type="button" class="fin-btn fin-btn-quiet" @click="add('expense')"><IconPlus :size="16" /> Expense</button>
            <button type="button" class="fin-btn fin-btn-primary" @click="add('income')"><IconPlus :size="16" /> Income</button>
        </template>

        <EmptyState v-if="!income.length && !expenses.length" title="No income or expenses yet" body="Add a paycheque and a few bills, and the glance pages, the overview and the retirement tools all start to have something to say.">
            <button type="button" class="fin-btn fin-btn-primary" @click="add('income')"><IconPlus :size="16" /> Add income</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="add('expense')"><IconPlus :size="16" /> Add an expense</button>
        </EmptyState>

        <div v-else class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile label="Monthly income" :value="money(cashflow.income)" hint="Before tax" />
                <StatTile label="Estimated tax" :value="money(cashflow.taxes)" :hint="`${percent(cashflow.tax_rate, 1)} of income, by how each is taxed`" />
                <StatTile label="Monthly expenses" :value="money(cashflow.expenses)" />
                <StatTile
                    feature label="Left each month" :value="moneySigned(cashflow.net)"
                    :hint="`${percent(cashflow.savings_rate, 1)} savings rate, after tax`"
                />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-3">
                <div class="flex flex-col gap-5 xl:col-span-2">
                    <Card title="Income" subtitle="One-time amounts, and anything that has not started yet, are listed but not in the monthly totals. Each property is one line, itemised on its page, and each bucket of one-time incomes is one line too." flush>
                        <template #actions>
                            <button type="button" class="fin-btn fin-btn-quiet" @click="form = { open: true, flow: null, direction: 'income', category: 'bucket' }"><IconPlus :size="16" /> Income bucket</button>
                        </template>
                        <p v-if="!income.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">No income yet.</p>
                        <FlowTable v-else :flows="income" show-take-home @edit="edit" />
                    </Card>

                    <Card title="Expenses" subtitle="Household expenses are one line here. Itemise them on their own page, or leave them as one estimate. Each property is one line too, its loan payments included." flush>
                        <template #actions>
                            <button v-if="!expenses.some((flow) => flow.is_itemized)" type="button" class="fin-btn fin-btn-quiet" @click="form = { open: true, flow: null, direction: 'expense', category: 'household' }"><IconPlus :size="16" /> Household expenses</button>
                        </template>
                        <p v-if="!expenses.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">No expenses yet.</p>
                        <FlowTable v-else :flows="expenses" @edit="edit" />
                    </Card>

                    <Card title="Automated transfers" subtitle="What happens to left-over money each month, in order. They run in Outlooks, where each account's balance is walked forward." flush>
                        <template #actions>
                            <button type="button" class="fin-btn fin-btn-quiet" :disabled="!canTransfer" :title="canTransfer ? '' : 'Needs two accounts in your fleet'" @click="transferForm = { open: true, transfer: null }"><IconPlus :size="16" /> Transfer</button>
                        </template>

                        <p v-if="!transfers.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">
                            None yet. Say which account an income is paid into and an expense is paid from — edit one to choose — then add a transfer to sweep what is left into savings, overpay a debt, or keep a cushion topped up.
                        </p>

                        <ol v-else>
                            <li v-for="transfer in transfers" :key="transfer.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-fin-grey-100 px-5 py-3 text-sm" :class="{ 'opacity-55': !transfer.is_active }">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-fin-cream-200 text-xs font-semibold text-fin-charcoal" :title="`Runs ${transfer.sort_order} in the order`">{{ transfer.sort_order }}</span>
                                <span class="min-w-48 flex-1">
                                    <span class="font-medium text-fin-black">{{ transfer.name }}</span>
                                    <span v-if="!transfer.is_active" class="ml-2 rounded-full bg-fin-grey-100 px-2 py-0.5 text-[11px] text-fin-grey-600">Paused</span>
                                    <span class="flex flex-wrap items-center gap-1.5 text-xs text-fin-grey-500">{{ transfer.from_name }} <IconArrowRight :size="12" /> {{ transfer.to_name }}</span>
                                </span>
                                <span class="text-fin-charcoal">{{ moves(transfer) }}</span>
                                <span class="whitespace-nowrap">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${transfer.name}`" @click="transferForm = { open: true, transfer }"><IconPencil :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove ${transfer.name}`" @click="removeTransfer(transfer)"><IconTrash :size="16" /></button>
                                </span>
                            </li>
                        </ol>
                    </Card>
                </div>

                <div class="flex flex-col gap-5">
                    <Card v-if="income_by_category.length" title="Where it comes from" subtitle="Per month, by category.">
                        <BarList :items="income_by_category" />
                    </Card>
                    <Card v-if="expenses_by_category.length" title="Where it goes" subtitle="Per month, by category.">
                        <BarList :items="expenses_by_category" color="var(--color-fin-chart-2)" />
                    </Card>
                    <Card v-if="card_rewards" title="Card rewards" :subtitle="card_rewards.monthly_spend ? `${money(card_rewards.monthly_spend)} a month charged to cards, ${card_rewards.effective_rate === null ? '' : percent(card_rewards.effective_rate)} back.` : 'Choose a card under Paid from on an expense to earn its cashback.'" flush>
                        <div class="border-t border-fin-grey-100 px-5 py-4">
                            <p class="text-2xl font-semibold tracking-tight text-fin-green-600">{{ money(card_rewards.annual_cashback) }}<span class="ml-1 text-sm font-normal text-fin-grey-500">a year</span></p>
                            <p class="text-xs text-fin-grey-500">{{ moneyExact(card_rewards.monthly_cashback) }} a month, at today's spending</p>
                        </div>
                        <ul>
                            <li v-for="card in card_rewards.cards" :key="card.id" class="flex items-center gap-3 border-t border-fin-grey-100 px-5 py-3 text-sm">
                                <span class="min-w-0 flex-1">
                                    <Link :href="`/finance/fleet/${card.id}`" class="font-medium text-fin-black hover:text-fin-green-600 hover:underline">{{ card.name }}</Link>
                                    <span class="block text-xs text-fin-grey-500">
                                        {{ money(card.monthly_spend) }} a month<template v-if="card.effective_rate !== null"> · {{ percent(card.effective_rate) }} back</template>
                                        · {{ card.is_autopaid ? 'Autopay' : 'No autopay' }}
                                    </span>
                                </span>
                                <span class="font-medium text-fin-green-600">{{ moneyExact(card.monthly_cashback) }}<span class="text-xs font-normal text-fin-grey-500">/mo</span></span>
                            </li>
                        </ul>
                        <div v-if="card_rewards.suggestions.length" class="border-t border-fin-grey-100 px-5 py-4">
                            <p class="mb-2 flex items-center gap-1.5 text-xs font-medium text-fin-grey-600"><IconBulb :size="14" class="text-fin-gold-600" aria-hidden="true" /> Could earn more</p>
                            <ul class="flex flex-col gap-2 text-xs">
                                <li v-for="suggestion in card_rewards.suggestions" :key="suggestion.flow_id" class="flex justify-between gap-3">
                                    <span class="text-fin-charcoal">
                                        {{ suggestion.name }} on {{ suggestion.best_card_name }}<template v-if="suggestion.best_reward_name"> ({{ suggestion.best_reward_name }})</template>
                                        <span class="block text-fin-grey-500">{{ percent(suggestion.percent) }} → {{ percent(suggestion.best_percent) }}</span>
                                    </span>
                                    <span class="whitespace-nowrap font-medium text-fin-green-600">+{{ money(suggestion.annual_gain) }}/yr</span>
                                </li>
                            </ul>
                        </div>
                    </Card>
                </div>
            </div>
        </div>

        <FlowForm :open="form.open" :flow="form.flow" :direction="form.direction" :category="form.category" :holdings="holdings" @close="form.open = false" />
        <TransferForm :open="transferForm.open" :transfer="transferForm.transfer" :next-order="nextOrder" @close="transferForm.open = false" />
    </FinShell>
</template>
