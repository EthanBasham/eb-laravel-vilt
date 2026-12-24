<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { IconHeartFilled, IconShieldFilled } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import QuarterMonthsPicker from './QuarterMonthsPicker.vue';
import { moneyExact, today } from '../lib/format';
import { DEFAULT_QUARTER_MONTHS, MONTHS, WEEKDAYS, daysInMonth, ordinal } from '../lib/schedule';

/**
 * Add or edit an income stream or an expense.
 *
 * Used from the income & expenses page, where a flow may or may not belong to
 * a holding, and from a holding's own page, where `holdingId` pins it to that
 * holding and the choice is not offered.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    flow: { type: Object, default: null },
    direction: { type: String, default: 'expense' },
    holdingId: { type: Number, default: null },
    // The account a new flow is paid into or from, on that account's page.
    accountId: { type: Number, default: null },
    // Holdings to offer in "belongs to". Empty hides the field.
    holdings: { type: Array, default: () => [] },
    // The flow a new one is an item of, as { id, name, direction } — set when
    // itemising a household expense on its page, or adding to an income
    // bucket on its (direction 'income': the item is a one-time income). An item is always an expense, takes
    // any category that cannot itself hold items, and follows the flow it
    // sits in for its armada, and for how it is paid unless it names an
    // account or card. When editing an item, only its name is read, for labels.
    parent: { type: Object, default: null },
    // The armada a new flow starts in — set when adding from an armada's
    // page. Elsewhere it starts in the default armada, if there is one.
    armadaId: { type: Number, default: null },
    // The category a new flow starts on, when the page knows which it wants.
    category: { type: String, default: null },
    // A new flow's frequency and date, when the page knows them — a
    // one-time amount added on Month at a Glance starts on a day in it.
    frequency: { type: String, default: null },
    startsOn: { type: String, default: null },
    // Record a new one-time amount as what its month actually came to — set
    // on Month at a Glance, where it is entered because it happened.
    recordsActual: { type: Boolean, default: false },
    // The asset a new expense hung off `holdingId` can be a yearly
    // percentage of, as { name, value, rate } — upkeep at 1% of a house's
    // worth. Null where it cannot.
    valueOf: { type: Object, default: null },
    // The latest term of an expense's history, when recording the next: a
    // new price, another frequency or — with `restarts` — a restart after
    // it was stopped. The form starts from it, and the new term starts on
    // the day picked; see Flow::continueWith().
    continues: { type: Object, default: null },
    restarts: { type: Boolean, default: false },
});

const emit = defineEmits(['close']);

const lists = computed(() => usePage().props.lists);
const armadas = computed(() => usePage().props.armadas ?? []);
// Money lands in, and leaves, assets only.
const accounts = computed(() => (usePage().props.accounts ?? []).filter((account) => account.side === 'asset'));
// The profile's inflation rate: what an inflation-adjusted flow is shown
// rising by. A retirement tab with a rate of its own uses that instead.
const inflationRate = computed(() => usePage().props.inflation_rate);
// The incomes an expense can be a percentage of.
const incomes = computed(() => usePage().props.incomes ?? []);
// The credit cards an expense can be charged to, with their cashback.
const cards = computed(() => usePage().props.cards ?? []);
// The income buckets a one-time income can be put in.
const buckets = computed(() => usePage().props.income_buckets ?? []);
const dialog = ref(null);
// Recording the next term of an expense, rather than adding or editing a flow.
const isContinuing = computed(() => Boolean(props.continues) && !props.flow);
// What it cost until the new term, for a change recorded after its amount
// was already typed over. Not offered on a restart: nothing ran up to it.
const previousAmount = ref(null);

// Every schedule field at once, so switching frequency back and forth keeps
// what was picked; the server keeps only the frequency's own.
const blankSchedule = () => ({ weekday: null, payday: null, day: null, days: [null, null], months: [...DEFAULT_QUARTER_MONTHS], month: null });

// Given as a function so form.reset() always starts from these blanks. With a
// plain object, Inertia makes each successful submit the new defaults, and the
// next "Add" would open on the item just saved.
const form = useForm(() => ({
    direction: 'expense',
    category: '',
    name: '',
    amount: 0,
    // An expense that is a percentage of an income instead of an amount.
    percent_of_id: null,
    percent: null,
    // Or a yearly percentage of the asset it belongs to's value.
    follows_value: false,
    frequency: 'monthly',
    hours_per_week: null,
    schedule: blankSchedule(),
    annual_growth_rate: 0,
    // Grow at the inflation in effect instead of the rate above, which is
    // kept for when this is turned off again.
    is_inflation_adjusted: false,
    taxation: null,
    taxed_portion: 100,
    // What a bucket sets for every income in it. No category leaves each its own.
    item_category: null,
    item_taxation: null,
    item_taxed_portion: 100,
    // Whose Social Security record a wage or self-employment income builds.
    earner: 'self',
    is_essential: false,
    // Costs exactly the amount, so each month's actual is recorded for it.
    is_exact: false,
    // A one-time income that came in without being counted on.
    is_unplanned: false,
    starts_on: null,
    ends_on: null,
    holding_id: null,
    armada_id: null,
    account_id: null,
    // The credit card an expense is charged to instead, and its cashback:
    // one of the card's bonus categories or a rate of its own.
    card_id: null,
    card_reward_id: null,
    cashback_rate: null,
    parent_id: null,
}));

const isItem = computed(() => form.parent_id !== null);

/*
 * What an expense costs: an amount of its own, a percentage of one of the
 * incomes — a manager's fee on the rent — or a yearly percentage of the
 * asset's value, paid monthly — upkeep. A percentage of an income follows
 * the income's timing, dates and yearly change, and one of a value rises as
 * the asset grows, so those fields are not offered with either.
 */
