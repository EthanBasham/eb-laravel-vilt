<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import Card from './Card.vue';
import { asDate, money } from '../lib/format';

/**
 * The quick balance update: every asset and liability in one form, each with
 * one input for what it is worth or owed now, so a month's statements can be
 * typed straight in.
 *
 * Compact rather than a list: each holding is a name beside its input, the
 * pairs set side by side and wrapping, group by group in the page's order.
 * An account holding others is worth their sum, so each account inside it
 * stands as a pair of its own ("401(k) › Fidelity") and the outer one gets
 * none. An account itemised by positions shows its value with no input: its
 * positions set it.
 *
 * Given a month gone by, it records how things stood at that month's end:
 * it starts from the balances recorded by then and leaves today's alone.
 *
 * For now, an account matched to a bank connected through Plaid starts from
 * Plaid's balance when that is later news (`fills`), marked with where it
 * came from; nothing is kept until the form is saved.
 */
const props = defineProps({
    // The page's sides, as [{ key, title, groups: { group: [holding] } }].
    sides: { type: Array, required: true },
    // The accounts inside each compound holding, by its id.
    accountsInside: { type: [Object, Array], default: () => ({}) },
    // A month gone by ("Y-m") to record for; null for now.
    month: { type: String, default: null },
    // The month's name, for the heading.
    label: { type: String, default: '' },
    // Plaid's balances by holding id: { balance, on, source }.
    fills: { type: [Object, Array], default: () => ({}) },
});

const subtitle = computed(() => {
    if (props.month) {
        return `Type in each figure as it stood at the end of ${props.label}. Today's balances stay as they are.`;
    }

    return Object.keys(props.fills).length
        ? 'Figures marked Plaid come from your connected banks. Check them, type in the rest, then save them all at once.'
        : "Type in each figure from this month's statements, then save them all at once.";
});

const emit = defineEmits(['close']);

const inside = (holding) => props.accountsInside[holding.id] ?? [];
const isEditable = (holding) => !holding.positions_count && !holding.children_count;

/*
 * What each group shows, in order: a compound holding is replaced by the
 * accounts inside it, named with it so it is clear whose they are.
 */
const pairsOf = (holdings) => holdings.flatMap((holding) => (holding.children_count
    ? inside(holding).map((account) => ({ ...account, name: `${holding.name} › ${account.name}` }))
    : [holding]));

// Every pair that takes an input.
const editable = computed(() => props.sides.flatMap((side) => Object.values(side.groups).flatMap(pairsOf)).filter(isEditable));

const form = useForm({
    balances: Object.fromEntries(editable.value.map((holding) => [holding.id, props.fills[holding.id]?.balance ?? holding.balance])),
});

// What a row is worth as the form stands: its new balance if it takes one.
const current = (holding) => {
    if (holding.children_count) {
        return inside(holding).reduce((sum, account) => sum + current(account), 0);
    }

    return isEditable(holding) ? Number(form.balances[holding.id]) || 0 : holding.value;
};

/*
 * Focusing an input selects its figure, so typing replaces it outright. Left
 * a tick, because the mouseup that ends a click would otherwise drop the
 * selection again and leave a caret.
 */
const selectAll = (event) => {
    const input = event.target;

    setTimeout(() => input.select());
};

// Plaid's figure is still in the input, so its note still holds.
const fillOf = (holding) => {
    const fill = props.fills[holding.id];

    return fill && form.balances[holding.id] === fill.balance ? fill : null;
};

const totalOf = (side) => Object.values(side.groups).flat().reduce((sum, holding) => sum + current(holding), 0);

const save = () => {
    form
        .transform((data) => ({ month: props.month, balances: Object.entries(data.balances).map(([id, balance]) => ({ id: Number(id), balance })) }))
        .post('/finance/glance/balance-updates', { preserveScroll: true, onSuccess: () => emit('close') });
};

// Validation errors arrive keyed by list position; any of them is shown once
// above the form, since a single figure is rarely wrong in more than one way.
const errorMessages = computed(() => [...new Set(Object.values(form.errors))]);
</script>

<template>
    <Card :title="month ? `Balance update for ${label}` : 'Quick balance update'" :subtitle="subtitle">
        <template #actions>
            <button type="button" class="fin-btn fin-btn-quiet" @click="emit('close')">Cancel</button>
            <button type="button" class="fin-btn fin-btn-primary" :disabled="form.processing" @click="save">Save balances</button>
        </template>

        <form class="flex flex-col gap-6" @submit.prevent="save">
            <ul v-if="errorMessages.length" class="rounded-xl bg-fin-red-100 px-4 py-3 text-sm text-fin-red-600">
                <li v-for="message in errorMessages" :key="message">{{ message }}</li>
            </ul>

            <section v-for="side in sides" :key="side.key">
                <div class="mb-2 flex items-baseline gap-3">
                    <h3 class="text-sm font-semibold text-fin-black">{{ side.title }}</h3>
                    <span class="text-sm font-medium tabular-nums text-fin-grey-600">{{ money(totalOf(side)) }}</span>
                </div>

                <p v-if="!Object.keys(side.groups).length" class="text-sm text-fin-grey-500">{{ side.empty }}</p>

                <div v-for="(holdings, group) in side.groups" :key="group" class="mt-3">
                    <p class="mb-1.5 text-xs font-medium text-fin-grey-500">{{ group }}</p>

                    <div class="flex flex-wrap gap-2">
                        <label
                            v-for="holding in pairsOf(holdings)" :key="holding.id"
                            class="flex items-center gap-2 rounded-xl border border-fin-grey-200 bg-fin-cream-50 py-1.5 pl-3 pr-1.5"
                            :title="holding.type_label"
                        >
                            <span class="text-sm text-fin-charcoal">{{ holding.name }}</span>

                            <span v-if="isEditable(holding)" class="fin-field has-prefix relative block w-32">
                                <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-fin-grey-400">$</span>
                                <input
                                    v-model.number="form.balances[holding.id]" type="number" min="0" step="0.01" required
                                    class="text-right tabular-nums" @focus="selectAll"
                                >
                            </span>
                            <span v-else class="pr-1.5 text-sm tabular-nums text-fin-grey-500" title="Set by its positions">{{ money(holding.value) }}</span>
                            <span
                                v-if="fillOf(holding)" class="rounded-full bg-fin-green-50 px-2 py-0.5 text-[11px] text-fin-green-600"
                                :title="`From ${fillOf(holding).source}. Was ${money(holding.balance)}.`"
                            >Plaid · {{ asDate(fillOf(holding).on, { month: 'short', day: 'numeric' }) }}</span>
                        </label>
                    </div>
                </div>
            </section>

            <div class="flex justify-end gap-2">
                <button type="button" class="fin-btn fin-btn-quiet" @click="emit('close')">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">Save balances</button>
            </div>
        </form>
    </Card>
</template>
