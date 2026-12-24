<script setup>
import { Link } from '@inertiajs/vue3';
import FinDialog from './FinDialog.vue';
import { money } from '../lib/format';

/**
 * Why a credit card is worth keeping, or isn't: what each expense earns on
 * it and on the next best card, with its fees and credits. CardComparison's.
 */
defineProps({
    open: { type: Boolean, default: false },
    name: { type: String, required: true },
    // CardBoard's `card`, for its comparison, fees and credits.
    card: { type: Object, required: true },
    verdict: { type: String, required: true },
});

const emit = defineEmits(['close']);
</script>

<template>
    <FinDialog :open="open" :title="`Is ${name} worth keeping?`" @close="emit('close')">
        <p class="text-sm text-fin-grey-600">{{ verdict }}</p>

        <table class="mt-4 w-full text-sm">
            <thead>
                <tr class="text-xs text-fin-grey-500">
                    <th class="pb-2 text-left font-medium">A year</th>
                    <th class="pb-2 pl-3 text-right font-medium">This card</th>
                    <th v-if="card.comparison.other_name" class="pb-2 pl-3 text-right font-medium">{{ card.comparison.other_name }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in card.comparison.rows" :key="row.id" class="border-t border-fin-grey-100">
                    <td class="py-2">{{ row.name }}</td>
                    <td class="py-2 pl-3 text-right font-medium">{{ money(row.here) }}</td>
                    <td v-if="card.comparison.other_name" class="py-2 pl-3 text-right text-fin-grey-600">{{ money(row.elsewhere) }}</td>
                </tr>
                <tr v-if="card.annual_fees > 0" class="border-t border-fin-grey-100">
                    <td class="py-2">Fees</td>
                    <td class="py-2 pl-3 text-right font-medium">{{ money(-card.annual_fees) }}</td>
                    <td v-if="card.comparison.other_name" class="py-2 pl-3 text-right text-fin-grey-500">—</td>
                </tr>
                <tr v-if="card.annual_credits > 0" class="border-t border-fin-grey-100">
                    <td class="py-2">Credits you use</td>
                    <td class="py-2 pl-3 text-right font-medium">{{ money(card.annual_credits) }}</td>
                    <td v-if="card.comparison.other_name" class="py-2 pl-3 text-right text-fin-grey-500">—</td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="border-t border-fin-grey-300 font-semibold">
                    <td class="pt-2.5">You keep</td>
                    <td class="pt-2.5 pl-3 text-right" :class="card.comparison.ahead < 0 ? 'text-fin-red-600' : 'text-fin-green-600'">{{ money(card.comparison.net) }}</td>
                    <td v-if="card.comparison.other_name" class="pt-2.5 pl-3 text-right">{{ money(card.comparison.elsewhere) }}</td>
                </tr>
            </tfoot>
        </table>

        <p v-if="card.comparison.other_name" class="mt-3 text-xs text-fin-grey-500">
            {{ card.comparison.other_name }}'s own fees and credits are left out: you have them either way.
        </p>
        <p v-for="other in card.comparison.unrated" :key="other.id" class="mt-3 text-xs text-fin-grey-500">
            <Link :href="`/finance/fleet/${other.id}`" class="font-medium text-fin-green-600 hover:underline">{{ other.name }}</Link> isn't compared: its cashback rate isn't set.
        </p>
    </FinDialog>
</template>