const costKind = ref('amount');
const isShare = computed(() => form.direction === 'expense' && costKind.value === 'percent');
const isValueShare = computed(() => form.direction === 'expense' && costKind.value === 'value');
// Editing one that follows a value keeps the choice, wherever it is edited from.
const offersValue = computed(() => Boolean(props.valueOf) || Boolean(props.flow?.follows_value));
const valueMonthly = computed(() => (props.valueOf ? (props.valueOf.value * (Number(form.percent) || 0)) / 100 / 12 : null));
const maintenancePercent = computed(() => lists.value.real_estate?.maintenance_percent ?? 1);
const shareOf = computed(() => incomes.value.find((income) => income.id === form.percent_of_id));

/*
 * How it changes each year. Static never changes; Fixed rises by a known
 * rate of its own; Follows inflation rises with whatever inflation projects
 * it. Saved as the rate and the inflation flag: Static is a rate of 0, and
 * inflation keeps the rate underneath for when it is turned off again.
 */
const growthMode = ref('static');
const growthModes = {
    static: 'Static',
    fixed: 'Fixed',
    inflation: 'Follows inflation',
};
const modeOf = (flow) => {
    if (flow.is_inflation_adjusted) return 'inflation';

    return Number(flow.annual_growth_rate) ? 'fixed' : 'static';
};

// An item takes any category but one that holds items itself.
const categories = computed(() => {
    const all = lists.value.flow_categories[form.direction] ?? {};

    if (!isItem.value) return all;

    return Object.fromEntries(Object.entries(all).filter(([, category]) => !category.itemized));
});

// What a new flow starts on: the first ordinary category, not one that holds
// items — that is chosen on purpose.
const firstCategory = () => Object.keys(categories.value).find((key) => !categories.value[key].itemized) ?? Object.keys(categories.value)[0];

const isItemized = computed(() => !isItem.value && Boolean(categories.value[form.category]?.itemized));
// An income bucket: a name over one-time incomes, with no amount of its own.
const isBucket = computed(() => isItemized.value && form.direction === 'income');
// A one-time income in a bucket, which has to stay one-time.
const isInBucket = computed(() => form.direction === 'income' && form.parent_id !== null);
// The bucket an income sits in, when it sets every income's category and tax.
const governingBucket = computed(() => (isInBucket.value ? buckets.value.find((bucket) => bucket.id === form.parent_id && bucket.item_category) ?? null : null));
const followBucket = () => {
    const bucket = governingBucket.value;

    if (!bucket) return;

    form.category = bucket.item_category;
    form.taxation = bucket.item_taxation;
    form.taxed_portion = bucket.item_taxed_portion ?? 100;
};

