<script setup>
import { computed, ref } from 'vue';
import FinDialog from './FinDialog.vue';
import { MONTHS } from '../lib/schedule';

/**
 * The four months a quarterly flow lands in, as four buttons. Clicking one
 * opens a small dialog of all twelve months, four by three, to replace it
 * with; a month another button already holds is not offered.
 */
const months = defineModel({ type: Array, required: true });

const editing = ref(null);
const dialog = ref(null);

const takenByOthers = computed(() => months.value.filter((month, index) => index !== editing.value));

const choose = (month) => {
    const next = [...months.value];
    next[editing.value] = month;
    months.value = next;
    dialog.value?.close();
};
</script>

<template>
    <div class="grid grid-cols-4 gap-1.5">
        <button
            v-for="(month, index) in months" :key="index" type="button" class="fin-pill justify-center"
            :aria-label="`Quarter ${index + 1}: ${MONTHS[month - 1].long}. Change it`" @click="editing = index"
        >
            {{ MONTHS[month - 1].short }}
        </button>
    </div>

    <FinDialog ref="dialog" small :open="editing !== null" :title="editing !== null ? `Quarter ${editing + 1}` : ''" @close="editing = null">
        <div class="grid grid-cols-4 gap-1.5">
            <button
                v-for="(month, index) in MONTHS" :key="month.short" type="button" class="fin-pill justify-center"
                :aria-pressed="months[editing] === index + 1" :disabled="takenByOthers.includes(index + 1)"
                :class="{ 'cursor-not-allowed opacity-40': takenByOthers.includes(index + 1) }"
                @click="choose(index + 1)"
            >
                {{ month.short }}
            </button>
        </div>
    </FinDialog>
</template>
