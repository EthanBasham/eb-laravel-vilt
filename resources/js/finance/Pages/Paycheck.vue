<script setup>
import { Link, router } from '@inertiajs/vue3';
import { IconArrowLeft, IconPencil, IconPlus, IconTrash } from '@tabler/icons-vue';
import { computed, ref } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import PaycheckLineForm from '../Components/PaycheckLineForm.vue';
import StatTile from '../Components/StatTile.vue';
import { asDate, money, moneyExact } from '../lib/format';

/**
 * One job's paycheck, top to bottom: the gross, what comes out before tax,
 * the taxes, what comes out after, and what is left to take home — then the
 * benefits paid on top, and what the job is worth in all. One-time pay, a
 * bonus, shows just its gross, the taxes withheld and what is left.
 */
const props = defineProps({
    flow: Object,
    paychecks_a_year: Number,
    lines: Array,
    summary: Object,
    accounts: Array,
    types: Object,
    sections: Object,
    bases: Object,
});

const isOnce = computed(() => props.flow.frequency === 'once');

// Per paycheck or per year, for the whole page.
const per = ref('per_paycheck');
const figure = (figures) => figures[per.value];
// To the cent on one-time pay, to check against the deposit.
const tile = (figures) => (isOnce.value ? moneyExact : money)(figure(figures));
const lineFigure = (line) => (per.value === 'annual' ? line.annual_amount : line.per_paycheck);

const isBeforeTax = (line) => Boolean(props.types[line.type]?.skips_income_tax);
const beforeTax = computed(() => props.lines.filter((line) => line.section === 'deduction' && isBeforeTax(line)));
const taxes = computed(() => props.lines.filter((line) => line.section === 'tax'));
const afterTax = computed(() => props.lines.filter((line) => line.section === 'deduction' && !isBeforeTax(line)));
const benefits = computed(() => props.lines.filter((line) => line.section === 'benefit'));

// The stub, in order: each group under a heading, with its total.
const stub = computed(() => [
    { key: 'before_tax', title: 'Before-tax deductions', lines: beforeTax.value, section: 'deduction', total: props.summary.before_tax },
    { key: 'taxes', title: 'Taxes', lines: taxes.value, section: 'tax', total: props.summary.taxes },
    { key: 'after_tax', title: 'After-tax deductions', lines: afterTax.value, section: 'deduction', total: props.summary.after_tax },
].filter((group) => !isOnce.value || group.section === 'tax'));

const form = ref({ open: false, line: null, section: 'deduction' });
const add = (section) => { form.value = { open: true, line: null, section }; };
const edit = (line) => { form.value = { open: true, line, section: line.section }; };

const remove = (line) => {
    if (window.confirm(`Remove ${line.label}?`)) {
        router.delete(`/finance/paycheck-lines/${line.id}`, { preserveScroll: true });
    }
};

const basisNote = (line) => (line.basis === 'percent' ? `${line.amount}% of gross` : (line.basis === 'annual' ? `${moneyExact(line.amount)} a year` : ''));
</script>

