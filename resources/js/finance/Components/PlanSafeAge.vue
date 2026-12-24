<script setup>
import { useHttp } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import { takenEarly } from '../lib/bridge';

/**
 * The youngest age a plan could retire at and last in so many markets out of
 * a hundred. Several hundred runs an age tried, so only when asked.
 */
const props = defineProps({
    plan: { type: Object, required: true },
});

const request = useHttp({ percent: 85 });
const answer = ref(null);

const ask = () => {
    answer.value = null;
    request.cancel();
    request.post(`/finance/plans/${props.plan.id}/safe-age`).then((result) => { answer.value = result; }).catch(() => {});
};

// An answer is of the plan as it was.
watch([() => props.plan, () => request.percent], () => {
    request.cancel();
    answer.value = null;
});

const headline = computed(() => {
    const { status, age, percent, success_rate: rate, best } = answer.value;

    if (status === 'share') return `${props.plan.name} spends a share of what is left each year, so it lasts in any market.`;
    if (status === 'never') return `None. Even working to the end, ${props.plan.name} lasts in ${best}% of markets, short of ${percent}%.`;
    if (status === 'now') return `${age}, now: ${props.plan.name} lasts in ${rate}% of markets.`;

    return `${age}. ${props.plan.name} lasts in ${rate}% of markets from there.`;
});

const notes = computed(() => {
    const { sooner, age, bridge, lacks_premium: lacksPremium } = answer.value;

    return [
        sooner !== null && `Retired a year sooner, at ${age - 1}, it lasts in ${sooner}%. The odds are good to within 3 or 4 points, so ages either side are close calls.`,
        takenEarly(bridge) && `In a steady market, ${takenEarly(bridge)}.`,
        lacksPremium && 'No health insurance before 65 is counted: this plan has no premium set.',
    ].filter(Boolean);
});
</script>

<template>
    <div class="mt-6 border-t border-fin-grey-100 pt-5">
        <form class="flex flex-wrap items-end gap-3" @submit.prevent="ask">
            <Field label="Or the earliest age that lasts in" suffix="% of markets" class="w-56">
                <input v-model="request.percent" type="number" step="1" min="50" max="99" required>
            </Field>
            <button type="submit" class="fin-btn fin-btn-primary" :disabled="request.processing">{{ request.processing ? 'Trying ages…' : 'Find it' }}</button>
            <span v-if="request.processing" class="pb-2 text-xs text-fin-grey-500">This can take ten seconds or so.</span>
        </form>
        <p v-if="request.errors.percent" class="mt-2 text-xs text-fin-red-600">{{ request.errors.percent }}</p>

        <div aria-live="polite">
            <div v-if="answer" class="mt-4 flex flex-col gap-2">
                <p class="text-sm font-medium text-fin-black">{{ headline }}</p>
                <p v-for="note in notes" :key="note" class="text-sm text-fin-charcoal">{{ note }}</p>
            </div>
        </div>
    </div>
</template>
