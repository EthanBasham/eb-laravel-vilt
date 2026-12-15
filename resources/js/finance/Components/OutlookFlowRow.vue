<script setup>
import { router } from '@inertiajs/vue3';
import { IconChevronDown } from '@tabler/icons-vue';
import { computed, reactive, ref, watch } from 'vue';
import YearSliderChart from './YearSliderChart.vue';
import { money, moneyShort, percentSigned, rateTone } from '../lib/format';
import { numberOrNull } from '../lib/input';

/**
 * One income or expense inside an outlook: a row that opens onto its rate and
 * its year-by-year chart.
 *
 * `draft` is what this outlook says about the flow — the rate (null for the
 * flow's own), the years pinned by hand, and which of those the rate starts
 * again from — and it is what gets saved, whole, on every change. It is kept here rather than read back off the props each
 * time because changes can outrun the server: drag two years in quick
 * succession and the second save has to carry the first, which the props do
 * not show yet.
 */
const props = defineProps({
    flow: { type: Object, required: true },
    outlookId: { type: Number, required: true },
    retirementYear: { type: Number, default: null },
    color: { type: String, default: 'var(--color-fin-chart-1)' },
});

const open = ref(false);
const error = ref('');
const inFlight = ref(0);

const saved = () => ({
    rate: props.flow.has_outlook_rate ? props.flow.rate : null,
    pins: Object.fromEntries(props.flow.series.filter((point) => point.is_pinned).map((point) => [point.year, point.amount])),
    restarts: props.flow.series.filter((point) => point.is_restart).map((point) => point.year),
});

const draft = reactive(saved());

// Something other than this row changed the flow's settings — the "apply to
// all" above the list — so take the server's word for it.
watch(() => JSON.stringify(saved()), () => {
    if (inFlight.value === 0) Object.assign(draft, saved());
});

const save = () => {
    error.value = '';
    inFlight.value += 1;

    router.put(`/finance/outlooks/${props.outlookId}/flows/${props.flow.id}`, { annual_growth_rate: draft.rate, overrides: { ...draft.pins }, restarts: [...draft.restarts] }, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => {
            error.value = Object.values(errors)[0] ?? 'That could not be saved.';
            Object.assign(draft, saved());
        },
        onFinish: () => {
            inFlight.value -= 1;
        },
    });
};

const setRate = (event) => {
    draft.rate = numberOrNull(event);
    save();
};

const useOwnRate = () => {
    draft.rate = null;
    save();
};

const pin = (year, amount) => {
    draft.pins = { ...draft.pins, [year]: amount };
    save();
};

// A year the rate started again from stops being one with its pin.
const unpin = (year) => {
    draft.pins = Object.fromEntries(Object.entries(draft.pins).filter(([pinned]) => Number(pinned) !== year));
    draft.restarts = draft.restarts.filter((restart) => restart !== year);
    save();
};

// The years after a pinned one carry on from it at the rate, or go back to
// leaving it as a year on its own.
const restart = (year) => {
    draft.restarts = [...draft.restarts, year];
    save();
};

const unrestart = (year) => {
    draft.restarts = draft.restarts.filter((restarted) => restarted !== year);
    save();
};

const clearPins = () => {
    draft.pins = {};
    draft.restarts = [];
    save();
};

// The server's series with the draft's pins laid over it, so a year just
// dragged shows where it was put before the server has answered. The years
// after a restart only move once it has: the server works those out.
const points = computed(() => props.flow.series.map((point) => {
    const isPinned = point.year in draft.pins;

    return { ...point, amount: isPinned ? draft.pins[point.year] : point.unpinned, is_pinned: isPinned, is_restart: isPinned && draft.restarts.includes(point.year) };
}));

const pinnedCount = computed(() => points.value.filter((point) => point.is_pinned).length);
const rate = computed(() => draft.rate ?? props.flow.own_rate);
// A one-time amount has nothing to compound, and a share of an income grows
// as the income does, so neither takes a rate here.
const takesRate = computed(() => !props.flow.is_one_time && !props.flow.percent);
</script>

