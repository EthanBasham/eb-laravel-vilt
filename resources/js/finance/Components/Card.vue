<script setup>
/**
 * The white panel everything sits on. A title row when it has a title, and
 * `flush` for a card whose body is a table that should run edge to edge.
 * `fill` keeps the body within a card whose height is limited, so what is in
 * it can scroll.
 * The `subtitle` slot stands in for the prop when the caption needs markup.
 */
defineProps({
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    flush: { type: Boolean, default: false },
    fill: { type: Boolean, default: false },
});
</script>

<template>
    <section class="fin-card rounded-2xl border border-fin-grey-200 bg-fin-white shadow-[0_1px_2px_rgba(18,21,19,0.04)]" :class="{ 'flex flex-col': fill }">
        <header v-if="title || $slots.actions" class="flex flex-wrap items-start justify-between gap-3 px-5 pt-5" :class="flush ? 'pb-4' : 'pb-1'">
            <div>
                <h2 class="text-sm font-semibold text-fin-black">{{ title }}</h2>
                <p v-if="subtitle || $slots.subtitle" class="mt-0.5 text-xs text-fin-grey-500"><slot name="subtitle">{{ subtitle }}</slot></p>
            </div>

            <div class="flex items-center gap-2">
                <slot name="actions" />
            </div>
        </header>

        <!-- A table that ends the card takes its bottom corners (less the border), or a shaded last row squares them off. -->
        <div :class="[flush ? '[&>.overflow-x-auto:last-child]:rounded-b-[15px]' : 'p-5', { 'flex min-h-0 grow flex-col': fill }]">
            <slot />
        </div>
    </section>
</template>
