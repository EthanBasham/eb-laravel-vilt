<script setup>
import { router } from '@inertiajs/vue3';
import { IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { ref } from 'vue';
import Card from './Card.vue';
import ScenarioForm from './ScenarioForm.vue';
import { asMonth, colorOf, duration, money } from '../lib/format';

/**
 * The scenarios down the side and the plans across the top, with a box to
 * switch each one on for each plan.
 */
const props = defineProps({
    scenarios: { type: Array, required: true },
    plans: { type: Array, required: true },
    kinds: { type: Object, required: true },
    max: { type: Number, required: true },
    expenses: { type: Array, required: true },
    pay: { type: Array, required: true },
    properties: { type: Array, required: true },
});

const form = ref({ open: false, scenario: null });

// The boxes show what the server last said, and wait while it works the
// plans out again: every figure on the page depends on them.
const isSwitching = ref(false);

const toggle = (plan, scenario, event) => {
    const url = `/finance/plans/${plan.id}/scenarios/${scenario.id}`;
    const isOn = event.target.checked;
    const options = {
        preserveScroll: true,
        onStart: () => { isSwitching.value = true; },
        onFinish: () => {
            isSwitching.value = false;
            // Unchanged props redraw nothing, so a refused click is undone here.
            event.target.checked = props.plans.find((candidate) => candidate.id === plan.id)?.scenario_ids.includes(scenario.id) ?? false;
        },
    };

    if (isOn) {
        router.put(url, {}, options);
    } else {
        router.delete(url, options);
    }
};

const remove = (scenario) => {
    const uses = scenario.plans.length ? ` It is switched on for ${scenario.plans.join(', ')}.` : '';

    if (window.confirm(`Remove ${scenario.name}?${uses}`)) {
        router.delete(`/finance/scenarios/${scenario.id}`, { preserveScroll: true });
    }
};

const nameIn = (list, id) => list.find((item) => item.id === id)?.name;

// What it comes to in a line, blanks left out.
const details = (scenario) => {
    const down = scenario.down_percent >= 100 ? 'all cash' : `${scenario.down_percent}% down`;

    const isProperty = ['sell', 'rent_out'].includes(scenario.kind);

    return [
        isProperty && (nameIn(props.properties, scenario.holding_id) ?? 'The property is gone: pick another'),
        scenario.kind === 'sell' && `${scenario.selling_percent}% to sell`,
        scenario.monthly_rent && `rents for ${money(scenario.monthly_rent)} a month`,
        scenario.price && `${money(scenario.price)}, ${down}`,
        scenario.windfall_amount && money(scenario.windfall_amount),
        scenario.kind === 'job' && (scenario.loses_all_pay ? 'All pay' : nameIn(props.pay, scenario.lost_flow_id) ?? 'The income it stopped is gone: pick another'),
        scenario.kind === 'job' && `stops for ${duration(scenario.months)}`,
        scenario.interim_monthly_income && `${money(scenario.interim_monthly_income)} a month meanwhile`,
        scenario.pay_after_percent !== null && scenario.pay_after_percent !== 100 && `then ${scenario.pay_after_percent}% of it`,
        scenario.upfront_cost && `${money(scenario.upfront_cost)} once`,
        scenario.monthly_cost && `${money(scenario.monthly_cost)} a month${scenario.months ? ` for ${duration(scenario.months)}` : ''}`,
        scenario.replaces_flow_id && nameIn(props.expenses, scenario.replaces_flow_id) && `ends ${nameIn(props.expenses, scenario.replaces_flow_id)}`,
    ].filter(Boolean).join(' · ');
};
</script>

<template>
    <Card title="Scenarios" subtitle="What if it happens? Switch each one on for the plans to try it on." flush>
        <template #actions>
            <button type="button" class="fin-btn fin-btn-quiet" :disabled="scenarios.length >= max" :title="scenarios.length >= max ? `${max} scenarios is as many as can be kept` : undefined" @click="form = { open: true, scenario: null }"><IconPlus :size="16" /> Scenario</button>
        </template>

        <p v-if="!scenarios.length" class="px-5 pb-5 text-sm text-fin-grey-500">
            None yet. Add a house, a car, a child, time out of work, a windfall or a property sold, and see what it does to each plan.
        </p>

        <div v-else class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                        <th class="px-5 py-2.5 font-medium">Scenario</th>
                        <th v-for="(plan, index) in plans" :key="plan.id" class="px-3 py-2.5 text-center font-medium">
                            <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 shrink-0 rounded-full" :style="{ backgroundColor: colorOf(index) }" aria-hidden="true" />{{ plan.name }}</span>
                        </th>
                        <th class="px-3 py-2.5"><span class="sr-only">Edit or remove</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="scenario in scenarios" :key="scenario.id" class="border-b border-fin-grey-100 last:border-b-0">
                        <th scope="row" class="px-5 py-2.5 text-left font-normal">
                            <span class="font-medium text-fin-black">{{ scenario.name }}</span>
                            <span class="text-fin-grey-500"> · {{ asMonth(`${scenario.starts_on}-01`) }}</span>
                            <span v-if="scenario.is_past" class="block text-xs text-fin-red-600">This month has passed, so no plan counts it. Give it a new date, or remove it if it happened.</span>
                            <span class="block text-xs text-fin-grey-500">{{ details(scenario) }}</span>
                        </th>
                        <td v-for="plan in plans" :key="plan.id" class="px-3 py-2.5 text-center">
                            <input
                                type="checkbox" class="h-4 w-4 accent-fin-green-600" :checked="plan.scenario_ids.includes(scenario.id)"
                                :disabled="isSwitching" :aria-label="`${scenario.name} in ${plan.name}`" @change="toggle(plan, scenario, $event)"
                            >
                        </td>
                        <td class="whitespace-nowrap px-3 py-2.5 text-right">
                            <button type="button" class="fin-icon-btn" :aria-label="`Edit ${scenario.name}`" @click="form = { open: true, scenario }"><IconPencil :size="15" /></button>
                            <button type="button" class="fin-icon-btn" :aria-label="`Remove ${scenario.name}`" @click="remove(scenario)"><IconTrash :size="15" /></button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <ScenarioForm :open="form.open" :scenario="form.scenario" :kinds="kinds" :expenses="expenses" :pay="pay" :properties="properties" @close="form.open = false" />
    </Card>
</template>
