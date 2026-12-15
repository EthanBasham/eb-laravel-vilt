<script setup>
import { IconHeartFilled, IconShieldFilled } from '@tabler/icons-vue';

/**
 * Marks an expense as a need (shield, blue) or a want (heart, purple) — the
 * split the 50 / 30 / 20 guideline is measured on.
 */
defineProps({
    essential: { type: Boolean, default: false },
});
</script>

<template>
    <!-- Icon only; the word stays for screen readers and as a tooltip. -->
    <span
        class="inline-flex size-5 items-center justify-center rounded-full align-middle"
        :class="essential ? 'bg-fin-navy-100 text-fin-navy-700' : 'bg-fin-purple-100 text-fin-purple-700'"
        :title="essential ? 'Need' : 'Want'"
    >
        <component :is="essential ? IconShieldFilled : IconHeartFilled" :size="12" aria-hidden="true" />
        <span class="sr-only">{{ essential ? 'Need' : 'Want' }}</span>
    </span>
</template>
