<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * The Projectors' tabs: one tool to a tab, each its own page. Only the tools
 * the fleet has something for are listed (`tools`, from the server, each a
 * key and a label), so the IRA Projector appears once there is an IRA, the
 * HSA one once there is an HSA, and so on.
 *
 * At the far end, which dollars every projector shows. One choice for all
 * of them, saved on the profile, so it holds from tool to tool and from one
 * visit to the next; the page comes back worked out in the dollars chosen.
 */
const props = defineProps({
    current: { type: String, required: true },
    tools: { type: Array, required: true },
});

const tabs = computed(() => props.tools.map((tool) => ({
    ...tool,
    href: tool.key === 'portfolio' ? '/finance/projectors' : `/finance/projectors/${tool.key}`,
})));

const dollars = computed(() => usePage().props.dollars);
const choices = [
    { value: 'today', label: 'Today\'s dollars' },
    { value: 'each_year', label: 'Each year\'s dollars' },
];

// preserveState keeps a tool's own inputs, mid-edit or not, across the reload.
const choose = (value) => {
    if (value === dollars.value) return;

    router.put('/finance/projectors/dollars', { dollars: value }, { preserveScroll: true, preserveState: true });
};
</script>

<template>
    <nav class="mb-5 flex flex-wrap items-end gap-x-1 gap-y-2 border-b border-fin-grey-200" aria-label="Projectors">
        <Link
            v-for="tab in tabs" :key="tab.key" :href="tab.href"
            class="-mb-px border-b-2 px-4 py-2.5 text-sm font-medium"
            :class="tab.key === current ? 'border-fin-green-500 text-fin-black' : 'border-transparent text-fin-grey-500 hover:text-fin-black'"
            :aria-current="tab.key === current ? 'page' : undefined"
        >
            {{ tab.label }}
        </Link>

        <div class="ml-auto flex shrink-0 gap-1.5 pb-2" role="group" aria-label="Dollars every projector shows">
            <button
                v-for="choice in choices" :key="choice.value" type="button"
                class="fin-pill" :aria-pressed="dollars === choice.value" @click="choose(choice.value)"
            >
                {{ choice.label }}
            </button>
        </div>
    </nav>
</template>
