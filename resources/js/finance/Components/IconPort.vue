<script setup>
/**
 * A port: a crane on the dock over a ship, and the water Tabler's own ships
 * sit on. On its 24px grid, taking the same props as its icons.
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
        <path d="M2 16h9" />
        <path d="M4 16l2 -13l2 13" />
        <path d="M3 6h15" />
        <path d="M6 3l8 3" />
        <path d="M16 6v3.5" />
        <path d="M13 13h9l-1.5 4h-6z" />
    </svg>
</template>
