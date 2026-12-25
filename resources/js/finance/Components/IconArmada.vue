<script setup>
/**
 * Three ships bow on, the lead one in front: IconBattleshipBow in company.
 * On Tabler's 24px grid, taking the same props as its icons.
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
        <path d="M12 21l-2.8 -4l-1.7 -9h9l-1.7 9l-2.8 4" />
        <path d="M12 13v8" />
        <path d="M10 8v-3h4v3" />
        <path d="M12 5v-3" />
        <path d="M5 12.5h-3.5l1.5 4" />
        <path d="M3.8 12.5v-3" />
        <path d="M19 12.5h3.5l-1.5 4" />
        <path d="M20.2 12.5v-3" />
        <path d="M1.5 19.7a2.4 2.4 0 0 1 3.5 0a2.4 2.4 0 0 0 2.5 1.3" />
        <path d="M22.5 19.7a2.4 2.4 0 0 0 -3.5 0a2.4 2.4 0 0 1 -2.5 1.3" />
    </svg>
</template>
