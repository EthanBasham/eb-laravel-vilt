<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconAlertTriangle, IconCheck, IconGift, IconPencil, IconPercentage, IconPlus } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from './Card.vue';
import CardComparisonDialog from './CardComparisonDialog.vue';
import CardFeeForm from './CardFeeForm.vue';
import CardOfferForm from './CardOfferForm.vue';
import CardRewardForm from './CardRewardForm.vue';
import { asDate, asMonth, money, moneyExact, percent } from '../lib/format';

/**
 * A credit card at a glance, at the top of its page: what is owed and due,
 * what it pays back, any offer running, and under those its cashback rates,
 * its fees and credits and whether it is worth keeping, and how it reads to
 * the credit bureaus. Every figure is CardBoard's.
 */
const props = defineProps({
    holding: { type: Object, required: true },
    card: { type: Object, required: true },
});

const emit = defineEmits(['edit', 'edit-flow']);

const rewardForm = ref({ open: false, reward: null });

const removeReward = (reward) => {
    const charged = reward.charges_count ? ` ${reward.charges_count} ${reward.charges_count === 1 ? 'expense earns' : 'expenses earn'} it, and will earn the base rate.` : '';

    if (window.confirm(`Remove ${reward.name}?${charged}`)) {
        router.delete(`/finance/card-rewards/${reward.id}`, { preserveScroll: true, onSuccess: () => { rewardForm.value.open = false; } });
    }
};

const feeForm = ref({ open: false, fee: null, credit: null });

// The short form holds a plain yearly or monthly amount. One set up as
// anything else is edited on the full expense form.
const editFee = (fee) => {
    if (['annual', 'monthly'].includes(fee.frequency) && !fee.percent_of_id && !fee.is_itemized) {
        feeForm.value = { open: true, fee, credit: null };
    } else {
        emit('edit-flow', fee);
    }
};

const removeFeeOrCredit = ({ id, name }) => {
    if (window.confirm(`Remove ${name}?`)) {
        router.delete(feeForm.value.credit ? `/finance/card-credits/${id}` : `/finance/flows/${id}`, { preserveScroll: true, onSuccess: () => { feeForm.value.open = false; } });
    }
};

const offerForm = ref({ open: false, offer: null });

const removeOffer = (offer) => {
    if (window.confirm('Remove this offer?')) {
        router.delete(`/finance/card-offers/${offer.id}`, { preserveScroll: true, onSuccess: () => { offerForm.value.open = false; } });
    }
};

const isComparing = ref(false);

const grades = {
    excellent: { label: 'Excellent', pill: 'bg-fin-green-100 text-fin-green-700' },
    good: { label: 'Good', pill: 'bg-fin-gold-100 text-fin-gold-600' },
    high: { label: 'High', pill: 'bg-fin-red-100 text-fin-red-600' },
};

const insights = computed(() => props.card.insights);
const dayOfMonth = (date) => asDate(date, { month: 'short', day: 'numeric' });

const capOf = (reward) => props.card.caps.find((cap) => cap.id === reward.id);

const barColor = computed(() => {
    if (props.holding.credit_utilization < insights.value.excellent_threshold) return 'bg-fin-green-600';

    return props.holding.credit_utilization < insights.value.good_threshold ? 'bg-fin-gold-400' : 'bg-fin-red-600';
});

const daysLeft = (days, onTheDay) => (days === 0 ? onTheDay : `${days} ${days === 1 ? 'day' : 'days'} left`);

