<script setup>
import { IconChevronDown } from '@tabler/icons-vue';
import { computed, nextTick, ref, useId } from 'vue';
import NeedWantMark from './NeedWantMark.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Picks the income or expense a transaction was for, by typing part of its
 * name. For a deposit it opens on just the incomes due around then, with
 * what they were due; the rest are a search away. An expense is marked as a
 * need or a want.
 *
 * The list is a `popover`, so it sits in the top layer and the table's own
 * scrolling can't clip it. It is placed by hand under the button, or above
 * it when there is no room below, and closes when the page scrolls.
 */
const props = defineProps({
    // Everything it can be, an `id` being a number or a word for something that is neither: { id, name, category_label, on?, is_essential? }, `on` being a one-time income's day and `is_essential` only an expense's.
    choices: { type: Array, required: true },
    // The ones due around then, likeliest first: { id, amount }.
    dues: { type: Array, default: () => [] },
    // What it says while nothing is picked.
    placeholder: { type: String, default: 'Not known yet' },
    label: { type: String, required: true },
});

const picked = defineModel({ type: [Number, String], default: null });

const id = useId();
const button = ref(null);
const panel = ref(null);
const search = ref('');
const isOpen = ref(false);
const active = ref(0);

const byId = computed(() => new Map(props.choices.map((choice) => [choice.id, choice])));
const current = computed(() => byId.value.get(picked.value) ?? null);
const due = computed(() => props.dues.filter(({ id: dueId }) => byId.value.has(dueId)).map((item) => ({ ...byId.value.get(item.id), amount: item.amount })));

const options = computed(() => {
    const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);

    if (!words.length && due.value.length) return due.value;

    const dueIds = new Set(due.value.map((choice) => choice.id));
    const fits = (choice) => words.every((word) => `${choice.name} ${choice.category_label}`.toLowerCase().includes(word));

    return [...due.value, ...props.choices.filter((choice) => !dueIds.has(choice.id))].filter(fits);
});
const hidden = computed(() => (search.value.trim() ? 0 : props.choices.length - options.value.length));

const place = () => {
    const at = button.value.getBoundingClientRect();
    const width = Math.min(Math.max(at.width, 320), window.innerWidth - 16);
    const below = window.innerHeight - at.bottom - 12;
    const above = at.top - 12;
    const goesUp = below < 260 && above > below;

    Object.assign(panel.value.style, {
        width: `${width}px`,
        left: `${Math.max(8, Math.min(at.left, window.innerWidth - width - 8))}px`,
        top: goesUp ? 'auto' : `${at.bottom + 4}px`,
        bottom: goesUp ? `${window.innerHeight - at.top + 4}px` : 'auto',
        maxHeight: `${Math.min(360, goesUp ? above : below)}px`,
    });
};

const close = () => panel.value?.hidePopover();
// The list scrolls too: only the page moving under it closes it.
const onScroll = (event) => { if (!panel.value?.contains(event.target)) close(); };

const onToggle = async (event) => {
    isOpen.value = event.newState === 'open';
    window[isOpen.value ? 'addEventListener' : 'removeEventListener']('scroll', onScroll, true);

    if (!isOpen.value) return;

    search.value = '';
    active.value = Math.max(0, options.value.findIndex((choice) => choice.id === picked.value));
    place();
    await nextTick();
    panel.value?.querySelector('input')?.focus({ preventScroll: true });
};

const choose = (choice) => {
    picked.value = choice?.id ?? null;
    close();
    button.value?.focus({ preventScroll: true });
};

const move = async (by) => {
    active.value = Math.max(0, Math.min(options.value.length - 1, active.value + by));
    await nextTick();
    document.getElementById(`${id}-${active.value}`)?.scrollIntoView({ block: 'nearest' });
};
</script>

<template>
    <div>
        <button
            ref="button"
            type="button"
            :popovertarget="`${id}-panel`"
            :aria-label="`${label}: ${current?.name ?? placeholder}`"
            class="flex w-full items-center justify-between gap-2 rounded-[0.625rem] border border-fin-grey-300 bg-fin-white px-3 py-2 text-left text-sm"
            :class="current ? 'text-fin-black' : 'text-fin-grey-500'"
        >
            <span class="flex min-w-0 items-center"><NeedWantMark v-if="current?.is_essential !== undefined" :essential="current.is_essential" class="mr-2 shrink-0" /><span class="truncate">{{ current?.name ?? placeholder }}</span></span>
            <IconChevronDown :size="16" class="shrink-0 text-fin-grey-400" />
        </button>

        <div
            :id="`${id}-panel`"
            ref="panel"
            popover
            class="fixed m-0 flex-col overflow-hidden rounded-xl border border-fin-grey-200 bg-fin-white p-0 text-sm text-fin-charcoal shadow-lg open:flex"
            @toggle="onToggle"
        >
            <div class="border-b border-fin-grey-200 p-2">
                <input
                    v-model="search"
                    type="text"
                    role="combobox"
                    placeholder="Search"
                    autocomplete="off"
                    aria-expanded="true"
                    aria-autocomplete="list"
                    :aria-label="label"
                    :aria-controls="`${id}-list`"
                    :aria-activedescendant="options.length ? `${id}-${active}` : undefined"
                    @input="active = 0"
                    @keydown.down.prevent="move(1)"
                    @keydown.up.prevent="move(-1)"
                    @keydown.enter.prevent="options[active] && choose(options[active])"
                >
            </div>

            <ul :id="`${id}-list`" role="listbox" :aria-label="label" class="min-h-0 flex-1 overflow-y-auto p-1">
                <template v-if="isOpen">
                    <li
                        v-for="(choice, index) in options"
                        :id="`${id}-${index}`"
                        :key="choice.id"
                        role="option"
                        :aria-selected="choice.id === picked"
                        class="flex cursor-pointer items-baseline justify-between gap-3 rounded-lg px-2.5 py-1.5"
                        :class="{ 'bg-fin-cream-100': index === active, 'font-medium text-fin-black': choice.id === picked }"
                        @mousemove="active = index"
                        @click="choose(choice)"
                    >
                        <span class="flex min-w-0 items-start"><NeedWantMark v-if="choice.is_essential !== undefined" :essential="choice.is_essential" class="mr-2 shrink-0" /><span>{{ choice.name }}<span v-if="choice.on" class="ml-1.5 text-xs font-normal text-fin-grey-500">{{ asDate(choice.on) }}</span></span></span>
                        <span v-if="choice.amount" class="shrink-0 text-xs font-normal tabular-nums text-fin-grey-500">{{ moneyExact(choice.amount) }} due</span>
                    </li>
                    <li v-if="!options.length" role="presentation" class="px-2.5 py-2 text-fin-grey-500">Nothing by that name.</li>
                </template>
            </ul>

            <div v-if="hidden || picked" class="flex items-center justify-between gap-3 border-t border-fin-grey-200 px-3 py-2 text-xs text-fin-grey-500">
                <span>{{ hidden ? `Search for ${hidden} more` : '' }}</span>
                <button v-if="picked" type="button" class="font-medium text-fin-green-700 underline" @click="choose(null)">Clear</button>
            </div>
        </div>
    </div>
</template>
