<script setup>
import { router } from '@inertiajs/vue3';
import { IconChevronDown, IconPencil, IconTrash } from '@tabler/icons-vue';
import { ref } from 'vue';
import BalanceUpdateCorrection from './BalanceUpdateCorrection.vue';
import { asDate, money, moneyExact } from '../lib/format';

/**
 * One month's balance updates, newest first: each opens to every account's
 * balance, and can be corrected or removed.
 */
defineProps({
    // Each with its lines, as BalanceHistoryBoard::updatesIn() gives them.
    updates: { type: Array, required: true },
});

// The update opened to its accounts, and the one being corrected.
const opened = ref(null);
const correcting = ref(null);

const removeUpdate = (update) => {
    if (window.confirm(`Remove the balance update of ${asDate(update.taken_at)}? The balances themselves stay as they are.`)) {
        router.delete(`/finance/glance/balance-updates/${update.id}`, { preserveScroll: true });
    }
};

const timeOf = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
</script>

<template>
    <ul>
        <li v-for="update in updates" :key="update.id" class="border-t border-fin-grey-100">
            <div class="flex items-center gap-3 px-5 py-2.5 text-sm">
                <button type="button" class="fin-icon-btn" :aria-label="`Show the balances of ${asDate(update.taken_at)}`" :aria-expanded="opened === update.id" @click="opened = opened === update.id ? null : update.id">
                    <IconChevronDown :size="16" class="transition-transform" :class="{ '-rotate-90': opened !== update.id }" />
                </button>
                <span class="flex-1">
                    <span class="font-medium text-fin-black">{{ asDate(update.taken_at, { month: 'short', day: 'numeric' }) }}</span>
                    <span class="ml-1 text-xs text-fin-grey-500">{{ timeOf(update.taken_at) }}</span>
                    <span v-if="update.is_used" class="ml-2 rounded-full bg-fin-green-100 px-2 py-0.5 text-[11px] text-fin-green-700">In use</span>
                </span>
                <span class="tabular-nums text-fin-grey-600">{{ money(update.assets) }} − {{ money(update.liabilities) }} =</span>
                <span class="w-28 text-right font-semibold tabular-nums text-fin-black">{{ money(update.net_worth) }}</span>
                <button type="button" class="fin-icon-btn" :aria-label="`Correct the balance update of ${asDate(update.taken_at)}`" :aria-pressed="correcting === update.id" @click="correcting = correcting === update.id ? null : update.id"><IconPencil :size="16" /></button>
                <button type="button" class="fin-icon-btn" :aria-label="`Remove the balance update of ${asDate(update.taken_at)}`" @click="removeUpdate(update)"><IconTrash :size="16" /></button>
            </div>
            <BalanceUpdateCorrection v-if="correcting === update.id" :key="update.id" :update="update" @close="correcting = null" />
            <div v-else-if="opened === update.id" class="grid gap-x-8 gap-y-1 bg-fin-cream-50/60 px-14 py-3 text-xs sm:grid-cols-2">
                <p v-for="(line, index) in update.lines" :key="index" class="flex justify-between gap-3">
                    <span class="flex items-center gap-1.5 text-fin-charcoal">
                        {{ line.name }}
                        <span v-if="line.is_changed" class="text-fin-green-600" title="Typed in this update">•</span>
                    </span>
                    <span class="tabular-nums" :class="line.side === 'liability' ? 'text-fin-red-600' : 'text-fin-grey-600'">{{ line.side === 'liability' ? '−' : '' }}{{ moneyExact(line.balance) }}</span>
                </p>
            </div>
        </li>
    </ul>
</template>
