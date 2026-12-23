<script setup>
import { router } from '@inertiajs/vue3';
import { IconCopy, IconPencil, IconReplace, IconReportAnalytics, IconTrash } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import { colorOf, moneyBrief } from '../lib/format';
import { plansWarning } from '../lib/plans';

/**
 * Every conversion strategy the user has built, in the report or not. They
 * arrive as settings alone — the server runs only the report's columns — so
 * there can be as many here as anyone cares to build.
 *
 * A strategy is in the report once for each outlook it is run on, so the
 * same one can be set against itself across outlooks and several against
 * each other on one. "Run on" picks the outlooks that adding and
 * replacing apply to: a card's Add puts that strategy in the report on each
 * of them, and the two Replace buttons make the report the strategies shown,
 * or the ones picked — tick them, or Ctrl-click (Cmd-click on a Mac)
 * anywhere on a card — on each of them.
 *
 * Building a strategy is the page header's job. "Report" is the page's word;
 * the `comparison` prop still says what the config key does.
 */
const props = defineProps({
    // Each with `outlooks`: the ids it is reported on, null being the
    // income and expenses as entered.
    strategies: { type: Array, required: true },
    // Config's kinds of strategy, for the labels and the filter.
    kinds: { type: Object, required: true },
    outlooks: { type: Array, required: true },
    // { count, default, max }: how many columns the report has, and can have.
    comparison: { type: Object, required: true },
});

const emit = defineEmits(['edit']);

// 'all' is no filter.
const kind = ref('all');

const filtered = computed(() => props.strategies.filter((strategy) => kind.value === 'all' || strategy.kind === kind.value));

// Only the choices that would show something.
const kindsInUse = computed(() => Object.entries(props.kinds).filter(([key]) => props.strategies.some((strategy) => strategy.kind === key)));

// A filter whose last strategy has just been removed would show nothing.
watch(() => props.strategies.map((strategy) => strategy.kind).join(), () => {
    if (kind.value !== 'all' && !props.strategies.some((strategy) => strategy.kind === kind.value)) kind.value = 'all';
});

// The outlooks to choose from: none first, then as listed.
const choices = computed(() => [{ id: null, name: 'As entered' }, ...props.outlooks]);

const outlookName = (id) => choices.value.find((outlook) => outlook.id === id)?.name ?? 'As entered';

/*
 * An outlook's colour: the one it has on the Outlooks page,
 * where each takes the next chart colour in the order they are listed and
 * "nothing adjusted" is grey. `outlooks` arrives in that same order, so the
 * position is the colour.
 */
const outlookColor = (id) => {
    const index = props.outlooks.findIndex((outlook) => outlook.id === id);

    return index === -1 ? 'var(--color-fin-grey-400)' : colorOf(index);
};

/*
 * The outlooks adding and replacing apply to. They open as the ones the
 * report is already on — or the income and expenses as entered, for an
 * empty one — and are the user's to change from there.
 */
const reportedOn = () => choices.value.map((outlook) => outlook.id)
    .filter((id) => props.strategies.some((strategy) => strategy.outlooks.includes(id)));

const runOn = ref(reportedOn().length ? reportedOn() : [null]);

const toggleRunOn = (id) => {
    runOn.value = runOn.value.includes(id) ? runOn.value.filter((other) => other !== id) : [...runOn.value, id];
};

// An outlook that has been removed can no longer be run on.
watch(() => props.outlooks.map((outlook) => outlook.id).join(), () => {
    runOn.value = runOn.value.filter((id) => choices.value.some((outlook) => outlook.id === id));
});

// The strategies picked, by id. Dropped when one is removed or filtered out
// of sight, so nothing unseen is ever sent.
const picked = ref([]);

watch(filtered, (visible) => {
    const ids = visible.map((strategy) => strategy.id);

    picked.value = picked.value.filter((id) => ids.includes(id));
});

const toggle = (strategy) => {
    picked.value = picked.value.includes(strategy.id)
        ? picked.value.filter((id) => id !== strategy.id)
        : [...picked.value, strategy.id];
};

// Ctrl- or Cmd-click anywhere on a card picks it. A plain click does nothing,
// so reading a card never selects it by accident.
const onCardClick = (event, strategy) => {
    if (event.ctrlKey || event.metaKey) {
        event.preventDefault();
        toggle(strategy);
    }
};

