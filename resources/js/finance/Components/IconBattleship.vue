<script setup>
/**
 * A battleship, which Tabler has none of: drawn on its 24px grid, over the
 * water its own ships sit on, and taking the same props as its icons.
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
        <path d="M4 18l-2 -4h20l-2 4" />
        <path d="M8 14v-3h2v-3h4v3h2v3" />
        <path d="M12 8v-5" />
        <path d="M5 14v-2l-3.5 -1.5" />
        <path d="M19 14v-2l3.5 -1.5" />
    </svg>
</template>
