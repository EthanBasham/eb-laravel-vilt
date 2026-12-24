<script setup>
import { Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import Card from './Card.vue';
import FanChart from './FanChart.vue';
import { money, moneySigned } from '../lib/format';

/**
 * How things are going against the plan being followed: what it expected on
 * the day it was followed, beside each month's balances since.
 *
 * `following` is PlanTracker::for(). In the dollars of each day, unlike the
 * rest of the page, since that is what a balance is in.
 */
const props = defineProps({
    following: { type: Object, required: true },
});

const today = computed(() => props.following.months.find((month) => month.is_today));
const past = computed(() => props.following.months.filter((month) => !month.is_today));

// A server date has no time zone: read as a day here, not midnight in London.
const dayOf = (on) => new Date(`${on}T00:00:00`);
const longDay = (on) => dayOf(on).toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' });
const shortDay = (on) => dayOf(on).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });

// A chart's month, a whole number being its end.
const monthLabel = (x) => {
    const month = Math.ceil(x - 0.0001) - 1;

    const year = Math.floor(month / 12);

    // "Sep ’26": without the mark, 26 reads as a day.
    return `${new Date(year, month % 12, 1).toLocaleDateString(undefined, { month: 'short' })} ’${String(year % 100).padStart(2, '0')}`;
};

const isFirstDay = computed(() => today.value?.on === props.following.followed_on);

// Within a dollar or two is level: each side is rounded on its own.
const wordFor = (gap) => (Math.abs(gap) <= 2 ? 'Right on plan' : `${money(Math.abs(gap))} ${gap > 0 ? 'ahead' : 'behind'}`);
const toneFor = (gap) => (Math.abs(gap) <= 2 ? 'text-fin-black' : gap > 0 ? 'text-fin-green-600' : 'text-fin-red-600');

const tiles = computed(() => [
    { label: 'Money you could spend', figure: today.value.money },
    { label: 'Net worth', figure: today.value.net_worth },
]);

const verdict = computed(() => {
    const figure = today.value.money;

    if (figure.is_usual === null || Math.abs(figure.gap) <= 2) return '';
    if (figure.is_usual) return 'That is within what good and bad markets alone would do this soon, so it need not mean anything has changed.';

    return figure.gap < 0
        ? 'That is further behind than a bad market would usually explain: look for spending over the plan, or saving under it.'
        : 'That is further ahead than a good market would usually explain: you may be saving more than the plan counts on.';
});

const actual = computed(() => [...props.following.months].reverse().filter((month) => month.money).map((month) => ({ x: month.x, y: month.money.actual })));

const startOver = () => {
    if (window.confirm(`Follow ${props.following.name} afresh from today? What it expected before is replaced; your balances are kept.`)) {
        router.put(`/finance/plans/${props.following.plan_id}/follow`, {}, { preserveScroll: true });
    }
};

const stop = () => {
    if (window.confirm(`Stop following ${props.following.name}? Your balances are kept.`)) {
        router.delete('/finance/followed-plan', { preserveScroll: true });
    }
};
</script>

<template>
    <Card :title="`Following ${following.name}`" :subtitle="`Your balances against what the plan expected when you began, on ${longDay(following.followed_on)}. In the dollars of each day.`">
        <template #actions>
            <button v-if="following.plan_id" type="button" class="fin-btn fin-btn-quiet" @click="startOver">Start over</button>
            <button type="button" class="fin-btn fin-btn-quiet" @click="stop">Stop</button>
        </template>

        <div class="flex flex-col gap-5">
            <p v-if="!following.plan_id" class="text-sm text-fin-charcoal">The plan itself has been removed. What it expected is still here to compare with.</p>
            <p v-else-if="following.is_edited" class="text-sm text-fin-charcoal">The plan has been changed since you began. This is still what it expected then: start over to follow it as it is now.</p>

            <p v-if="!today" class="text-sm text-fin-charcoal">The plan has come to its end.</p>
            <template v-else>
                <p v-if="isFirstDay" class="text-sm text-fin-charcoal">You began today, so there is nothing to compare yet.</p>
                <template v-else>
                    <dl class="grid gap-3 sm:grid-cols-2">
                        <div v-for="tile in tiles" :key="tile.label" class="rounded-xl border border-fin-grey-200 bg-fin-cream-50 px-4 py-3">
                            <dt class="text-xs font-medium text-fin-grey-600">{{ tile.label }}, today</dt>
                            <dd class="mt-1 text-lg font-semibold" :class="toneFor(tile.figure.gap)">{{ wordFor(tile.figure.gap) }}</dd>
                            <dd class="mt-1 text-xs text-fin-grey-500">{{ money(tile.figure.actual) }}, where the plan expected {{ money(tile.figure.expected) }}</dd>
                        </div>
                    </dl>
                    <p v-if="verdict" class="text-sm text-fin-charcoal">{{ verdict }}</p>
                </template>

                <section>
                    <h3 class="mb-3 text-sm font-semibold text-fin-black">Accounts and cash, and the year ahead</h3>
                    <FanChart :band="following.path" :line="actual" line-label="You" middle-label="The plan" is-actual :format-x="monthLabel" />
                </section>
            </template>

            <div v-if="past.length" class="max-h-80 overflow-auto rounded-xl border border-fin-grey-200">
                <table class="w-full text-sm">
                    <thead class="sticky top-0">
                        <tr class="bg-fin-cream-50 text-xs text-fin-grey-500">
                            <th class="px-4 py-2.5 text-left font-medium">Balances of</th>
                            <th class="px-3 py-2.5 text-right font-medium">Accounts and cash</th>
                            <th class="px-3 py-2.5 text-right font-medium">Against the plan</th>
                            <th class="px-3 py-2.5 text-right font-medium">Net worth</th>
                            <th class="px-4 py-2.5 text-right font-medium">Against the plan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="month in past" :key="month.on" class="border-t border-fin-grey-100">
                            <td class="whitespace-nowrap px-4 py-2 font-medium text-fin-black">{{ shortDay(month.on) }}</td>
                            <td class="px-3 py-2 text-right text-fin-charcoal" :title="month.money ? undefined : 'An account in this update has been removed since, so its money cannot be told'">{{ month.money ? money(month.money.actual) : '—' }}</td>
                            <td class="px-3 py-2 text-right" :class="month.money ? toneFor(month.money.gap) : 'text-fin-grey-400'">{{ month.money ? moneySigned(month.money.gap) : '—' }}</td>
                            <td class="px-3 py-2 text-right text-fin-charcoal">{{ money(month.net_worth.actual) }}</td>
                            <td class="px-4 py-2 text-right" :class="toneFor(month.net_worth.gap)">{{ moneySigned(month.net_worth.gap) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="text-xs leading-relaxed text-fin-grey-500">
                A month counts once you update your balances in it, on <Link href="/finance/glance" class="underline">At a glance</Link>; the last update of the month is used. The plan's year is taken to come evenly, so a bonus or a yearly bill shows as ahead or behind until the year is out. Eight markets in ten would land inside the band.
            </p>
        </div>
    </Card>
</template>