<template>
    <FinShell :title="flow.name" :subtitle="isOnce ? `One-time pay${flow.starts_on ? ` · ${asDate(flow.starts_on)}` : ''}` : `Paycheck · ${flow.frequency_label}, ${paychecks_a_year} a year`">
        <template #actions>
            <Link href="/finance/cashflow" class="fin-btn fin-btn-quiet"><IconArrowLeft :size="16" /> Income &amp; expenses</Link>
            <div v-if="!isOnce" class="flex rounded-xl border border-fin-grey-200 p-0.5 text-sm" role="group" aria-label="Show figures">
                <button v-for="(label, key) in { per_paycheck: 'Per paycheck', annual: 'Per year' }" :key="key" type="button" class="rounded-lg px-3 py-1" :class="per === key ? 'bg-fin-charcoal text-fin-white' : 'text-fin-grey-600'" @click="per = key">{{ label }}</button>
            </div>
        </template>

        <div class="flex flex-col gap-5">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatTile label="Gross" :value="tile(summary.gross)" :hint="isOnce ? 'Before tax' : per === 'annual' ? `${money(summary.gross.per_paycheck)} a paycheck` : `${money(summary.gross.annual)} a year`" />
                <StatTile label="Taxes" :value="tile(summary.taxes)" :hint="summary.gross.annual ? `${(summary.taxes.annual / summary.gross.annual * 100).toFixed(1)}% of gross withheld` : ''" />
                <StatTile feature label="Take-home" :value="tile(summary.take_home)" :hint="isOnce ? 'What reaches the bank' : `${money(summary.take_home.monthly)} a month`" />
                <StatTile v-if="!isOnce" accent label="Total compensation" :value="money(summary.total_compensation.annual)" :hint="summary.benefits.annual ? `A year, with ${money(summary.benefits.annual)} of benefits` : 'A year. Add benefits to see their worth.'" />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-3">
                <Card title="The paycheck" subtitle="From gross to take-home. The gross is the income's own amount; edit it on Income &amp; expenses." class="xl:col-span-2" flush>
                    <template #actions>
                        <button v-if="!isOnce" type="button" class="fin-btn fin-btn-quiet" @click="add('deduction')"><IconPlus :size="16" /> Deduction</button>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="add('tax')"><IconPlus :size="16" /> Tax</button>
                    </template>

                    <table class="w-full text-sm">
                        <tbody>
                            <tr class="border-y border-fin-grey-200 bg-fin-cream-50">
                                <td class="px-5 py-2.5 font-medium text-fin-black">Gross pay</td>
                                <td class="px-3 py-2.5"></td>
                                <td class="px-3 py-2.5 text-right font-semibold text-fin-black">{{ moneyExact(figure(summary.gross)) }}</td>
                                <td class="w-20 px-5"></td>
                            </tr>
                        </tbody>
                        <tbody v-for="group in stub" :key="group.key">
                            <tr class="border-b border-fin-grey-100 text-xs text-fin-grey-500">
                                <td class="px-5 pb-1 pt-4 font-medium" colspan="4">{{ group.title }}</td>
                            </tr>
                            <tr v-if="!group.lines.length" class="border-b border-fin-grey-100">
                                <td class="px-5 py-2.5 text-fin-grey-500" colspan="4">None</td>
                            </tr>
                            <tr v-for="line in group.lines" :key="line.id" class="border-b border-fin-grey-100">
                                <td class="px-5 py-2.5">
                                    <span class="text-fin-black">{{ line.label }}</span>
                                    <span v-if="line.account_name" class="block text-xs text-fin-grey-500">Into {{ line.account_name }}</span>
                                </td>
                                <td class="px-3 py-2.5 text-xs text-fin-grey-500">{{ basisNote(line) }}</td>
                                <td class="px-3 py-2.5 text-right text-fin-red-600">−{{ moneyExact(lineFigure(line)) }}</td>
                                <td class="whitespace-nowrap px-5 py-2.5 text-right">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${line.label}`" @click="edit(line)"><IconPencil :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove ${line.label}`" @click="remove(line)"><IconTrash :size="16" /></button>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-fin-grey-200 bg-fin-cream-50">
                                <td class="px-5 py-3 font-medium text-fin-black" colspan="2">Take-home</td>
                                <td class="px-3 py-3 text-right font-semibold text-fin-green-600">{{ moneyExact(figure(summary.take_home)) }}</td>
                                <td class="px-5"></td>
                            </tr>
                        </tfoot>
                    </table>
                </Card>

                <Card v-if="!isOnce" title="Company benefits" :subtitle="`${money(summary.benefits.annual)} a year, paid on top. Not income: counted only in what the job is worth.`" flush>
                    <template #actions>
                        <button type="button" class="fin-btn fin-btn-quiet" @click="add('benefit')"><IconPlus :size="16" /> Benefit</button>
                    </template>

                    <p v-if="!benefits.length" class="border-t border-fin-grey-100 px-5 py-6 text-sm text-fin-grey-500">None yet. A 401(k) match, the employer's HSA money, its share of your premiums.</p>

                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="line in benefits" :key="line.id" class="border-t border-fin-grey-100">
                                <td class="px-5 py-2.5">
                                    <span class="text-fin-black">{{ line.label }}</span>
                                    <span class="block text-xs text-fin-grey-500">
                                        {{ basisNote(line) || `${moneyExact(line.per_paycheck)} a paycheck` }}<template v-if="line.account_name"> · into {{ line.account_name }}</template>
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-right text-fin-black">{{ money(line.annual_amount) }}<span class="block text-[11px] text-fin-grey-500">a year</span></td>
                                <td class="whitespace-nowrap py-2.5 pr-3 text-right">
                                    <button type="button" class="fin-icon-btn" :aria-label="`Edit ${line.label}`" @click="edit(line)"><IconPencil :size="16" /></button>
                                    <button type="button" class="fin-icon-btn" :aria-label="`Remove ${line.label}`" @click="remove(line)"><IconTrash :size="16" /></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </Card>
            </div>
        </div>

        <PaycheckLineForm
            :open="form.open" :flow-id="flow.id" :line="form.line" :section="form.section" :is-once="isOnce"
            :types="types" :bases="bases" :accounts="accounts"
            @close="form.open = false"
        />
    </FinShell>
</template>