// What each running offer's strip says.
const offers = computed(() => props.card.offers.map((offer) => {
    const until = dayOfMonth(offer.ends_on);

    if (offer.kind === 'intro_apr') {
        return {
            ...offer,
            icon: IconPercentage,
            title: `${percent(offer.rate)} APR ends ${asDate(offer.ends_on)}`,
            note: `Then ${percent(props.holding.annual_rate)}. ${offer.left_owing > 0 ? `About ${money(offer.left_owing)} will be left owing.` : 'Nothing should be left owing.'}`,
            isBehind: offer.left_owing > 0,
            progress: offer.elapsed,
            left: '',
            right: daysLeft(offer.days_left, 'Last day'),
        };
    }

    const isMet = offer.remaining <= 0;
    let pace = 'At the pace planned, it will be missed.';

    if (isMet) pace = 'Done.';
    else if (offer.is_on_track) pace = `On track for ${dayOfMonth(offer.met_on)}.`;

    return {
        ...offer,
        icon: IconGift,
        title: `${money(offer.bonus)} welcome bonus`,
        note: `Spend ${money(offer.spend)} by ${until}. ${pace}`,
        isBehind: !isMet && !offer.is_on_track,
        progress: offer.used,
        left: `${offer.is_estimate ? 'About ' : ''}${money(offer.spent)} spent`,
        right: isMet ? '' : `${money(offer.remaining)} to go`,
    };
}));

const comparison = computed(() => props.card.comparison);
const isWorthIt = computed(() => comparison.value.ahead >= 0);
const verdict = computed(() => {
    const { ahead, other_name: other } = comparison.value;
    const amount = `${money(Math.abs(ahead))} a year`;
    const fee = props.card.fees.find((candidate) => candidate.frequency === 'annual' && candidate.next_on);
    const by = fee ? ` Decide before ${asDate(fee.next_on)}, when ${fee.name} is next charged.` : '';

    if (!other) return `${ahead >= 0 ? `Yes. It leaves you ${amount} ahead` : `No. It costs you ${amount}`}, after its fees and credits.${by}`;

    return `${ahead >= 0 ? 'Yes' : 'No'}. It leaves you ${amount} ${ahead >= 0 ? 'better' : 'worse'} off than putting the same spending on ${other}, your next best card.${by}`;
});

const cashbackHint = computed(() => {
    const { annual_cashback: back, annual_fees: fees, annual_credits: credits } = props.card;

    return [`${money(back)} back`, fees > 0 ? `less ${money(fees)}` : '', credits > 0 ? `plus ${money(credits)} in credits` : ''].filter(Boolean).join(', ');
});

const figures = computed(() => {
    const { holding, card } = props;
    const [statement] = card.statements;
    const payoff = holding.payoff && (holding.payoff.on ? `Paid off ${asMonth(holding.payoff.on)}, ${money(holding.payoff.interest)} more in interest` : 'Does not cover its interest');

    return [
        { label: 'Balance owed', value: money(holding.value), hint: `At ${percent(card.apr)} APR` },
        { label: 'Next statement', value: statement ? money(statement.balance) : '—', hint: statement ? `Closes ${dayOfMonth(statement.closes_on)}, due ${dayOfMonth(statement.due_on)}` : '' },
        { label: 'Payment', value: holding.is_autopaid ? 'In full' : `${money(holding.payment)}/mo`, hint: payoff ?? '', isBad: Boolean(holding.payoff && !holding.payoff.on), account: holding.payment_account_name },
        card.activity ? { label: 'Charged this statement', value: money(card.activity.spent), hint: `Of ${money(card.activity.planned)} planned, ${daysLeft(card.activity.days_left, 'closes today')}` } : { label: 'Charged a month', value: money(card.monthly_spend), hint: card.effective_rate === null ? 'Nothing charged to it yet' : `Earning ${percent(card.effective_rate)} overall` },
        card.annual_fees > 0 || card.annual_credits > 0
            ? { label: card.annual_fees > 0 ? 'Cashback a year, after fees' : 'Cashback a year, with credits', value: money(card.net_annual_cashback), hint: cashbackHint.value, tone: card.net_annual_cashback < 0 ? 'text-fin-red-600' : 'text-fin-green-600' }
            : { label: 'Cashback a year', value: money(card.annual_cashback), hint: holding.rewards_account_name ? `Paid into ${holding.rewards_account_name}` : 'Credited to the statement', tone: 'text-fin-green-600' },
    ];
});
</script>

