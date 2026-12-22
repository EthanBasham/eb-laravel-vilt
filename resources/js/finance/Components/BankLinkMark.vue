<script setup>
import { IconLink } from '@tabler/icons-vue';
import { computed } from 'vue';

/**
 * Marks a holding connected to its real account at a bank, naming the
 * account in the tooltip. Shows nothing with no accounts.
 */
const props = defineProps({
    accounts: { type: Array, default: () => [] },
});

const label = computed(() => `Linked to ${props.accounts.join(', ')}`);
</script>

<template>
    <!-- Icon only; the words stay for screen readers and as a tooltip. -->
    <span v-if="accounts.length" class="ml-1.5 inline-flex align-middle text-fin-green-600" :title="label">
        <IconLink :size="14" aria-hidden="true" />
        <span class="sr-only">{{ label }}</span>
    </span>
</template>
