<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import LineChart from './LineChart.vue';
import { asMonth, chartColors, money, moneyExact } from '../lib/format';

/**
 * Under a retirement account's or HSA's figures: whose money goes in, how
 * much of the year's limit that uses, and its value over the past year.
 * Every figure is ContributionBoard's.
 */
const props = defineProps({
    holding: { type: Object, required: true },
    contributions: { type: Object, required: true },
    // The paycheck lines paid into it.
    payroll: { type: Array, required: true },
    // Its balance at each month's last update, newest first.
    months: { type: Array, required: true },
});

const emit = defineEmits(['edit']);

const limit = computed(() => props.contributions.limit);
const shareOf = (year) => Math.min(100, (year.planned / year.limit) * 100);

const noteOn = (year) => {
    if (year.room < 0) return `${money(-year.room)} over. Take ${moneyExact(-year.room / 12)} a month off to stay under.`;
    if (year.room === 0) return 'Planned to the limit.';
    if (year.monthly_to_fill === null) return `${money(year.room)} of room not planned for.`;

    return `Add ${moneyExact(year.monthly_to_fill)} a month${year.months_left < 12 ? ` for the ${year.months_left} months left` : ''} to reach it.`;
};

const recent = computed(() => props.months.slice(0, 13).reverse());
const series = computed(() => [{ label: 'Value', color: chartColors[0], area: true, points: recent.value.map(({ balance }, index) => ({ x: index, y: balance })) }]);
const monthAt = (index) => (recent.value[index] ? asMonth(`${recent.value[index].month}-01`) : '');

const taxNote = computed(() => {
    if (props.holding.type === 'hsa') return 'Never taxed when spent on medical costs.';

    return props.holding.tax_type === 'roth' ? 'Roth: already taxed, so nothing is owed on it in retirement.' : 'Traditional: taxed as income when you take it out.';
});
</script>

<template>
    <div class="grid gap-x-10 gap-y-6 md:grid-cols-2 xl:grid-cols-3">
        <section aria-labelledby="contributions">
            <h3 id="contributions" class="text-xs font-medium text-fin-grey-500">Contributions a month</h3>
            <dl class="mt-2 text-sm">
                <div class="flex justify-between gap-3 py-1">
                    <dt class="text-fin-black">You</dt>
                    <dd class="font-medium text-fin-black">{{ moneyExact(contributions.own) }}</dd>
                </div>
                <div v-if="contributions.employer" class="flex justify-between gap-3 py-1">
                    <dt class="text-fin-black">Your employer</dt>
                    <dd class="font-medium text-fin-black">{{ moneyExact(contributions.employer) }}</dd>
                </div>
            </dl>
            <p class="mt-2 text-xs text-fin-grey-600">
                <template v-if="payroll.length">
                    Set by
                    <template v-for="(line, index) in payroll" :key="line.id">
                        <Link :href="`/finance/paychecks/${line.flow_id}`" class="font-medium text-fin-green-600 hover:underline">{{ line.label }}</Link> from {{ line.job }}<template v-if="index < payroll.length - 1">, </template>
                    </template>.
                </template>
                <template v-if="contributions.employer && limit">{{ ' ' }}Your employer's part {{ limit.counts_employer ? 'counts toward your limit.' : "doesn't use up your limit." }}</template>
                {{ ' ' }}{{ taxNote }}
            </p>
            <p v-if="holding.tax_type === 'roth' && holding.contributed === null" class="mt-2 text-xs text-fin-grey-600">
                <button type="button" class="font-medium text-fin-green-600 hover:underline" @click="emit('edit')">Add what you've paid in</button> to see how much you could take out at any age.
            </p>
        </section>

        <section v-if="limit" aria-labelledby="contribution-limit">
            <h3 id="contribution-limit" class="text-xs font-medium text-fin-grey-500">
                {{ limit.is_family ? 'Yearly limit, shared by the household' : limit.others.length ? `Yearly limit, shared by your ${limit.accounts}` : 'Your yearly limit' }}
            </h3>
            <div v-for="year in limit.years" :key="year.year" class="mt-2.5">
                <div class="flex justify-between gap-3 text-sm">
                    <span class="font-medium text-fin-black">{{ year.year }}</span>
                    <span class="text-fin-grey-600">{{ money(year.planned) }} of {{ money(year.limit) }}</span>
                </div>
                <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-fin-grey-100">
                    <div class="h-full rounded-full" :class="year.room < 0 ? 'bg-fin-red-600' : 'bg-fin-green-500'" :style="{ width: `${shareOf(year)}%` }" />
                </div>
                <p class="mt-1.5 text-xs" :class="year.room < 0 ? 'text-fin-red-600' : 'text-fin-grey-600'">
                    {{ noteOn(year) }}<template v-if="year.catch_up"> Includes a {{ money(year.catch_up) }} catch-up.</template><template v-if="year.is_projected"> The limit is a projection.</template>
                </p>
            </div>
            <p class="mt-2 text-xs text-fin-grey-500">
                <template v-if="limit.others.length">Also counts {{ limit.others.map(({ name, amount }) => `${money(amount)} into ${name}`).join(' and ') }}. </template>Planned is today's contribution for twelve months.<template v-if="limit.is_owner_assumed"> Accounts no paycheck pays into are taken to be yours, not your spouse's.</template>
            </p>
        </section>

        <section aria-labelledby="value-over-time" class="min-w-0 md:col-span-2 xl:col-span-1">
            <div class="flex items-center justify-between gap-2">
                <h3 id="value-over-time" class="text-xs font-medium text-fin-grey-500">Value over the past year</h3>
                <Link v-if="limit" :href="`/finance/projectors/${limit.tool}`" class="text-xs font-medium text-fin-green-600 hover:underline">Project it</Link>
            </div>
            <LineChart v-if="recent.length > 1" class="mt-2" :series="series" :height="150" :x-ticks="3" :from-zero="false" :format-x="monthAt" :format-tip="moneyExact" />
            <p v-else class="mt-2 text-sm text-fin-grey-500">Two months of balance updates will draw this.</p>
        </section>
    </div>
</template>
