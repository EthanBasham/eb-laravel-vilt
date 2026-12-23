<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Says that Roth accounts have no contributions recorded, when it matters:
 * something on the page pays an early-withdrawal penalty.
 *
 * `runs` are the page's strategies or plans, each with a `summary`.
 */
const props = defineProps({
    accounts: { type: Array, required: true },
    runs: { type: Array, required: true },
});

const matters = computed(() => props.accounts.length > 0 && props.runs.some((run) => run.summary.penalties > 0));
</script>

<template>
    <p v-if="matters" class="rounded-xl border border-fin-gold-300 bg-fin-gold-100 px-4 py-3 text-sm text-fin-charcoal">
        Money is taken out before 59½ here, but what you have contributed to these is not recorded, so all of it counts as growth, taxed and penalised: {{ accounts.join(', ') }}.
        Add your contributions in <Link href="/finance/fleet" class="underline">your fleet</Link>: they come out free.
    </p>
</template>
