<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * The Projectors' tabs: one tool to a tab, each its own page. Only the tools
 * the fleet has something for are listed (`tools`, from the server, each a
 * key and a label), so the IRA Projector appears once there is an IRA, the
 * HSA one once there is an HSA, and so on.
 */
const props = defineProps({
    current: { type: String, required: true },
    tools: { type: Array, required: true },
});

const tabs = computed(() => props.tools.map((tool) => ({
    ...tool,
    href: tool.key === 'portfolio' ? '/finance/projectors' : `/finance/projectors/${tool.key}`,
})));
</script>

<template>
    <nav v-if="tabs.length > 1" class="mb-5 flex gap-1 border-b border-fin-grey-200" aria-label="Projectors">
        <Link
            v-for="tab in tabs" :key="tab.key" :href="tab.href"
            class="-mb-px border-b-2 px-4 py-2.5 text-sm font-medium"
            :class="tab.key === current ? 'border-fin-green-500 text-fin-black' : 'border-transparent text-fin-grey-500 hover:text-fin-black'"
            :aria-current="tab.key === current ? 'page' : undefined"
        >
            {{ tab.label }}
        </Link>
    </nav>
</template>
