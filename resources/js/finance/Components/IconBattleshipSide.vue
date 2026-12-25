<script setup>
/**
 * A battleship from the side, its gun forward, over the water Tabler's own
 * ships sit on. On its 24px grid, taking the same props as its icons.
 */
defineProps({
    size: { type: [Number, String], default: 24 },
    strokeWidth: { type: [Number, String], default: 2 },
});
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg" :width="size" :height="size" viewBox="0 0 24 24"
        fill="none" stroke="currentColor" :stroke-width="strokeWidth" stroke-linecap="round" stroke-linejoin="round"
    >
        <path d="M2 20a2.4 2.4 0 0 0 2 1a2.4 2.4 0 0 0 2 -1a2.4 2.4 0 0 1 2 -1a2.4 2.4 0 0 1 2 1a2.4 2.4 0 0 0 2 1a2.4 2.4 0 0 0 2 -1a2.4 2.4 0 0 1 2 -1a2.4 2.4 0 0 1 2 1a2.4 2.4 0 0 0 2 1a2.4 2.4 0 0 0 2 -1" />
        <path d="M3.5 17.5l-1.5 -3.5h20l-2.5 3.5" />
        <path d="M7 14v-3h2v-4h3v4h2v3" />
        <path d="M10.5 7v-4" />
        <path d="M17 14v-2.5l5 -1.5" />
    </svg>
</template>