// How many columns so many strategies come to, on the outlooks chosen.
const columnsFor = (count) => count * runOn.value.length;
const tooMany = (count) => columnsFor(count) > props.comparison.max;

const whyNot = (count) => {
    if (!runOn.value.length) return 'Choose an outlook to run them on first.';
    if (tooMany(count)) return `That is ${columnsFor(count)} columns, and the report takes ${props.comparison.max}. Pick fewer strategies or outlooks.`;

    return '';
};

const replaceWith = (ids, what) => {
    if (!ids.length || whyNot(ids.length)) return;

    if (!props.comparison.count || window.confirm(`Replace the report with ${what}, on ${runOn.value.length === 1 ? outlookName(runOn.value[0]) : `${runOn.value.length} outlooks`}? The ${props.comparison.count} in it now leave it; no strategy is removed.`)) {
        router.put('/finance/retirement/report', { strategies: ids, outlooks: runOn.value }, {
            preserveScroll: true,
            onSuccess: () => { picked.value = []; },
        });
    }
};

const replaceWithFiltered = () => replaceWith(filtered.value.map((strategy) => strategy.id), `the ${filtered.value.length} shown`);
const replaceWithPicked = () => replaceWith(picked.value, `the ${picked.value.length} picked`);

// The outlooks chosen that a strategy is not yet reported on.
const missing = (strategy) => runOn.value.filter((id) => !strategy.outlooks.includes(id));

const cannotAdd = (strategy) => {
    if (!runOn.value.length) return 'Choose an outlook to run it on first.';
    if (!missing(strategy).length) return 'Already in the report on every outlook chosen.';
    if (props.comparison.count + missing(strategy).length > props.comparison.max) return `The report takes ${props.comparison.max} columns. Take some out first.`;

    return '';
};

const add = (strategy) => router.post('/finance/retirement/report', { strategy_id: strategy.id, outlooks: missing(strategy) }, { preserveScroll: true });
const duplicate = (strategy) => router.post(`/finance/retirement/strategies/${strategy.id}/duplicate`, {}, { preserveScroll: true });

const remove = (strategy) => {
    const columns = strategy.outlooks.length;

    if (window.confirm(`Remove ${strategy.label}?${columns ? ` It leaves the report too, where it is ${columns === 1 ? 'one column' : `${columns} columns`}.` : ''}${plansWarning(strategy.plans)}`)) {
        router.delete(`/finance/retirement/strategies/${strategy.id}`, { preserveScroll: true });
    }
};

// The settings worth a line on the card, blanks left out.
const details = (strategy) => {
    // Converting nothing is what every other strategy is measured against.
    if (strategy.kind === 'none') return 'Baseline';

    const kindOf = props.kinds[strategy.kind] ?? {};
    const from = strategy.convert_from_age;
    const until = strategy.convert_until_age;

    return [
        // A name of its own leaves the kind unsaid.
        strategy.name ? strategy.kind_label : null,
        kindOf.ages === 'at' && from !== null ? `at ${from}` : null,
        kindOf.ages === 'window' && (from !== null || until !== null) ? `ages ${from ?? '…'}–${until ?? '…'}` : null,
        kindOf.fills ? (strategy.fill_rate === null ? 'the bracket it is in' : `to the ${strategy.fill_rate}% bracket`) : null,
        kindOf.amount && strategy.conversion_amount !== null ? `${moneyBrief(strategy.conversion_amount)} a year` : null,
    ].filter(Boolean).join(' · ');
};
</script>

