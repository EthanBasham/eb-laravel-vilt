<script setup>
/**
 * A battleship bow on, cutting through the water: IconBattleship
 * from the front. On Tabler's 24px grid, taking the same props as its icons.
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
        <path d="M12 21l-4 -4l-3 -7h14l-3 7l-4 4" />
        <path d="M12 14v7" />
        <path d="M8 10v-3h2v-2h4v2h2v3" />
        <path d="M12 5v-3" />
        <path d="M1.5 18.5a2.4 2.4 0 0 1 3.5 0a2.4 2.4 0 0 0 2.5 1.5" />
        <path d="M22.5 18.5a2.4 2.4 0 0 0 -3.5 0a2.4 2.4 0 0 1 -2.5 1.5" />
    </svg>
</template>
