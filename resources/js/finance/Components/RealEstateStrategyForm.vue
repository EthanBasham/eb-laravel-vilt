<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';

/**
 * Build or edit one real estate strategy: how it pays for each property it
 * buys, how many it stops at, whether it borrows against what it owns, and
 * when it exchanges a rental (1031). Everything else — the property, the
 * loans on offer, the cash put in — is the plan's, shared by every
 * strategy.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    strategy: { type: Object, default: null },
    financing: { type: Object, required: true },
    equitySources: { type: Object, required: true },
    exchangeTriggers: { type: Object, required: true },
    exchangeTargets: { type: Object, required: true },
});

const emit = defineEmits(['close']);

const dialog = ref(null);

const blank = {
    name: '',
    financing: 'mortgage',
    down_percent: 25,
    max_properties: null,
    equity_source: 'none',
    equity_max_ltv: 75,
    exchange_trigger: 'none',
    exchange_return: 8,
    exchange_hold_years: 5,
    exchange_year: new Date().getFullYear() + 5,
    exchange_into: 'larger',
};

// Saved blank when the choice they belong to isn't made: offered at the default again.
const conditional = ['down_percent', 'equity_max_ltv', 'exchange_return', 'exchange_hold_years', 'exchange_year', 'exchange_into'];

const form = useForm({ ...blank });

// An emptied number field is '', which is this form's way of saying "blank".
form.transform((data) => Object.fromEntries(Object.entries(data).map(([key, value]) => [key, value === '' ? null : value])));

watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();

    Object.keys(blank).forEach((key) => {
        form[key] = props.strategy ? props.strategy[key] : blank[key];
    });

    conditional.filter((key) => form[key] === null).forEach((key) => { form[key] = blank[key]; });
}, { immediate: true });

const way = computed(() => props.financing[form.financing]);

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    if (props.strategy) {
        form.patch(`/finance/real-estate/strategies/${props.strategy.id}`, options);
    } else {
        form.post('/finance/real-estate/strategies', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="strategy ? `Edit ${strategy.name}` : 'Build a real estate strategy'" @close="emit('close')">
        <form class="flex flex-col gap-5" @submit.prevent="save">
            <Field label="Name" :error="form.errors.name">
                <input v-model="form.name" type="text" required maxlength="80" placeholder="25% down">
            </Field>

            <div class="grid items-start gap-4 sm:grid-cols-2">
                <Field label="Pay for each purchase with" :hint="way.description" :error="form.errors.financing">
                    <select v-model="form.financing">
                        <option v-for="(option, key) in financing" :key="key" :value="key">{{ option.label }}</option>
                    </select>
                </Field>
                <Field v-if="form.financing === 'mortgage'" label="Down payment" suffix="%" hint="Of the price. The plan sets the rate and term." :error="form.errors.down_percent">
                    <input v-model.number="form.down_percent" type="number" min="0" max="100" step="0.5" required>
                </Field>
            </div>

            <Field label="Stop after buying" suffix="properties" hint="Blank keeps buying whenever the cash allows." :error="form.errors.max_properties">
                <input v-model.number="form.max_properties" type="number" min="0" max="100" step="1" placeholder="No limit">
            </Field>

            <fieldset>
                <legend class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-fin-grey-400">Using equity to buy</legend>
                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <Field label="Borrow against what it owns" :hint="equitySources[form.equity_source].description" :error="form.errors.equity_source">
                        <select v-model="form.equity_source">
                            <option v-for="(option, key) in equitySources" :key="key" :value="key">{{ option.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="form.equity_source !== 'none'" label="Up to" suffix="%" hint="Of a property's value, all its loans together. Only borrowed when it completes a purchase." :error="form.errors.equity_max_ltv">
                        <input v-model.number="form.equity_max_ltv" type="number" min="1" max="100" step="1" required>
                    </Field>
                </div>
            </fieldset>

            <fieldset>
                <legend class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-fin-grey-400">1031 exchanges</legend>
                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <Field label="Exchange a rental" :hint="exchangeTriggers[form.exchange_trigger].description" :error="form.errors.exchange_trigger">
                        <select v-model="form.exchange_trigger">
                            <option v-for="(option, key) in exchangeTriggers" :key="key" :value="key">{{ option.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="form.exchange_trigger !== 'none'" label="Into" :hint="exchangeTargets[form.exchange_into].description" :error="form.errors.exchange_into">
                        <select v-model="form.exchange_into">
                            <option v-for="(option, key) in exchangeTargets" :key="key" :value="key">{{ option.label }}</option>
                        </select>
                    </Field>
                    <Field v-if="form.exchange_trigger === 'return'" label="When it returns under" suffix="%" hint="Of its equity, in a year. The closer look shows each year's." :error="form.errors.exchange_return">
                        <input v-model.number="form.exchange_return" type="number" min="0" max="100" step="0.5" required>
                    </Field>
                    <Field v-if="form.exchange_trigger === 'return'" label="After holding it" suffix="years" hint="At least, before each exchange." :error="form.errors.exchange_hold_years">
                        <input v-model.number="form.exchange_hold_years" type="number" min="1" max="40" step="1" required>
                    </Field>
                    <Field v-if="form.exchange_trigger === 'year'" label="In December of" :error="form.errors.exchange_year">
                        <input v-model.number="form.exchange_year" type="number" :min="new Date().getFullYear()" :max="new Date().getFullYear() + 40" step="1" required>
                    </Field>
                </div>
            </fieldset>

            <div class="mt-1 flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ strategy ? 'Save changes' : 'Add strategy' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