// The categories a bucket can set for its incomes: any that holds no items.
const itemCategories = computed(() => Object.fromEntries(Object.entries(lists.value.flow_categories.income ?? {}).filter(([, category]) => !category.itemized)));
const setsItems = computed({
    get: () => form.item_category !== null,
    set: (on) => {
        const first = Object.keys(itemCategories.value)[0];

        form.item_category = on ? first : null;
        form.item_taxation = on ? (itemCategories.value[first]?.taxation ?? null) : null;
        form.item_taxed_portion = 100;
    },
});
// Offered on a one-time income that holds nothing itself.
const offersBucket = computed(() => form.direction === 'income' && form.frequency === 'once' && buckets.value.length > 0 && !isBucket.value && !props.flow?.items_count);

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    const source = props.flow ?? props.continues;

    if (source) {
        Object.keys(form.data()).forEach((key) => {
            form[key] = source[key];
        });

        growthMode.value = modeOf(source);
        costKind.value = source.follows_value ? 'value' : (source.percent_of_id ? 'percent' : 'amount');
        cashbackChoice.value = choiceOf(source);

        const saved = source.schedule ?? {};
        form.schedule = { ...blankSchedule(), ...saved, days: [saved.days?.[0] ?? null, saved.days?.[1] ?? null] };
        form.item_taxed_portion = source.item_taxed_portion ?? 100;
        followBucket();

        if (isContinuing.value) {
            form.starts_on = props.startsOn ?? today();
            form.ends_on = null;
            previousAmount.value = props.restarts ? null : source.amount;
        }

        return;
    }

    form.reset();
    cashbackChoice.value = 'base';
    growthMode.value = 'static';
    costKind.value = 'amount';
    form.direction = props.parent?.direction ?? (props.parent ? 'expense' : props.direction);
    form.holding_id = props.holdingId;
    form.account_id = props.accountId;
    form.armada_id = props.armadaId ?? armadas.value.find((armada) => armada.is_default)?.id ?? null;
    form.parent_id = props.parent?.id ?? null;
    form.category = props.category ?? firstCategory();
    if (isItemized.value) form.name = categories.value[form.category].label;
    form.is_essential = categories.value[form.category]?.essential ?? false;
    form.taxation = categories.value[form.category]?.taxation ?? null;
    if (props.frequency) form.frequency = props.frequency;
    if (props.startsOn) form.starts_on = props.startsOn;
    followBucket();
}, { immediate: true });

// Put in a bucket that sets them, an income takes its category and tax.
watch(governingBucket, followBucket);

// Changing direction empties the category list out from under the current
// choice, so move to the first of the new list.
const onDirectionChange = () => {
    form.category = firstCategory();
    // An expense has no tax treatment and an income needs one, whether or
    // not the flow is new.
    form.taxation = categories.value[form.category]?.taxation ?? null;
    onCategoryChange();
};

// A new flow takes its category's usual answers. One being edited keeps what
// was chosen for it: recategorising a salary should not quietly retax it.
const onCategoryChange = () => {
    if (!props.flow) {
        form.is_essential = categories.value[form.category]?.essential ?? false;
        form.taxation = categories.value[form.category]?.taxation ?? null;
    }
};

const isIncome = computed(() => form.direction === 'income');
// A wage or self-employment income is someone's Social Security earnings:
// asked whose only when there is a spouse it could be.
const asksEarner = computed(() => isIncome.value && usePage().props.has_spouse && ['w2', 'self_employed'].includes(form.taxation));

/*
 * Where an expense is paid from: an account, or a credit card. One select
 * for both, as "account:3" or "card:7", since a flow has one or the other.
 */
const paidWith = computed({
    get: () => {
        if (form.card_id) return `card:${form.card_id}`;

        return form.account_id ? `account:${form.account_id}` : null;
    },
    set: (value) => {
        const [kind, id] = value ? value.split(':') : [null, null];

        const cardId = kind === 'card' ? Number(id) : null;

        // Another card's categories mean nothing here: start from its base rate.
        if (cardId !== form.card_id) cashbackChoice.value = 'base';

        form.account_id = kind === 'account' ? Number(id) : null;
        form.card_id = cardId;
    },
});
const card = computed(() => cards.value.find((option) => option.id === form.card_id) ?? null);
// An item can be paid from an account or a card of its own; with neither, it
// is paid wherever the flow it sits in is.
const parentName = computed(() => props.parent?.name ?? 'the flow it sits in');
const offersCard = computed(() => !isIncome.value && cards.value.length > 0);

/*
 * The cashback an expense on a card earns: the card's base rate unless one
 * of its bonus categories, or a custom rate, is chosen. Saved as
 * card_reward_id or cashback_rate; neither is the base rate.
 */
