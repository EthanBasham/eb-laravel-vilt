<script setup>
/**
 * A three-masted sailing ship, over the water Tabler's own ships sit on.
 * On its 24px grid, taking the same props as its icons.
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
        <path d="M4.5 18l-2.5 -3h20l-2 3" />
        <path d="M6 15v-11" />
        <path d="M12 15v-13" />
        <path d="M18 15v-11" />
        <path d="M6 5c2.5 2 2.5 5 0 7" />
        <path d="M12 3c3 2.5 3 6.5 0 9" />
        <path d="M18 5c2.5 2 2.5 5 0 7" />
    </svg>
</template>