<template>
    <div class="border-t border-fin-grey-100">
        <button type="button" class="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-left hover:bg-fin-cream-50" :aria-expanded="open" @click="open = !open">
            <span class="min-w-[14rem] flex-1">
                <span class="font-medium text-fin-black">{{ flow.name }}</span>
                <span class="ml-2 text-xs text-fin-grey-500">{{ flow.category_label }} · {{ flow.frequency_label }}<template v-if="flow.direction === 'income'"> · {{ flow.taxation_label ?? 'Not taxed' }}<template v-if="flow.taxation && flow.taxed_portion < 100"> ({{ flow.taxed_portion }}%)</template></template></span>
                <span v-if="flow.holding_name" class="ml-2 whitespace-nowrap rounded-full bg-fin-navy-100 px-2 py-0.5 text-[11px] text-fin-navy-700">{{ flow.holding_name }}</span>
            </span>

            <span v-if="takesRate" class="whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium" :class="rateTone(flow.direction, rate)">
                {{ percentSigned(rate) }} / yr<template v-if="draft.rate === null && flow.own_is_inflation"> · inflation</template>
            </span>
            <span v-if="pinnedCount" class="whitespace-nowrap rounded-full bg-fin-gold-100 px-2 py-0.5 text-[11px] font-medium text-fin-gold-600">
                {{ pinnedCount }} {{ pinnedCount === 1 ? 'year' : 'years' }} by hand
            </span>

            <span class="w-28 text-right text-sm tabular-nums text-fin-charcoal">{{ money(points[0]?.amount) }}<span class="block text-[11px] text-fin-grey-500">this year</span></span>
            <span class="w-24 text-right text-sm font-medium tabular-nums text-fin-black">{{ moneyShort(flow.total) }}<span class="block text-[11px] font-normal text-fin-grey-500">whole plan</span></span>

            <IconChevronDown :size="18" class="shrink-0 text-fin-grey-400 transition-transform" :class="{ 'rotate-180': open }" />
        </button>

        <div v-if="open" class="flex flex-col gap-4 border-t border-fin-grey-100 bg-fin-white px-5 pb-5 pt-4">
            <div class="flex flex-wrap items-end gap-x-4 gap-y-3">
                <label v-if="takesRate" class="block">
                    <span class="mb-1 block text-xs font-medium text-fin-grey-600">Change each year</span>
                    <span class="relative block w-36">
                        <input :value="rate" type="number" min="-50" max="50" step="0.1" class="!pr-14" @change="setRate">
                        <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-fin-grey-400">% / yr</span>
                    </span>
                </label>
                <p v-else-if="flow.percent" class="text-sm text-fin-grey-600">{{ flow.frequency_label }}: it rises and falls with that income here, years set by hand included. Set a year of its own by hand below.</p>
                <p v-else class="text-sm text-fin-grey-600">A one-time amount: it lands in its own year, and no rate applies. Move it by hand below.</p>

                <button v-if="draft.rate !== null && takesRate" type="button" class="fin-btn fin-btn-quiet" @click="useOwnRate">
                    Use its own rate ({{ flow.own_is_inflation ? 'inflation, ' : '' }}{{ percentSigned(flow.own_rate) }})
                </button>
                <p v-else-if="takesRate" class="pb-2 text-xs text-fin-grey-500">
                    <template v-if="flow.own_is_inflation">Its own rate: inflation-adjusted in Income &amp; expenses, so it follows your inflation rate.</template>
                    <template v-else>Its own rate, from Income &amp; expenses. A negative rate is a steady decrease.</template>
                </p>

                <button v-if="pinnedCount" type="button" class="fin-btn fin-btn-quiet ml-auto" @click="clearPins">Clear the years set by hand</button>
            </div>

            <p v-if="error" class="text-xs text-fin-red-600" role="alert">{{ error }}</p>

            <YearSliderChart :points="points" :color="color" :retirement-year="retirementYear" :label="flow.name" :restartable="takesRate" @pin="pin" @unpin="unpin" @restart="restart" @unrestart="unrestart" />
        </div>
    </div>
</template>
