<script setup>
import Card from './Card.vue';
import { asDate, asMonth, moneyExact } from '../lib/format';

/** What the bank shows was paid on a loan in recent months, against what was due then (LoanBoard). */
defineProps({
    payments: { type: Array, required: true },
});

const statusOf = (payment) => {
    if (payment.is_to_come) return { text: 'Not due yet', tone: 'text-fin-grey-500' };
    if (payment.is_pending) return { text: 'Pending', tone: 'text-fin-grey-500' };
    if (payment.paid === null) return { text: 'Not found', tone: 'text-fin-red-600' };

    const off = payment.paid - payment.due;
    const review = payment.is_unreviewed ? ', to review' : '';

    if (Math.abs(off) < 0.005) return { text: `As due${review}`, tone: 'text-fin-green-600' };

    return { text: `${moneyExact(Math.abs(off))} ${off > 0 ? 'more' : 'less'} than due${review}`, tone: off > 0 ? 'text-fin-green-600' : 'text-fin-red-600' };
};
</script>

<template>
    <Card title="Payments" subtitle="What your bank shows, against what was due." flush>
        <ul>
            <li v-for="payment in payments" :key="payment.month" class="flex items-center gap-4 border-t border-fin-grey-100 px-5 py-2.5 text-sm">
                <span class="min-w-0 flex-1">
                    <span class="font-medium text-fin-black">{{ asMonth(payment.month) }}</span>
                    <span class="block text-xs text-fin-grey-500">{{ payment.due_on ? `Due ${asDate(payment.due_on, { month: 'short', day: 'numeric' })}` : 'No payment day set' }}</span>
                </span>
                <span class="text-right">
                    <span class="font-semibold text-fin-black">{{ moneyExact(payment.paid ?? payment.due) }}</span>
                    <span class="block text-xs" :class="statusOf(payment).tone">{{ statusOf(payment).text }}</span>
                </span>
            </li>
        </ul>
    </Card>
</template>
