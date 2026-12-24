<script setup>
import { Link } from '@inertiajs/vue3';

/**
 * The row of headline figures a summary card opens with. Each is
 * `{ label, value, hint?, tone?, isBad?, href? }`: `tone` colours the figure,
 * `isBad` its hint, and `href` makes the hint a link.
 */
defineProps({
    figures: { type: Array, required: true },
});
</script>

<template>
    <dl class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,11rem),1fr))] gap-x-8 gap-y-5">
        <div v-for="figure in figures" :key="figure.label">
            <dt class="text-xs font-medium text-fin-grey-500">{{ figure.label }}</dt>
            <dd class="mt-0.5 text-2xl font-semibold tracking-tight" :class="figure.tone ?? 'text-fin-black'">{{ figure.value }}</dd>
            <dd v-if="figure.hint" class="text-xs" :class="figure.isBad ? 'text-fin-red-600' : 'text-fin-grey-500'">
                <Link v-if="figure.href" :href="figure.href" class="font-medium text-fin-green-600 hover:underline">{{ figure.hint }}</Link>
                <template v-else>{{ figure.hint }}</template>
            </dd>
        </div>
    </dl>
</template>