const cashbackChoice = ref('base');
const choiceOf = (flow) => {
    if (flow.cashback_rate !== null && flow.cashback_rate !== undefined) return 'custom';

    return flow.card_reward_id ?? 'base';
};
// A bonus category that matches the expense's category, offered by name.
const matchingReward = computed(() => card.value?.rewards.find((reward) => reward.flow_category === form.category) ?? null);
const cashbackPercent = computed(() => {
    if (!card.value) return 0;
    if (cashbackChoice.value === 'custom') return Number(form.cashback_rate) || 0;
    if (cashbackChoice.value === 'base') return Number(card.value.cashback_rate) || 0;

    return card.value.rewards.find((reward) => reward.id === cashbackChoice.value)?.rate ?? 0;
});
// A rough month's cashback at the amount typed, before any cap.
const monthlyCashback = computed(() => {
    const perYear = lists.value.frequencies[form.frequency]?.per_year ?? 0;
    const hours = form.frequency === 'hourly' ? Number(form.hours_per_week) || 0 : 1;

    return ((Number(form.amount) || 0) * perYear * hours) / 12 * cashbackPercent.value / 100;
});

// The days an annual flow's month has, so Feb 30 cannot be picked.
const annualDays = computed(() => (form.schedule.month ? daysInMonth(form.schedule.month) : 31));
watch(annualDays, (days) => {
    if (form.schedule.day > days) form.schedule.day = days;
});

