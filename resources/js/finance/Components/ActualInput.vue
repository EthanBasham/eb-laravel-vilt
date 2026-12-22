<script setup>
import { router } from '@inertiajs/vue3';
import { IconArrowNarrowRight } from '@tabler/icons-vue';
import { computed } from 'vue';

/**
 * A month's line's actual figure, with a button that fills it in with what
 * was planned — or, for an unplanned income, what it came to.
 *
 * Recording is one small PUT, sent when the field is left (the `change`
 * event), not on every keystroke. An emptied field sends null, which the
 * server reads as "forget this figure" — distinct from typing 0, which is a
 * month where the bill really was nothing.
 */
const props = defineProps({
    // A month's row: { id, name, planned, landed, is_unplanned, actual }.
    row: { type: Object, required: true },
    month: { type: String, required: true },
});

const expected = computed(() => (props.row.is_unplanned ? props.row.landed : props.row.planned));

const record = (amount) => {
    router.put(`/finance/glance/actuals/${props.row.id}`, { month: props.month, amount }, {
        preserveScroll: true,
        preserveState: true,
    });
};

const onChange = (event) => {
    const typed = event.target.value.trim();

    record(typed === '' ? null : Number(typed));
};
</script>

<template>
    <div class="flex items-center gap-1">
        <button
            type="button" class="fin-icon-btn shrink-0 disabled:invisible"
            :disabled="row.actual === expected"
            :aria-label="row.is_unplanned ? `Fill the actual for ${row.name} with what it came to` : `Fill the actual for ${row.name} with what was planned`"
            :title="row.is_unplanned ? 'Same as entered' : 'Same as planned'"
            @click="record(expected)"
        >
            <IconArrowNarrowRight :size="16" />
        </button>
        <input
            type="number" min="0" step="0.01" class="px-2 py-1 text-right"
            :value="row.actual" :aria-label="`Actual for ${row.name}`" placeholder="—"
            @change="onChange"
        >
    </div>
</template>
