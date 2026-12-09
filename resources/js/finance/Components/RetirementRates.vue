<script setup>
import { useForm } from '@inertiajs/vue3';

/**
 * A retirement tab's own inflation and growth, which every strategy on it is
 * run under: the tab's rather than any one strategy's, so a comparison is of
 * what the strategies do, not of what each assumes. Saved as soon as either
 * is changed (Enter saves too); the page comes back worked out again.
 *
 * A blank is a real answer, and each field's placeholder and hover text say
 * what it follows.
 */
const props = defineProps({
    // 'conversions' or 'withdrawals': whose rates these are.
    tab: { type: String, required: true },
    // { inflation_rate, growth_rate }, either null for blank.
    rates: { type: Object, required: true },
    // What a blank inflation shows, and says it follows.
    inflationPlaceholder: { type: String, required: true },
    inflationHint: { type: String, required: true },
    // The fleet's blended rate: what a blank growth comes to overall.
    growthRate: { type: Number, required: true },
});

const form = useForm({ inflation_rate: props.rates.inflation_rate, growth_rate: props.rates.growth_rate });

// An emptied number field is '', which is a blank: follow the fallback.
form.transform((data) => Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])));

const save = () => {
    if (!form.isDirty) return;

    form.put(`/finance/retirement/rates/${props.tab}`, {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
};
</script>

<template>
    <form class="flex flex-wrap items-center gap-3" aria-label="Rates every strategy is run at" @submit.prevent="save">
        <label class="flex items-center gap-2 text-xs font-medium text-fin-grey-600" :title="inflationHint">
            Inflation
            <span class="fin-field relative block">
                <input v-model.number="form.inflation_rate" type="number" min="-5" max="15" step="0.1" class="!w-24 !pr-8" :placeholder="inflationPlaceholder" :aria-invalid="!!form.errors.inflation_rate" @change="save">
                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-fin-grey-400">%</span>
            </span>
        </label>
        <label class="flex items-center gap-2 text-xs font-medium text-fin-grey-600" :title="`Every account grows at this. Blank grows each at its own holdings' rate, ${growthRate}% blended.`">
            Growth
            <span class="fin-field relative block">
                <input v-model.number="form.growth_rate" type="number" min="-10" max="20" step="0.1" class="!w-24 !pr-8" :placeholder="String(growthRate)" :aria-invalid="!!form.errors.growth_rate" @change="save">
                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-fin-grey-400">%</span>
            </span>
        </label>
        <span v-if="form.errors.inflation_rate || form.errors.growth_rate" class="text-xs text-fin-red-600" role="alert">{{ form.errors.inflation_rate || form.errors.growth_rate }}</span>
    </form>
</template>
