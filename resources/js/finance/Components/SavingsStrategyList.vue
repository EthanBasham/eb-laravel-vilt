<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconCopy, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { ref } from 'vue';
import Card from './Card.vue';
import SavingsStrategyForm from './SavingsStrategyForm.vue';
import { asMonth, money } from '../lib/format';
import { plansWarning } from '../lib/plans';

/**
 * The savings strategies, with their steps in words. A plan picks one in its
 * own form.
 */
const props = defineProps({
    strategies: { type: Array, required: true },
    accounts: { type: Array, required: true },
    // Employer money on a paycheck that names no account: { label, flow_id, monthly }.
    unlinkedBenefits: { type: Array, required: true },
    max: { type: Number, required: true },
});

const form = ref({ open: false, strategy: null });

const duplicate = (strategy) => router.post(`/finance/savings-strategies/${strategy.id}/duplicate`, {}, { preserveScroll: true });

const remove = (strategy) => {
    if (window.confirm(`Remove ${strategy.name}?${plansWarning(strategy.plans)}`)) {
        router.delete(`/finance/savings-strategies/${strategy.id}`, { preserveScroll: true });
    }
};

const month = (value) => asMonth(`${value}-01`);

const describe = (step) => {
    const name = props.accounts.find((account) => account.id === step.holding_id)?.name ?? 'An account no longer invested in';
    const when = step.ends_on ? `${month(step.starts_on)} to ${month(step.ends_on)}` : `from ${month(step.starts_on)}`;
    const employer = step.employer_amount === null ? '' : `, employer ${money(step.employer_amount)}`;

    return `${name}: ${money(step.monthly_amount)} a month${employer}, ${when}`;
};
</script>

<template>
    <Card title="Savings strategies" subtitle="What goes into each account while you work, and when that changes. Edit a plan to use one." flush>
        <template #actions>
            <button
                type="button" class="fin-btn fin-btn-quiet" :disabled="!accounts.length || strategies.length >= max"
                :title="strategies.length >= max ? `${max} savings strategies is as many as can be kept` : undefined" @click="form = { open: true, strategy: null }"
            ><IconPlus :size="16" /> Savings strategy</button>
        </template>

        <p v-if="unlinkedBenefits.length" class="mx-5 mb-4 rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
            Employer money that names no account is left out of every plan:
            <template v-for="(benefit, index) in unlinkedBenefits" :key="index">{{ index ? ', ' : ' ' }}<Link :href="`/finance/paychecks/${benefit.flow_id}`" class="underline">{{ benefit.label }}</Link> ({{ money(benefit.monthly) }} a month)</template>.
            Edit the line on that paycheck and pick the account it goes into.
        </p>

        <p v-if="!accounts.length" class="px-5 pb-5 text-sm text-fin-grey-500">Add an investment or retirement account to your fleet first.</p>
        <p v-else-if="!strategies.length" class="px-5 pb-5 text-sm text-fin-grey-500">
            None yet, so every plan keeps paying in what you do today. Try putting less into a retirement account from some year, and see what it does.
        </p>

        <ul v-else class="border-t border-fin-grey-200">
            <li v-for="strategy in strategies" :key="strategy.id" class="flex items-start justify-between gap-4 border-b border-fin-grey-100 px-5 py-3 text-sm last:border-b-0">
                <div>
                    <span class="font-medium text-fin-black">{{ strategy.name }}</span>
                    <span class="text-fin-grey-500"> · {{ strategy.plans.length ? strategy.plans.join(', ') : 'in no plan yet' }}</span>
                    <span v-for="(step, index) in strategy.steps" :key="index" class="block text-xs text-fin-grey-500">{{ describe(step) }}</span>
                    <span v-for="over in strategy.over_limit" :key="over.accounts" class="block text-xs text-fin-red-600">
                        More than is allowed in {{ over.accounts }}: {{ money(over.amount) }} in {{ over.year }}, against a limit of about {{ money(over.limit) }}. Plans count it all the same.
                    </span>
                </div>
                <span class="flex shrink-0">
                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${strategy.name}`" @click="form = { open: true, strategy }"><IconPencil :size="15" /></button>
                    <button type="button" class="fin-icon-btn" :aria-label="`Copy ${strategy.name}`" :disabled="strategies.length >= max" @click="duplicate(strategy)"><IconCopy :size="15" /></button>
                    <button type="button" class="fin-icon-btn" :aria-label="`Remove ${strategy.name}`" @click="remove(strategy)"><IconTrash :size="15" /></button>
                </span>
            </li>
        </ul>

        <SavingsStrategyForm v-if="accounts.length" :open="form.open" :strategy="form.strategy" :accounts="accounts" @close="form.open = false" />
    </Card>
</template>
