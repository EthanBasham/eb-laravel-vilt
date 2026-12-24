<script setup>
import { useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Card from './Card.vue';
import Field from './Field.vue';
import PlanSafeAge from './PlanSafeAge.vue';
import { reachesPenaltyFree, takenEarly } from '../lib/bridge';
import { money } from '../lib/format';
import { oddsTone } from '../lib/odds';

/**
 * What it would take for a plan to last, retired at an age that is only
 * tried: how much more to save, or how much less to spend, each on its own.
 *
 * Asked for with useHttp rather than an Inertia visit, since nothing else on
 * the page changes and nothing is kept.
 */
const props = defineProps({
    plans: { type: Array, required: true },
    profile: { type: Object, required: true },
});

const planId = ref(props.plans[0]?.id);
const plan = computed(() => props.plans.find((candidate) => candidate.id === planId.value) ?? props.plans[0]);
const isRetired = computed(() => plan.value.assumptions.retirement_age <= props.profile.age);

const request = useHttp({ retirement_age: Math.max(props.profile.age, Math.min(props.plans[0]?.assumptions.retirement_age ?? 65, 55)) });

// The answer, with the plan it is of.
const answer = ref(null);

const ask = () => {
    const name = plan.value.name;

    answer.value = null;
    request.cancel();
    // A refusal is shown from `request.errors`, and an overtaken request has no answer.
    request.post(`/finance/plans/${plan.value.id}/target`).then((result) => { answer.value = { ...result, name }; }).catch(() => {});
};

// Someone retired already has no age to pick: theirs is kept. Set as the plan
// is chosen, since a change of age while asking would call the question off.
watch([isRetired, () => props.profile.age], () => {
    if (isRetired.value) request.retirement_age = props.profile.age;
}, { immediate: true });

// An answer is of the plans as they were: an edit, or another choice, ends it.
watch([() => props.plans, planId, () => request.retirement_age], () => {
    request.cancel();
    answer.value = null;
});

const less = (cut) => `${cut.percent}% less, ${money(cut.monthly)} a month`;

const changes = computed(() => {
    const { save, spend, spend_retired: spendRetired, working_years: years, age } = answer.value;

    return [
        years > 0 && {
            label: 'Save more until then',
            isEnough: save !== null,
            value: save === null ? 'Not enough alone' : `${money(save)} more a month`,
            note: save === null ? 'Even saving as much again as you are paid would not do it.' : `From January until you retire at ${age}, into taxable savings, by spending less or earning more after tax.`,
        },
        years > 0 && {
            label: 'Spend less from January on',
            isEnough: spend !== null,
            value: spend === null ? 'Not enough alone' : less(spend),
            note: spend === null ? 'Even spending nothing on living would not do it.' : 'For good, before and after you retire. What it frees while you work is saved.',
        },
        {
            label: years > 0 ? 'Spend less once retired' : 'Spend less',
            isEnough: spendRetired !== null,
            value: spendRetired === null ? 'Not enough alone' : less(spendRetired),
            note: spendRetired === null ? 'Even spending nothing on living would not do it.' : 'Every retired year.',
        },
    ].filter(Boolean);
});

const headline = computed(() => {
    const { status, age, name, short_at_age: short } = answer.value;

    if (status === 'share') return `${name} spends a share of what is left each year, so it never runs out. It can get lean: see its leanest retired year above.`;
    if (status === 'lasts') return `${name} lasts in a steady market, retired at ${age}.`;

    const verdict = changes.value.some((change) => change.isEnough) ? 'What would make it last, each by itself:' : 'No one change here is enough by itself.';

    return `Retired at ${age}, ${name} runs out at ${short}. ${verdict}`;
});

const bridge = computed(() => {
    const { bridge: found } = answer.value;

    if (!found) return '';
    if (reachesPenaltyFree(found)) return `As the plan stands, the ${money(found.opens_with)} you could reach without a penalty lasts until 59½.`;

    return `As the plan stands, the ${money(found.opens_with)} you could reach without a penalty is gone at ${found.gone_at_age}${takenEarly(found) ? `: ${takenEarly(found)}, already counted here` : ''}.`;
});
</script>

<template>
    <Card title="What would it take?" subtitle="Pick an age to retire at, and see what would make the money last. Nothing here changes a plan.">
        <form class="flex flex-wrap items-end gap-3" @submit.prevent="ask">
            <Field v-if="plans.length > 1" label="Plan" class="w-56">
                <select v-model="planId">
                    <option v-for="option in plans" :key="option.id" :value="option.id">{{ option.name }}</option>
                </select>
            </Field>
            <Field v-if="!isRetired" label="Retire at" class="w-28">
                <input v-model="request.retirement_age" type="number" step="1" :min="profile.age" :max="profile.life_expectancy - 1" required>
            </Field>
            <button type="submit" class="fin-btn fin-btn-primary" :disabled="request.processing">{{ request.processing ? 'Working it out…' : 'Work it out' }}</button>
        </form>
        <p v-if="request.errors.retirement_age" class="mt-2 text-xs text-fin-red-600">{{ request.errors.retirement_age }}</p>

        <div aria-live="polite">
            <div v-if="answer" class="mt-5 flex flex-col gap-4">
                <p class="text-sm font-medium text-fin-black">{{ headline }}</p>

                <dl v-if="answer.status === 'short'" class="grid gap-3 md:grid-cols-3">
                    <div v-for="change in changes" :key="change.label" class="rounded-xl border border-fin-grey-200 bg-fin-cream-50 px-4 py-3">
                        <dt class="text-xs font-medium text-fin-grey-600">{{ change.label }}</dt>
                        <dd class="mt-1 text-lg font-semibold text-fin-black">{{ change.value }}</dd>
                        <dd class="mt-1 text-xs leading-relaxed text-fin-grey-500">{{ change.note }}</dd>
                    </div>
                </dl>

                <p v-if="answer.odds" class="text-sm text-fin-charcoal">As the plan stands, retired at {{ answer.age }} it lasts in <span class="font-semibold" :class="oddsTone(answer.odds.success_rate)">{{ answer.odds.success_rate }}%</span> of markets, good and bad.</p>
                <p v-if="bridge" class="text-sm text-fin-charcoal">{{ bridge }}</p>
                <p v-if="answer.lacks_premium" class="text-sm text-fin-charcoal">No health insurance before 65 is counted: this plan has no premium set.</p>

                <p v-if="answer.status === 'short'" class="text-xs leading-relaxed text-fin-grey-500">
                    In today's dollars, rising with prices, and just enough to last to {{ profile.life_expectancy }} in a steady market, so leave room for worse. Spending is what you live on: loan payments, rentals, health insurance and scenarios stay as they are, and a plan that buys rentals buys the same ones. The monthly figure is the first year's.
                </p>
            </div>
        </div>

        <PlanSafeAge v-if="!isRetired" :plan="plan" />
    </Card>
</template>
