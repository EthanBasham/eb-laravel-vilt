<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { IconAlertTriangle, IconCheck, IconUsers } from '@tabler/icons-vue';
import Card from '../Components/Card.vue';
import Field from '../Components/Field.vue';
import LineChart from '../Components/LineChart.vue';
import FinShell from '../Components/FinShell.vue';
import ProjectorTabs from '../Components/ProjectorTabs.vue';
import StatTile from '../Components/StatTile.vue';
import ToolNumber from '../Components/ToolNumber.vue';
import { useToolQuery } from '../composables/useToolQuery';
import { chartColors, money, moneyExact, number, percent } from '../lib/format';

/**
 * The Social Security projector: each person's full benefit worked out of
 * their earnings record. Past years are typed in here and saved; this year
 * on comes from the W-2 and self-employment incomes under the outlook
 * chosen. Every figure comes from the server.
 */
const props = defineProps({
    options: Object,
    has_birth_date: Boolean,
    has_spouse: Boolean,
    this_year: Number,
    inflation_rate: Number,
    wage_growth: Number,
    default_wage_growth: Number,
    latest_known: Object,
    outlooks: Array,
    people: Array,
    spousal_top_up: Object,
    tools: Array,
    // Which dollars every projector shows, chosen in the tab bar.
    dollars: String,
});

const params = useToolQuery(props.options);

// Whose record the page shows.
const shown = ref('self');
const person = computed(() => props.people.find((candidate) => candidate.key === shown.value) ?? props.people[0]);

/*
 * The past years as typed, one form per person: year => amount, blank for a
 * year with no figure. Rebuilt from the server after a save, or when the
 * page comes back with a record that was not being edited.
 */
const recordOf = (who) => Object.fromEntries(who.years
    .filter((year) => year.year < props.this_year)
    .map((year) => [year.year, year.source === 'record' ? year.earned : '']));

const forms = Object.fromEntries(props.people.map((who) => [who.key, useForm({ person: who.key, earnings: recordOf(who) })]));
const form = computed(() => forms[person.value.key]);

watch(() => props.people, (people) => {
    people.forEach((who) => {
        const each = forms[who.key];

        if (each && !each.isDirty) {
            each.defaults({ person: who.key, earnings: recordOf(who) });
            each.reset();
        }
    });
});

const saveRecord = () => form.value.put('/finance/projectors/social-security/earnings', { preserveScroll: true });

/*
 * The statement's earnings table, pasted: any line that starts with a year
 * and has an amount after it. Ranges ("1981-1990") and anything else are
 * left out, and only fill the form; nothing is saved until Save.
 */
const pasted = ref('');
const pasteCount = ref(null);
const applyPaste = () => {
    let count = 0;

    pasted.value.split('\n').forEach((line) => {
        const match = line.match(/^\s*(\d{4})\s+\$?([\d,]+(?:\.\d+)?)/);
        if (!match) return;

        const year = Number(match[1]);
        if (!(year in form.value.earnings)) return;

        form.value.earnings[year] = Number(match[2].replaceAll(',', ''));
        count += 1;
    });

    pasteCount.value = count;
};

const applyToStrategizer = () => router.put('/finance/projectors/social-security/benefits', {
    outlook: params.outlook,
    wage_growth: params.wage_growth === '' ? null : params.wage_growth,
}, { preserveScroll: true });

// Where the statement, and its earnings record, are read.
const statementUrl = 'https://www.ssa.gov/myaccount/';

// Whose own benefit falls short of half the other's, by name.
const labelOf = (key) => props.people.find((who) => who.key === key)?.label;
const yours = (key) => (key === 'self' ? 'yours' : 'your spouse\'s');

const fullAge = (who) => `${who.full_age.years}${who.full_age.months ? ` and ${who.full_age.months} months` : ''}`;
/*
 * A full benefit in the dollars chosen: today's, or those of the year it is
 * first paid at full retirement age. The Strategizer always takes today's.
 */
const inTodaysDollars = computed(() => props.dollars === 'today');
const benefitOf = (who) => (inTodaysDollars.value ? who.pia_today : who.pia_at_full_age);

/*
 * The full benefit for stopping work at each age from now to the planned
 * retirement age, in the dollars chosen: worked out by the server.
 */