<template>
    <section class="rounded-2xl border border-dashed border-fin-grey-300 bg-fin-cream-100/60" aria-label="Strategies">
        <header class="flex flex-wrap items-end justify-between gap-x-4 gap-y-3 px-5 pt-5">
            <div>
                <h2 class="text-sm font-semibold text-fin-black">Strategies <span class="font-normal text-fin-grey-500">· {{ strategies.length }} built · {{ comparison.count }} / {{ comparison.max }} columns in the report</span></h2>
                <p class="mt-0.5 max-w-2xl text-xs text-fin-grey-500">
                    A strategy is in the report once for each outlook it is run on, and editing it changes every one. Only the report is run, so strategies kept out of it cost the page nothing. Tick cards, or Ctrl-click them, to pick several.
                </p>

                <div class="mt-3 flex flex-wrap items-center gap-1.5" role="group" aria-label="Outlooks to run on">
                    <span class="mr-1 text-xs font-medium text-fin-grey-600">Run on</span>
                    <button v-for="outlook in choices" :key="outlook.id ?? 'none'" type="button" class="fin-pill" :aria-pressed="runOn.includes(outlook.id)" @click="toggleRunOn(outlook.id)">
                        <span class="h-2 w-2 rounded-full" :style="{ backgroundColor: outlookColor(outlook.id) }" aria-hidden="true" />
                        {{ outlook.name }}
                    </button>
                    <button v-if="outlooks.length && runOn.length < choices.length" type="button" class="ml-1 text-xs text-fin-grey-600 underline hover:text-fin-black" @click="runOn = choices.map((outlook) => outlook.id)">All</button>
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <button type="button" class="fin-btn fin-btn-quiet" :disabled="!filtered.length || !!whyNot(filtered.length)" :title="whyNot(filtered.length)" @click="replaceWithFiltered">
                        <IconReplace :size="16" /> Replace report with {{ kind === 'all' ? 'all' : 'the filtered' }} {{ filtered.length }}
                    </button>
                    <button type="button" class="fin-btn fin-btn-quiet" :disabled="!picked.length || !!whyNot(picked.length)" :title="whyNot(picked.length)" @click="replaceWithPicked">
                        <IconReplace :size="16" /> Replace report with the picked {{ picked.length }}
                    </button>
                    <button v-if="picked.length" type="button" class="text-xs text-fin-grey-600 underline hover:text-fin-black" @click="picked = []">Clear picks</button>
                    <p v-if="whyNot(picked.length || filtered.length)" class="text-xs text-fin-grey-500">{{ whyNot(picked.length || filtered.length) }}</p>
                </div>
            </div>

            <label class="block">
                <span class="mb-1 block text-xs font-medium text-fin-grey-600">Strategy type</span>
                <select v-model="kind" class="!w-56">
                    <option value="all">Any type</option>
                    <option v-for="[key, option] in kindsInUse" :key="key" :value="key">{{ option.label }}</option>
                </select>
            </label>
        </header>

        <ul class="grid gap-3 p-5 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
            <li
                v-for="strategy in filtered" :key="strategy.id"
                class="flex flex-col gap-2 rounded-xl border bg-fin-white p-4"
                :class="picked.includes(strategy.id) ? 'border-fin-green-500 ring-2 ring-fin-green-200' : 'border-fin-grey-200'"
                @click="onCardClick($event, strategy)"
            >
                <div class="flex items-start gap-2.5">
                    <input type="checkbox" class="mt-0.5 shrink-0" :checked="picked.includes(strategy.id)" :aria-label="`Pick ${strategy.label}`" @change="toggle(strategy)" @click.stop>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold text-fin-black" :title="strategy.label">{{ strategy.label }}</p>
                        <p v-if="details(strategy)" class="text-xs text-fin-grey-600">Specs: {{ details(strategy) }}</p>
                    </div>
                </div>

                <div class="mt-auto flex items-center justify-between gap-2 pt-1">
                    <button type="button" class="fin-btn fin-btn-quiet !px-2.5 !py-1 text-xs" :disabled="!!cannotAdd(strategy)" :title="cannotAdd(strategy)" @click.stop="add(strategy)">
                        <IconReportAnalytics :size="14" /> Add to report
                    </button>
                    <span class="flex" @click.stop>
                        <button type="button" class="fin-icon-btn" :aria-label="`Edit ${strategy.label}`" @click="emit('edit', strategy)"><IconPencil :size="15" /></button>
                        <button type="button" class="fin-icon-btn" :aria-label="`Copy ${strategy.label}`" @click="duplicate(strategy)"><IconCopy :size="15" /></button>
                        <button type="button" class="fin-icon-btn" :aria-label="`Remove ${strategy.label}`" @click="remove(strategy)"><IconTrash :size="15" /></button>
                    </span>
                </div>
            </li>
        </ul>
    </section>
</template>
