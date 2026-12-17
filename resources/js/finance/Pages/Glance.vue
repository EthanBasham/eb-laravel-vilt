<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconChevronLeft, IconChevronRight } from '@tabler/icons-vue';
import FinShell from '../Components/FinShell.vue';
import MonthGlancePanel from '../Components/MonthGlancePanel.vue';
import YearGlanceCard from '../Components/YearGlanceCard.vue';

/**
 * At a Glance: a year's card, and below it one month of that year, chosen
 * by the card's month tabs. The two halves are separate props so a month
 * tab can reload the month alone.
 */
const props = defineProps({
    year_glance: Object,
    month_glance: Object,
});

// The month shown, as its number, kept when moving between years.
const monthNumber = () => Number(props.month_glance.month.slice(5));

const yearHref = (year) => `/finance/glance/${year}/${monthNumber()}${props.year_glance.compare ? `?outlook=${props.year_glance.compare.id}` : ''}`;

const chooseOutlook = (event) => {
    const outlook = event.target.value;

    router.get(`/finance/glance/${props.year_glance.year}/${monthNumber()}`, outlook ? { outlook } : {}, { preserveScroll: true, preserveState: true });
};
</script>

<template>
    <FinShell title="At a glance">
        <template #title-aside>
            <Link :href="yearHref(year_glance.previous)" class="fin-btn fin-btn-quiet printing:hidden" aria-label="Previous year"><IconChevronLeft :size="16" /></Link>
            <span class="min-w-16 text-center text-sm font-semibold text-fin-black">{{ year_glance.year }}</span>
            <Link :href="yearHref(year_glance.next)" class="fin-btn fin-btn-quiet printing:hidden" aria-label="Next year"><IconChevronRight :size="16" /></Link>
        </template>

        <template #actions>
            <label v-if="year_glance.outlooks.length" class="flex items-center gap-2 text-sm text-fin-grey-600">
                Compare with
                <select class="!w-auto" :value="year_glance.compare?.id ?? ''" @change="chooseOutlook">
                    <option value="">Nothing</option>
                    <option v-for="outlook in year_glance.outlooks" :key="outlook.id" :value="outlook.id">{{ outlook.name }}</option>
                </select>
            </label>
        </template>

        <div class="flex flex-col gap-8">
            <YearGlanceCard v-bind="year_glance" :selected="month_glance.month" />
            <MonthGlancePanel v-bind="month_glance" />
        </div>
    </FinShell>
</template>