const byStopAge = computed(() => person.value.by_stop_age);
const stopFirst = computed(() => byStopAge.value[0]);
const stopLast = computed(() => byStopAge.value[byStopAge.value.length - 1]);
const stopLines = computed(() => [{
    label: 'Full benefit',
    color: chartColors[0],
    area: true,
    points: byStopAge.value.map((point) => ({ x: point.age, y: benefitOf(point) })),
}]);
const stopAgeLabel = (age) => `Stop at ${age}`;

const differsFromSaved = (who) => who.saved_benefit === null || Math.abs(who.saved_benefit - who.pia_today) >= 1;

const countedYears = computed(() => person.value.years.filter((year) => year.is_counted).length);
</script>

<template>
    <FinShell title="Social Security projector" subtitle="Your full retirement benefit, worked out the way the Social Security Administration does: your best 35 years of earnings, indexed to wage growth, through the benefit formula.">
        <ProjectorTabs current="social-security" :tools="tools" />

        <div class="flex flex-col gap-5">
            <p v-if="!has_birth_date" class="flex items-center gap-2 rounded-xl bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
                <IconAlertTriangle :size="16" class="text-fin-gold-600" aria-hidden="true" />
                <span>No birth date is set, so you are taken to be 40. <Link href="/finance/settings" class="font-medium text-fin-green-600 hover:underline">Add one in Settings</Link>.</span>
            </p>

            <Card title="Assumptions" :subtitle="`This year on, earnings come from your W-2 and self-employment incomes under the outlook. National wages are SSA's through ${latest_known.average_wage} and grow at the rate below after that; the wage base is known through ${latest_known.wage_base}.`">
                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <Field label="Outlook">
                        <select v-model="params.outlook">
                            <option :value="null">As entered</option>
                            <option v-for="outlook in outlooks" :key="outlook.id" :value="outlook.id">
                                {{ outlook.name }} ({{ percent(outlook.inflation_rate, 1) }} inflation)
                            </option>
                        </select>
                    </Field>
                    <Field label="National wage growth" suffix="% / yr" :hint="`Blank is inflation (${percent(inflation_rate, 1)}) plus a point: ${percent(default_wage_growth, 1)}.`">
                        <input v-model="params.wage_growth" type="number" step="0.1" min="-5" max="15" :placeholder="String(default_wage_growth)">
                    </Field>
                </div>
                <p class="mt-3 text-xs text-fin-grey-500">
                    The benefit rises with the cost of living from 62, taken to be {{ percent(inflation_rate, 1) }} a year.
                    <template v-if="inTodaysDollars">Today's dollars take that inflation out between now and then.</template>
                    <template v-else>Each year's dollars leave it in: a benefit is shown as first paid, at full retirement age.</template>
                </p>
            </Card>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div v-if="has_spouse" class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Whose record to show">
                    <button
                        v-for="who in people" :key="who.key" type="button" class="fin-pill"
                        :aria-pressed="shown === who.key" @click="shown = who.key"
                    >
                        {{ who.label }} · {{ money(benefitOf(who)) }}
                    </button>
                </div>
                <span v-else />

                <button
                    type="button" class="fin-btn fin-btn-primary"
                    :disabled="!people.some(differsFromSaved)"
                    :title="people.some(differsFromSaved) ? '' : 'The Strategizer already has these figures.'"
                    @click="applyToStrategizer"
                >
                    <IconCheck :size="16" aria-hidden="true" />
                    Use {{ has_spouse ? 'these' : 'this' }} in the Retirement Strategizer
                </button>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile
                    feature :label="`${person.label === 'You' ? 'Your' : 'Their'} full benefit`" :value="`${moneyExact(benefitOf(person))} / mo`"
                    :hint="`At ${fullAge(person)}, in ${person.full_age_year} · ${inTodaysDollars ? 'today\'s dollars' : `${person.full_age_year}'s dollars`}`"
                />
                <StatTile
                    label="In the Strategizer" :value="person.saved_benefit !== null ? `${moneyExact(person.saved_benefit)} / mo` : '—'"
                    :hint="person.saved_benefit !== null ? `Today's dollars; this projects ${moneyExact(person.pia_today)}` : `Not yet saved; this projects ${moneyExact(person.pia_today)} in today's dollars`"
                />
                <StatTile
                    label="Average indexed monthly earnings" :value="money(person.aime)"
                    :hint="`Bend points ${money(person.bend_points[0])} and ${money(person.bend_points[1])} (${person.eligibility_year})`"
                />
                <StatTile
                    label="Credits" :value="`${number(person.credits)} of 40`"
                    :hint="person.is_insured ? `Earned the 40th in ${person.insured_year}` : 'Short of the 40 a benefit needs'"
                    :tone="person.is_insured ? 'good' : 'bad'"
                />
            </div>

            <p v-if="spousal_top_up" class="flex items-start gap-2 rounded-xl bg-fin-cream-100 px-4 py-3 text-sm text-fin-charcoal">
                <IconUsers :size="16" class="mt-0.5 shrink-0 text-fin-green-600" aria-hidden="true" />
                <span>
                    <span class="font-medium">Spousal top-up.</span>
                    {{ labelOf(spousal_top_up.person) === 'You' ? 'Your' : 'Your spouse\'s' }} own benefit is {{ moneyExact(spousal_top_up.own) }};
                    half of {{ yours(spousal_top_up.other) }} is {{ moneyExact(spousal_top_up.share) }},
                    so once both have claimed {{ labelOf(spousal_top_up.person) === 'You' ? 'you\'d' : 'they\'d' }} be topped up by
                    {{ moneyExact(spousal_top_up.top_up) }} a month at full retirement age, in today's dollars, less if it starts earlier.
                    What it comes to depends on when you each claim:
                    <Link href="/finance/retirement/social-security" class="font-medium text-fin-green-600 hover:underline">compare claiming ages in the Strategizer</Link>.
                </span>
            </p>

            <Card v-if="byStopAge.length > 1" title="If you stopped working at…">
                <template #subtitle>
                    {{ person.label === 'You' ? 'Your' : 'Their' }} full benefit at {{ fullAge(person) }} for each age work could stop at, in {{ inTodaysDollars ? 'today\'s dollars' : `${person.full_age_year}'s dollars` }}:
                    no earnings from the year that age is reached.
                    Stopping at {{ stopFirst.age }} gives {{ moneyExact(benefitOf(stopFirst)) }}; working to {{ stopLast.age }} gives {{ moneyExact(benefitOf(stopLast)) }}.
                </template>
                <LineChart :series="stopLines" :height="260" :format-x="stopAgeLabel" :format-y="money" :x-ticks="8" />
            </Card>

            <div class="grid items-start gap-5 2xl:grid-cols-[minmax(0,1100px)_minmax(18rem,1fr)]">
                <Card class="w-full max-w-[1100px]" title="Earnings record" flush>
                    <template #subtitle>
                        Type each past year from {{ person.label === 'You' ? 'your' : 'their' }}
                        <a :href="statementUrl" target="_blank" rel="noopener" class="font-medium text-fin-green-600 hover:underline">Social Security statement</a>; this year on is projected<template v-if="inTodaysDollars">, in today's dollars</template>.
                        Counted, indexed and credits are Social Security's own arithmetic, always in each year's dollars.
                        {{ countedYears }} of the best 35 years have earnings<template v-if="person.zero_years">, and {{ person.zero_years }} count as zero</template>.
                    </template>
                    <template #actions>
                        <span v-if="form.isDirty" class="text-xs text-fin-gold-600">Unsaved changes</span>
                        <button type="button" class="fin-btn fin-btn-primary" :disabled="!form.isDirty || form.processing" @click="saveRecord">Save record</button>
                    </template>

                    <p v-if="form.errors.earnings || form.errors.person" class="px-5 pb-3 text-sm text-fin-red-600">{{ form.errors.earnings ?? form.errors.person }}</p>

                    <div class="relative max-h-[45rem] overflow-auto">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 z-10">
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-right text-xs text-fin-grey-500">
                                    <th class="px-5 py-2.5 text-left font-medium">Year</th>
                                    <th class="px-3 py-2.5 text-left font-medium">Earnings</th>
                                    <th class="px-3 py-2.5 font-medium" title="Up to the year's wage base">Counted</th>
                                    <th class="px-3 py-2.5 font-medium" title="Wage growth from that year to the year of 60">Index factor</th>
                                    <th class="px-3 py-2.5 font-medium">Indexed</th>
                                    <th class="px-5 py-2.5 font-medium">Credits</th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr
                                    v-for="year in person.years" :key="year.year"
                                    class="border-b border-fin-grey-100 text-right last:border-0 hover:bg-fin-cream-50"
                                    :class="year.year === this_year ? 'border-t-2 border-t-fin-grey-300' : ''"
                                >
                                    <td class="px-5 py-1.5 text-left">
                                        <span class="font-medium text-fin-black">{{ year.year }}</span>
                                        <span class="ml-1.5 text-xs text-fin-grey-500">{{ year.age }}</span>
                                    </td>
                                    <td class="px-3 py-1.5 text-left">
                                        <label v-if="year.year < this_year" class="flex items-center gap-1">
                                            <span class="sr-only">Earnings in {{ year.year }}</span>
                                            <span class="text-fin-grey-500">$</span>
                                            <input v-model="form.earnings[year.year]" type="number" min="0" step="1" class="w-32 py-1 text-right" placeholder="0">
                                        </label>
                                        <span v-else-if="inTodaysDollars" class="block text-fin-charcoal" :title="`Projected from your incomes: ${money(year.earned)} in ${year.year}'s dollars`">
                                            {{ money(year.earned_today) }} <span class="text-xs text-fin-grey-500">projected</span>
                                            <span v-if="year.year > this_year" class="block text-xs text-fin-grey-500">{{ money(year.earned) }} in {{ year.year }}</span>
                                        </span>
                                        <span v-else class="text-fin-charcoal" :title="`Projected from your incomes, ${money(year.wage_base)} wage base`">
                                            {{ money(year.earned) }} <span class="text-xs text-fin-grey-500">projected</span>
                                        </span>
                                    </td>
                                    <td class="px-3 py-1.5" :class="year.capped < year.earned ? 'text-fin-gold-600' : 'text-fin-grey-600'" :title="year.capped < year.earned ? `Capped at the ${money(year.wage_base)} wage base` : ''">
                                        {{ year.capped ? money(year.capped) : '—' }}
                                    </td>
                                    <td class="px-3 py-1.5 text-fin-grey-500">{{ year.factor === 1 ? '1' : year.factor.toFixed(4) }}</td>
                                    <td class="px-3 py-1.5" :class="year.is_counted ? 'font-medium text-fin-black' : 'text-fin-grey-400'">
                                        <span v-if="year.is_counted" class="mr-1.5 inline-block h-2 w-2 rounded-full bg-fin-green-500" title="One of the best 35 years" aria-hidden="true" />
                                        <span v-if="year.is_counted" class="sr-only">Counted: </span>
                                        {{ year.indexed ? money(year.indexed) : '—' }}
                                    </td>
                                    <td class="px-5 py-1.5 text-fin-grey-600">{{ year.credits || '—' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>

                <div class="flex flex-col gap-5">
                    <Card title="Paste from your statement">
                        <template #subtitle>
                            Sign in at <a :href="statementUrl" target="_blank" rel="noopener" class="font-medium text-fin-green-600 hover:underline">ssa.gov/myaccount</a>
                            and copy the earnings table from your statement: each line that starts with a year and an amount fills that year. Check them, then Save record.
                        </template>
                        <textarea v-model="pasted" rows="8" class="w-full font-mono text-xs" placeholder="2019   $52,340&#10;2020   $55,100" aria-label="Pasted earnings" />
                        <div class="mt-3 flex items-center justify-between gap-3">
                            <span v-if="pasteCount !== null" class="text-xs text-fin-grey-500">{{ pasteCount }} {{ pasteCount === 1 ? 'year' : 'years' }} filled.</span>
                            <span v-else />
                            <button type="button" class="fin-btn fin-btn-quiet" :disabled="!pasted.trim()" @click="applyPaste">Fill the years</button>
                        </div>
                    </Card>

                    <Card title="How it is worked out">
                        <ol class="flex list-decimal flex-col gap-2 pl-4 text-xs text-fin-grey-600">
                            <li>Each year's earnings count up to that year's wage base.</li>
                            <li>Years before {{ person.indexing_year }} (age 60) are raised by national wage growth since; later years count as earned.</li>
                            <li>The best 35, over 420 months, are the average indexed monthly earnings: {{ money(person.aime) }}.</li>
                            <li>The benefit is 90% of the first {{ money(person.bend_points[0]) }}, 32% up to {{ money(person.bend_points[1]) }}, and 15% above, using the bend points for {{ person.eligibility_year }}, the year of 62.</li>
                            <li>W-2 wages count less HSA and premium deductions; self-employment income counts at 92.35%. Incomes are {{ has_spouse ? 'put on whoever earns them, set on each income' : 'yours' }}.</li>
                        </ol>
                    </Card>
                </div>
            </div>
        </div>
    </FinShell>
</template>
