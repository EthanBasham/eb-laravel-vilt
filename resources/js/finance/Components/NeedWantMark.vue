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
    <span
        class="inline-flex w-13 items-center justify-center gap-1 rounded-full px-1.5 py-0.5 align-middle text-[0.6875rem] font-medium leading-none"
        :class="essential ? 'bg-fin-navy-100 text-fin-navy-700' : 'bg-fin-purple-100 text-fin-purple-700'"
    >
        <component :is="essential ? IconShieldFilled : IconHeartFilled" :size="11" aria-hidden="true" />
        {{ essential ? 'Need' : 'Want' }}
    </span>
</template>
