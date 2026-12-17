<script setup>
import { money, moneyShort } from '../lib/format';

/**
 * What is paid on a loan over an outlook, escrow aside. It is worked out from
 * the loan, so there is nothing to set here: its rate, payment and balance
 * are moved on the loan's own row, under Liabilities.
 */
defineProps({
    loan: { type: Object, required: true },
});
</script>

<template>
    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-fin-grey-100 px-5 py-3">
        <span class="min-w-[14rem] flex-1">
            <span class="font-medium text-fin-black">{{ loan.name }}</span>
            <span class="ml-2 text-xs text-fin-grey-500">{{ loan.category_label }} · Principal and interest, last paid in {{ loan.last_year }} · Set under Liabilities</span>
        </span>

        <span class="w-28 text-right text-sm tabular-nums text-fin-charcoal">{{ money(loan.series[0]?.amount) }}<span class="block text-[11px] text-fin-grey-500">this year</span></span>
        <span class="w-24 text-right text-sm font-medium tabular-nums text-fin-black">{{ moneyShort(loan.total) }}<span class="block text-[11px] font-normal text-fin-grey-500">whole plan</span></span>

        <span class="w-[18px] shrink-0" aria-hidden="true"></span>
    </div>
</template>