const scheduleError = computed(() => Object.entries(form.errors).find(([key]) => key.startsWith('schedule'))?.[1]);
const amountLabel = computed(() => ({ hourly: 'Hourly rate', once: 'Amount' }[form.frequency] ?? 'Amount each time'));

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    form.transform((data) => ({
        ...data,
        is_inflation_adjusted: growthMode.value === 'inflation',
        annual_growth_rate: growthMode.value === 'static' ? 0 : data.annual_growth_rate,
        percent_of_id: isShare.value ? data.percent_of_id : null,
        percent: isShare.value || isValueShare.value ? data.percent : null,
        follows_value: isValueShare.value,
        ...(isValueShare.value ? { frequency: 'monthly' } : {}),
        card_id: isIncome.value ? null : data.card_id,
        // A bucket has no amount or timing of its own, and an item in one is one-time.
        ...(isBucket.value ? { amount: 0, frequency: 'monthly', taxation: null } : {}),
        ...(isInBucket.value ? { frequency: 'once' } : {}),
        card_reward_id: typeof cashbackChoice.value === 'number' ? cashbackChoice.value : null,
        cashback_rate: cashbackChoice.value === 'custom' ? data.cashback_rate : null,
        ...(props.recordsActual && !props.flow ? { record_actual: true } : {}),
        ...(isContinuing.value && !props.restarts ? { previous_amount: previousAmount.value } : {}),
    }));

    if (isContinuing.value) {
        form.post(`/finance/cashflow/expenses/${props.continues.id}/terms`, options);
    } else if (props.flow) {
        form.patch(`/finance/flows/${props.flow.id}`, options);
    } else {
        form.post('/finance/flows', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="isContinuing ? (restarts ? `Restart ${continues.name}` : `Record a change to ${continues.name}`) : flow ? `Edit ${flow.name}` : (parent ? `Add an item to ${parent.name}` : (isIncome ? 'Add income' : 'Add an expense'))" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <div class="grid gap-4 sm:grid-cols-2">
                <Field v-if="!isItem" label="Kind" :error="form.errors.direction">
                    <select v-model="form.direction" @change="onDirectionChange">
                        <option value="income">Income</option>
                        <option value="expense">Expense</option>
                    </select>
                </Field>
                <Field label="Category" :hint="governingBucket ? `Set by ${governingBucket.name}.` : ''" :error="form.errors.category || form.errors.parent_id">
                    <select v-model="form.category" :disabled="Boolean(governingBucket)" @change="onCategoryChange">
                        <option v-for="(category, key) in categories" :key="key" :value="key">{{ category.label }}</option>
                    </select>
                </Field>
            </div>

            <Field label="Name" :error="form.errors.name">
                <input v-model="form.name" type="text" required maxlength="80" :placeholder="isIncome ? 'e.g. Salary' : 'e.g. Netflix'">
            </Field>

            <p v-if="isItemized && flow?.items_count" class="rounded-xl bg-fin-cream-100 px-4 py-3 text-xs text-fin-grey-600">
                This holds {{ flow.items_count }} {{ flow.items_count === 1 ? 'item' : 'items' }}, so it comes to their sum and the amount, schedule and dates below are ignored.
                Edit the items on the Household expenses page.
            </p>
            <p v-else-if="isBucket" class="rounded-xl bg-fin-cream-100 px-4 py-3 text-xs text-fin-grey-600">
                A bucket groups one-time incomes — a gig, a speaking fee — under one name and one line on Income &amp; expenses.
                It has no amount of its own: add the incomes to it on its page, each with its own date and amount<template v-if="!setsItems">, category and tax treatment</template>.
            </p>
            <p v-else-if="isItemized" class="rounded-xl bg-fin-cream-100 px-4 py-3 text-xs text-fin-grey-600">
                Enter one estimate for everything the household spends, or leave it rough and itemise it on the Household expenses page — once it has items, it comes to their sum.
            </p>

            <template v-if="isBucket">
                <label class="flex items-center gap-2 text-sm font-medium text-fin-charcoal">
                    <input v-model="setsItems" type="checkbox">
                    Set every income's category and tax here
                </label>
                <div v-if="setsItems" class="grid gap-4 sm:grid-cols-3">
                    <Field label="Category" :error="form.errors.item_category">
                        <select v-model="form.item_category">
                            <option v-for="(category, key) in itemCategories" :key="key" :value="key">{{ category.label }}</option>
                        </select>
                    </Field>
                    <Field label="Taxed as" :error="form.errors.item_taxation">
                        <select v-model="form.item_taxation">
                            <option v-for="(taxation, key) in lists.flow_taxations" :key="key" :value="key">{{ taxation.label }}</option>
                            <option :value="null">Not taxed</option>
                        </select>
                    </Field>
                    <Field v-if="form.item_taxation" label="Taxed portion" suffix="%" :error="form.errors.item_taxed_portion">
                        <input v-model.number="form.item_taxed_portion" type="number" min="0" max="100" step="0.1" required>
                    </Field>
                </div>
                <p v-if="setsItems" class="text-xs text-fin-grey-600">Every income in it takes these: the ones there now, and any added or moved in.</p>
            </template>

            <Field v-if="!isIncome && !isItem && (incomes.length || offersValue)" label="Costs">
                <select v-model="costKind" @change="costKind === 'value' && !form.percent && (form.percent = maintenancePercent)">
                    <option value="amount">A set amount</option>
                    <option v-if="incomes.length" value="percent">A percentage of an income</option>
                    <option v-if="offersValue" value="value">A percentage of {{ valueOf?.name ?? 'its value' }}'s value a year</option>
                </select>
            </Field>

            <template v-if="isValueShare">
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <Field label="Of its value" suffix="% / yr" :error="form.errors.percent || form.errors.follows_value || form.errors.is_exact">
                            <input v-model.number="form.percent" type="number" min="0.01" max="100" step="0.01" required>
                        </Field>
                        <label class="mt-1.5 flex items-center gap-2 text-xs font-medium text-fin-charcoal" title="At a glance records this amount as each month's actual, from this month on.">
                            <input v-model="form.is_exact" type="checkbox">
                            Exact
                        </label>
                    </div>
                    <Field label="Day of the month" hint="A short month uses its last day." :error="scheduleError" class="sm:col-span-2">
                        <select v-model="form.schedule.day">
                            <option :value="null">Not set</option>
                            <option v-for="day in 31" :key="day" :value="day">{{ ordinal(day) }}</option>
                        </select>
                    </Field>
                </div>
                <p class="rounded-xl bg-fin-cream-100 px-4 py-3 text-xs text-fin-grey-600">
                    <template v-if="valueMonthly !== null">{{ moneyExact(valueMonthly) }} a month today, on {{ valueOf.name }}'s {{ moneyExact(valueOf.value) }}.</template>
                    A twelfth each month, rising as {{ valueOf?.name ?? 'the property' }} is expected to grow<template v-if="valueOf?.rate !== undefined"> ({{ valueOf.rate }}% a year)</template>, and following its value when you update it.
                </p>
            </template>

            <template v-if="isShare">
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <Field label="Percentage" suffix="%" :error="form.errors.percent || form.errors.is_exact">
                            <input v-model.number="form.percent" type="number" min="0.01" max="100" step="0.01" required>
                        </Field>
                        <label class="mt-1.5 flex items-center gap-2 text-xs font-medium text-fin-charcoal" title="At a glance records this amount as each month's actual, from this month on.">
                            <input v-model="form.is_exact" type="checkbox">
                            Exact
                        </label>
                    </div>
                    <Field label="Of" :error="form.errors.percent_of_id" class="sm:col-span-2">
                        <select v-model="form.percent_of_id" required>
                            <option :value="null" disabled>Pick an income</option>
                            <option v-for="income in incomes" :key="income.id" :value="income.id">{{ income.name }}</option>
                        </select>
                    </Field>
                </div>
                <p class="rounded-xl bg-fin-cream-100 px-4 py-3 text-xs text-fin-grey-600">
                    It follows {{ shareOf?.name ?? 'the income' }}: paid when it is, for as long as it runs, and rising as it does.
                </p>
            </template>

            <template v-else-if="!isBucket && !isValueShare">
                <div class="grid gap-4 sm:grid-cols-3">
                    <Field label="How often" :hint="isInBucket ? 'A bucket holds one-time incomes.' : ''" :error="form.errors.frequency">
                        <select v-model="form.frequency" :disabled="isInBucket">
                            <option v-for="(frequency, key) in lists.frequencies" :key="key" :value="key">{{ frequency.label }}</option>
                        </select>
                    </Field>
                    <div>
                        <Field :label="amountLabel" prefix="$" :error="form.errors.amount || form.errors.is_exact">
                            <input v-model.number="form.amount" type="number" min="0" step="0.01" required>
                        </Field>
                        <label v-if="!isIncome" class="mt-1.5 flex items-center gap-2 text-xs font-medium text-fin-charcoal" title="At a glance records this amount as each month's actual, from this month on.">
                            <input v-model="form.is_exact" type="checkbox">
                            Exact
                        </label>
                    </div>
                    <Field v-if="form.frequency === 'hourly'" label="Hours a week" :error="form.errors.hours_per_week">
                        <input v-model.number="form.hours_per_week" type="number" min="0" max="168" step="0.25">
                    </Field>
                    <Field v-else label="Each year" :error="form.errors.is_inflation_adjusted">
                        <select v-model="growthMode">
                            <option v-for="(label, key) in growthModes" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </Field>
                </div>

                <div v-if="form.frequency !== 'hourly' && growthMode !== 'static'" class="grid gap-4 sm:grid-cols-3">
                    <Field v-if="growthMode === 'fixed'" label="Rising by" suffix="% / yr" :error="form.errors.annual_growth_rate" class="sm:col-span-1">
                        <input v-model.number="form.annual_growth_rate" type="number" step="0.1" required>
                    </Field>
                    <Field v-else label="Rising by" suffix="% / yr" class="sm:col-span-1">
                        <input :value="inflationRate" type="number" disabled>
                    </Field>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <Field v-if="isContinuing" :label="restarts ? 'Starts again' : 'Changes on'" hint="The first day of the new price or schedule." :error="form.errors.starts_on">
                        <input v-model="form.starts_on" type="date" required>
                    </Field>
                    <Field v-else :label="form.frequency === 'once' ? 'On' : 'Starts'" hint="Blank means already running." :error="form.errors.starts_on">
                        <input v-model="form.starts_on" type="date">
                    </Field>
                    <Field v-if="form.frequency !== 'once'" label="Ends" hint="Blank means open-ended." :error="form.errors.ends_on">
                        <input v-model="form.ends_on" type="date">
                    </Field>
                    <div v-else-if="isIncome" class="flex flex-col justify-center gap-1">
                        <label class="flex items-center gap-2 text-sm font-medium text-fin-charcoal">
                            <input v-model="form.is_unplanned" type="checkbox">
                            Unplanned
                        </label>
                        <p class="text-xs text-fin-grey-600">Came in without being counted on: at a glance shows it as received, not planned.</p>
                    </div>
                </div>

                <div v-if="isContinuing && !restarts" class="grid gap-4 sm:grid-cols-2">
                    <Field label="Until then it cost" prefix="$" :hint="`Each time, ${continues.frequency_label.toLowerCase()}. Ends the day before the change.`" :error="form.errors.previous_amount">
                        <input v-model.number="previousAmount" type="number" min="0" step="0.01">
                    </Field>
                </div>

                <div v-if="['weekly', 'biweekly', 'semimonthly', 'monthly', 'quarterly', 'annual'].includes(form.frequency)" class="grid gap-4 sm:grid-cols-2">
                    <!-- Every other week needs one real payday to know which weeks. -->
                    <Field v-if="form.frequency === 'biweekly'" label="A payday" hint="Any one; the rest fall every two weeks from it." :error="scheduleError">
                        <input v-model="form.schedule.payday" type="date">
                    </Field>
                    <Field v-else-if="form.frequency === 'weekly'" label="Day of the week" :error="scheduleError">
                        <select v-model="form.schedule.weekday">
                            <option :value="null">Not set</option>
                            <option v-for="(weekday, index) in WEEKDAYS" :key="weekday" :value="index">{{ weekday }}</option>
                        </select>
                    </Field>

                    <template v-else-if="form.frequency === 'semimonthly'">
                        <Field v-for="(label, index) in ['First day', 'Second day']" :key="label" :label="label" :hint="index === 1 ? 'A short month uses its last day.' : ''" :error="index === 0 ? scheduleError : ''">
                            <select v-model="form.schedule.days[index]">
                                <option :value="null">Not set</option>
                                <option v-for="day in 31" :key="day" :value="day">{{ ordinal(day) }}</option>
                            </select>
                        </Field>
                    </template>

                    <Field v-else-if="form.frequency === 'monthly'" label="Day of the month" hint="A short month uses its last day." :error="scheduleError">
                        <select v-model="form.schedule.day">
                            <option :value="null">Not set</option>
                            <option v-for="day in 31" :key="day" :value="day">{{ ordinal(day) }}</option>
                        </select>
                    </Field>

                    <!-- Not a Field: a <label> would pass every click inside it, the month dialog's included, on to its first button. -->
                    <div v-else-if="form.frequency === 'quarterly'" class="sm:col-span-2" role="group" aria-labelledby="quarter-months-label">
                        <span id="quarter-months-label" class="mb-1 block text-xs font-medium text-fin-grey-600">Months</span>
                        <QuarterMonthsPicker v-model="form.schedule.months" />
                        <span v-if="scheduleError" class="mt-1 block text-xs text-fin-red-600">{{ scheduleError }}</span>
                        <span v-else class="mt-1 block text-xs text-fin-grey-500">Click one to change it.</span>
                    </div>

                    <template v-else-if="form.frequency === 'annual'">
                        <Field label="Month" :error="scheduleError">
                            <select v-model="form.schedule.month">
                                <option :value="null">Not set</option>
                                <option v-for="(month, index) in MONTHS" :key="month.short" :value="index + 1">{{ month.long }}</option>
                            </select>
                        </Field>
                        <Field label="Day" hint="Optional.">
                            <select v-model="form.schedule.day" :disabled="!form.schedule.month">
                                <option :value="null">Any day</option>
                                <option v-for="day in annualDays" :key="day" :value="day">{{ ordinal(day) }}</option>
                            </select>
                        </Field>
                    </template>
                </div>
            </template>

            <Field v-if="offersBucket || isInBucket" label="Bucket" hint="Group it with other one-time incomes like it." :error="form.errors.parent_id">
                <select v-model="form.parent_id">
                    <option :value="null">None — it stands on its own</option>
                    <option v-for="bucket in buckets" :key="bucket.id" :value="bucket.id">{{ bucket.name }}</option>
                </select>
            </Field>

            <Field v-if="holdings.length && !holdingId && !isItem && !isBucket" label="Belongs to" hint="Hang it off an asset or a debt — rent on a property, its insurance." :error="form.errors.holding_id">
                <select v-model="form.holding_id">
                    <option :value="null">The household</option>
                    <option v-for="holding in holdings" :key="holding.id" :value="holding.id">{{ holding.name }}</option>
                </select>
            </Field>

            <div v-if="!isItem && ((armadas.length && !form.holding_id) || accounts.length || offersCard)" class="grid gap-4 sm:grid-cols-2">
                <!-- A flow hung off a holding sails with the holding. -->
                <Field v-if="armadas.length && !form.holding_id" label="Armada" hint="The part of the fleet it belongs with." :error="form.errors.armada_id">
                    <select v-model="form.armada_id">
                        <option :value="null">Unassigned</option>
                        <option v-for="armada in armadas" :key="armada.id" :value="armada.id">{{ armada.name }}</option>
                    </select>
                </Field>
                <Field v-if="accounts.length && isIncome" label="Paid into" hint="The account it lands in, after tax, in the projections." :error="form.errors.account_id">
                    <select v-model="form.account_id">
                        <option :value="null">No account in particular</option>
                        <option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                    </select>
                </Field>
                <Field
                    v-else-if="accounts.length || offersCard" label="Paid from"
                    :hint="card ? 'Charged to the card, which is paid when its statement is.' : 'The account it comes out of in the projections.'"
                    :error="form.errors.account_id || form.errors.card_id"
                >
                    <select v-model="paidWith">
                        <option :value="null">No account in particular</option>
                        <optgroup v-if="accounts.length" label="Accounts">
                            <option v-for="account in accounts" :key="account.id" :value="`account:${account.id}`">{{ account.name }}</option>
                        </optgroup>
                        <optgroup v-if="cards.length" label="Credit cards">
                            <option v-for="option in cards" :key="option.id" :value="`card:${option.id}`">{{ option.name }}</option>
                        </optgroup>
                    </select>
                </Field>
            </div>

            <!-- An item is paid as the flow it sits in is, unless it names an account or a card of its own. -->
            <Field
                v-if="isItem && !isIncome && (accounts.length || offersCard)" label="Paid from"
                :hint="card ? 'Charged to the card, which is paid when its statement is.' : (form.account_id ? 'The account it comes out of in the projections.' : `Wherever ${parentName} is paid from.`)"
                :error="form.errors.account_id || form.errors.card_id"
            >
                <select v-model="paidWith">
                    <option :value="null">The same as {{ parentName }}</option>
                    <optgroup v-if="accounts.length" label="Accounts">
                        <option v-for="account in accounts" :key="account.id" :value="`account:${account.id}`">{{ account.name }}</option>
                    </optgroup>
                    <optgroup v-if="cards.length" label="Credit cards">
                        <option v-for="option in cards" :key="option.id" :value="`card:${option.id}`">{{ option.name }}</option>
                    </optgroup>
                </select>
            </Field>

            <div v-if="card" class="grid gap-4 rounded-xl bg-fin-cream-100 px-4 py-3 sm:grid-cols-2">
                <Field label="Cashback" :error="form.errors.card_reward_id">
                    <select v-model="cashbackChoice">
                        <option value="base">Base rate · {{ card.cashback_rate ?? 0 }}%</option>
                        <option v-for="reward in card.rewards" :key="reward.id" :value="reward.id">
                            {{ reward.name }} · {{ reward.rate }}%{{ reward.id === matchingReward?.id ? ' — matches' : '' }}
                        </option>
                        <option value="custom">Custom rate</option>
                    </select>
                </Field>
                <Field v-if="cashbackChoice === 'custom'" label="Custom cashback" suffix="%" :error="form.errors.cashback_rate">
                    <input v-model.number="form.cashback_rate" type="number" min="0" max="100" step="0.01" required>
                </Field>
                <div class="flex flex-col justify-end text-xs text-fin-grey-600 sm:col-span-2">
                    <p v-if="matchingReward && cashbackChoice !== matchingReward.id">
                        {{ card.name }} pays {{ matchingReward.rate }}% on {{ matchingReward.name }}.
                        <button type="button" class="font-medium text-fin-green-600 hover:underline" @click="cashbackChoice = matchingReward.id">Use it</button>
                    </p>
                    <p v-if="!isShare && monthlyCashback > 0">Earns about <span class="font-medium text-fin-green-600">{{ moneyExact(monthlyCashback) }}</span> a month back, before any cap.</p>
                </div>
            </div>

            <div v-if="isIncome && !isBucket" class="grid gap-4 sm:grid-cols-2">
                <Field label="Taxed as" :hint="governingBucket ? `Set by ${governingBucket.name}.` : (lists.flow_taxations[form.taxation]?.hint ?? 'No tax is taken from this income.')" :error="form.errors.taxation">
                    <select v-model="form.taxation" :disabled="Boolean(governingBucket)">
                        <option v-for="(taxation, key) in lists.flow_taxations" :key="key" :value="key">{{ taxation.label }}</option>
                        <option :value="null">Not taxed</option>
                    </select>
                </Field>
                <Field v-if="form.taxation" label="Taxed portion" suffix="%" hint="Usually all of it. Social Security is at most 85." :error="form.errors.taxed_portion">
                    <input v-model.number="form.taxed_portion" type="number" min="0" max="100" step="0.1" required :disabled="Boolean(governingBucket)">
                </Field>
                <Field v-if="asksEarner" label="Earned by" hint="Whose Social Security record it counts toward." :error="form.errors.earner">
                    <select v-model="form.earner">
                        <option value="self">You</option>
                        <option value="spouse">Spouse</option>
                    </select>
                </Field>
            </div>
            <fieldset v-else-if="!isIncome" class="flex items-center gap-5 text-sm text-fin-charcoal">
                <legend class="sr-only">Need or want</legend>
                <label class="flex items-center gap-2">
                    <input v-model="form.is_essential" type="radio" name="is_essential" :value="true">
                    <IconShieldFilled :size="14" class="text-fin-navy-500" aria-hidden="true" />
                    Need
                </label>
                <label class="flex items-center gap-2">
                    <input v-model="form.is_essential" type="radio" name="is_essential" :value="false">
                    <IconHeartFilled :size="14" class="text-fin-purple-500" aria-hidden="true" />
                    Want
                </label>
            </fieldset>

            <div class="mt-2 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ isContinuing ? 'Record' : flow ? 'Save changes' : 'Add' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