<template>
    <Card>
        <div class="flex flex-col-reverse gap-4 sm:flex-row sm:items-start">
            <dl class="grid min-w-0 flex-1 gap-x-8 gap-y-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                <div v-for="figure in figures" :key="figure.label">
                    <dt class="text-xs font-medium text-fin-grey-500">{{ figure.label }}</dt>
                    <dd class="mt-0.5 text-2xl font-semibold tracking-tight" :class="figure.tone ?? 'text-fin-black'">{{ figure.value }}</dd>
                    <dd v-if="figure.account" class="text-xs text-fin-grey-500">
                        From <Link :href="`/finance/fleet/${holding.payment_account_id}`" class="font-medium text-fin-green-600 hover:underline">{{ figure.account }}</Link>
                    </dd>
                    <dd v-if="figure.hint" class="text-xs" :class="figure.isBad ? 'text-fin-red-600' : 'text-fin-grey-500'">{{ figure.hint }}</dd>
                </div>
            </dl>
            <div class="flex shrink-0 gap-2 self-end sm:self-auto printing:hidden">
                <button type="button" class="fin-btn fin-btn-quiet" @click="emit('edit')"><IconPencil :size="16" /> Edit</button>
                <button type="button" class="fin-btn fin-btn-quiet" @click="offerForm = { open: true, offer: null }"><IconPlus :size="16" /> Offer</button>
            </div>
        </div>

        <div v-if="offers.length" class="mt-5 grid gap-3" :class="offers.length > 1 ? 'lg:grid-cols-2' : ''">
            <div v-for="offer in offers" :key="offer.id" class="flex flex-wrap items-center gap-x-3.5 gap-y-2 rounded-xl px-3.5 py-3" :class="offer.isBehind ? 'bg-fin-gold-100' : 'bg-fin-green-50'">
                <component :is="offer.icon" :size="18" class="shrink-0" :class="offer.isBehind ? 'text-fin-gold-600' : 'text-fin-green-600'" aria-hidden="true" />
                <div class="min-w-0 flex-[1_1_13rem]">
                    <p class="text-sm font-semibold text-fin-black">{{ offer.title }}</p>
                    <p class="text-xs text-fin-grey-600">{{ offer.note }}</p>
                </div>
                <div class="min-w-0 flex-[1_1_9rem]">
                    <div class="flex justify-between gap-2 text-xs">
                        <span class="font-medium text-fin-black">{{ offer.left }}</span>
                        <span class="text-fin-grey-600">{{ offer.right }}</span>
                    </div>
                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-fin-white">
                        <div class="h-full rounded-full" :class="offer.isBehind ? 'bg-fin-gold-400' : 'bg-fin-green-500'" :style="{ width: `${offer.progress}%` }" />
                    </div>
                </div>
                <button type="button" class="fin-icon-btn shrink-0" :aria-label="`Edit ${offer.title}`" @click="offerForm = { open: true, offer: card.offers.find(({ id }) => id === offer.id) }"><IconPencil :size="14" /></button>
            </div>
        </div>

        <div class="mt-6 grid gap-x-10 gap-y-6 border-t border-fin-grey-100 pt-5 md:grid-cols-2 xl:grid-cols-3">
            <section aria-label="Cashback rates">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-medium text-fin-grey-500">Cashback rates</h3>
                    <button type="button" class="fin-icon-btn" title="Add a bonus category" aria-label="Add a bonus category" @click="rewardForm = { open: true, reward: null }"><IconPlus :size="16" /></button>
                </div>
                <ul class="mt-1 text-sm">
                    <li v-for="reward in card.rewards" :key="reward.id" class="flex items-center gap-2">
                        <span class="w-12 shrink-0 font-semibold text-fin-green-600">{{ percent(reward.rate) }}</span>
                        <span class="min-w-0 flex-1 py-1 text-fin-black">
                            {{ reward.name }}
                            <span v-if="capOf(reward)" class="text-xs" :class="capOf(reward).is_over ? 'text-fin-red-600' : 'text-fin-grey-500'" title="A year's spending at today's rate against its cap. Past it, the rest earns the base rate.">
                                {{ money(capOf(reward).annual_spend) }} of {{ money(capOf(reward).annual_cap) }} cap
                            </span>
                        </span>
                        <span class="flex shrink-0">
                            <button type="button" class="fin-icon-btn" :aria-label="`Edit ${reward.name}`" @click="rewardForm = { open: true, reward }"><IconPencil :size="14" /></button>
                        </span>
                    </li>
                    <li class="flex items-center gap-2">
                        <span class="w-12 shrink-0 font-semibold text-fin-charcoal">{{ percent(holding.cashback_rate ?? 0) }}</span>
                        <span class="py-1 text-fin-grey-600">{{ card.rewards.length ? 'Everything else' : 'Everything' }}</span>
                    </li>
                </ul>
            </section>

            <section aria-label="Fees and credits">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-medium text-fin-grey-500">Fees &amp; credits</h3>
                    <button type="button" class="fin-icon-btn" title="Add a fee or credit" aria-label="Add a fee or credit" @click="feeForm = { open: true, fee: null, credit: null }"><IconPlus :size="16" /></button>
                </div>
                <p v-if="!card.fees.length && !card.credits.length" class="mt-1 py-1 text-sm text-fin-grey-500">None</p>
                <ul v-else class="mt-1 text-sm">
                    <li v-for="fee in card.fees" :key="fee.id" class="flex items-center gap-2">
                        <span class="min-w-0 flex-1 py-1 text-fin-black">
                            {{ fee.name }}
                            <span class="text-xs text-fin-grey-500">
                                {{ fee.frequency_label }}<template v-if="fee.next_on">, next {{ asDate(fee.next_on) }}</template><template v-if="fee.card_id !== holding.id">, {{ fee.account_name || fee.card_name ? `paid from ${fee.account_name ?? fee.card_name}` : 'not charged to this card' }}</template>
                            </span>
                        </span>
                        <span class="shrink-0 font-medium text-fin-charcoal">{{ moneyExact(fee.amount) }}</span>
                        <span class="flex shrink-0">
                            <button type="button" class="fin-icon-btn" :aria-label="`Edit ${fee.name}`" @click="editFee(fee)"><IconPencil :size="14" /></button>
                        </span>
                    </li>
                    <li v-for="credit in card.credits" :key="`credit-${credit.id}`" class="flex items-center gap-2">
                        <span class="min-w-0 flex-1 py-1 text-fin-black">
                            {{ credit.name }} <span class="text-xs text-fin-grey-500">{{ moneyExact(credit.amount) }} {{ credit.period_label }}</span>
                        </span>
                        <span class="shrink-0 font-medium text-fin-green-600">−{{ moneyExact(credit.annual_amount) }}</span>
                        <button type="button" class="fin-icon-btn shrink-0" :aria-label="`Edit ${credit.name}`" @click="feeForm = { open: true, fee: null, credit }"><IconPencil :size="14" /></button>
                    </li>
                </ul>

                <button v-if="comparison" type="button" class="group mt-2.5 flex w-full items-start gap-2 border-t border-fin-grey-100 pt-3 text-left text-sm" @click="isComparing = true">
                    <component :is="isWorthIt ? IconCheck : IconAlertTriangle" :size="16" class="mt-0.5 shrink-0" :class="isWorthIt ? 'text-fin-green-600' : 'text-fin-gold-600'" aria-hidden="true" />
                    <span>
                        <span class="block font-semibold text-fin-black">{{ isWorthIt ? 'Worth keeping' : 'Not worth keeping' }}: {{ money(Math.abs(comparison.ahead)) }} a year {{ isWorthIt ? 'ahead' : 'behind' }}</span>
                        <span class="block text-xs text-fin-grey-600">
                            <template v-if="comparison.other_name">of moving its spending to {{ comparison.other_name }}.</template>
                            <template v-else>after its fees and credits.</template>
                            <template v-if="comparison.unrated.length">{{ ' ' }}{{ comparison.unrated.map(({ name }) => name).join(' and ') }} {{ comparison.unrated.length === 1 ? 'has' : 'have' }} no cashback rate set to compare.</template>
                            {{ ' ' }}<span class="font-medium text-fin-green-600 group-hover:underline">See why</span>
                        </span>
                    </span>
                </button>
            </section>

            <section aria-label="Credit health and timing" class="md:col-span-2 xl:col-span-1">
                <div class="flex min-h-8 items-center justify-between">
                    <h3 class="text-xs font-medium text-fin-grey-500">Credit health &amp; timing</h3>
                    <span v-if="insights.typical_grade" class="rounded-full px-2 py-0.5 text-[11px]" :class="grades[insights.typical_grade].pill">{{ grades[insights.typical_grade].label }}</span>
                </div>

                <div v-if="holding.credit_limit" class="mt-2">
                    <div class="flex justify-between gap-3 text-sm">
                        <span class="text-fin-black">{{ percent(holding.credit_utilization, 1) }} used</span>
                        <span class="text-fin-grey-600">{{ money(holding.available_credit) }} of {{ money(holding.credit_limit) }} available</span>
                    </div>
                    <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-fin-grey-100">
                        <div class="h-full rounded-full" :class="barColor" :style="{ width: `${Math.min(100, holding.credit_utilization ?? 0)}%` }" />
                    </div>
                </div>

                <ul class="mt-2.5 flex flex-col gap-1.5 text-xs text-fin-grey-600">
                    <li v-if="insights.typical_utilization !== null">
                        A typical statement reports <strong class="font-medium text-fin-black">{{ percent(insights.typical_utilization, 1) }}</strong>.
                        <template v-if="insights.paydown_for_good > 0"> Pay {{ money(insights.paydown_for_good) }} before it closes to report under {{ insights.good_threshold }}%.</template>
                        <template v-else-if="insights.paydown_for_excellent > 0"> Pay {{ money(insights.paydown_for_excellent) }} before it closes to report under {{ insights.excellent_threshold }}%.</template>
                    </li>
                    <li v-else>Add the card's credit limit to see how much of it each statement reports.</li>
                    <li>
                        Best day for a big purchase: <strong class="font-medium text-fin-black">{{ dayOfMonth(insights.best_purchase_on) }}</strong>, not due for {{ insights.best_float_days }} days.
                        <template v-if="!holding.statement_day"> Set the card's statement day to be sure of it.</template>
                    </li>
                    <li v-if="insights.monthly_interest_if_carried > 0">
                        A month's charges left unpaid cost {{ moneyExact(insights.monthly_interest_if_carried) }} in interest, against {{ moneyExact(card.monthly_cashback) }} back.
                    </li>
                    <li v-if="insights.interest_ahead > 0">{{ money(insights.interest_ahead) }} of interest over the statements below, at today's payment.</li>
                </ul>
            </section>
        </div>
    </Card>

    <CardRewardForm :open="rewardForm.open" :card="holding" :reward="rewardForm.reward" @close="rewardForm.open = false" @remove="removeReward" />
    <CardFeeForm :open="feeForm.open" :card="holding" :fee="feeForm.fee" :credit="feeForm.credit" @close="feeForm.open = false" @remove="removeFeeOrCredit" />
    <CardOfferForm :open="offerForm.open" :card="holding" :offer="offerForm.offer" @close="offerForm.open = false" @remove="removeOffer" />
    <CardComparisonDialog v-if="comparison" :open="isComparing" :name="holding.name" :card="card" :verdict="verdict" @close="isComparing = false" />
</template>
