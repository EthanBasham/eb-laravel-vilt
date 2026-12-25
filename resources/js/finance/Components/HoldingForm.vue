<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { IconChevronDown, IconTrash } from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import CardFields from './CardFields.vue';
import Field from './Field.vue';
import FinDialog from './FinDialog.vue';
import LoanRecordFields from './LoanRecordFields.vue';
import { moneyExact } from '../lib/format';

/**
 * Add or edit one row of the fleet.
 *
 * One form for both sides of the balance sheet. The fields are the same; what
 * changes is what they are called — a "balance" is a value for an asset and
 * a debt for a liability, the rate is growth or APR, the monthly figure a
 * contribution or a payment. A credit card has a layout of its own
 * (CardFields), with what is seldom changed folded under More.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    // The holding being edited, or null to add one.
    holding: { type: Object, default: null },
    // Which side a new holding starts on.
    side: { type: String, default: 'asset' },
    // The user's assets, for "secured against".
    assets: { type: Array, default: () => [] },
    // The compound account this one sits inside, as { id, name, type }. Set
    // when adding an account from a retirement account's page, or editing one
    // that is already inside it. It narrows the type list to what the parent
    // can hold, and is sent back as `parent_id`.
    parent: { type: Object, default: null },
    // The armada a new holding starts in — set when adding from an armada's
    // page. Elsewhere it starts in the default armada, if there is one.
    armadaId: { type: Number, default: null },
    // The flotilla it is in or is being added to, as { id, name, kind }. It
    // narrows the types to the kind's, and takes the place of "secured
    // against" and the armada: a loan in a flotilla is secured by its asset,
    // and everything in one sails in its armada.
    flotilla: { type: Object, default: null },
    // Whether it can be removed from here: on its own page, which has no
    // other button for it and handles `remove`.
    removable: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'remove']);

const lists = computed(() => usePage().props.lists);
const armadas = computed(() => usePage().props.armadas ?? []);
const types = computed(() => lists.value.holding_types);
const payingAccounts = computed(() => (usePage().props.accounts ?? []).filter((account) => account.holds_cash));
const dialog = ref(null);
// Whether a credit card's More is unfolded.
const showsMore = ref(false);

const form = useForm({
    type: '',
    plan_type: null,
    tax_type: null,
    parent_id: null,
    armada_id: null,
    flotilla_id: null,
    name: '',
    institution: '',
    balance: 0,
    // How much of a Roth account was paid in; blank is not known.
    contributed: null,
    credit_limit: null,
    is_liquid: true,
    annual_rate: 0,
    // Grow at the market return instead of the rate above, which is kept for
    // when this is turned off again.
    follows_market: false,
    monthly_contribution: 0,
    // Paid with a mortgage on top of its principal and interest, and the
    // month ('YYYY-MM') a change to it starts; blank is this month.
    escrow: 0,
    escrow_from: null,
    // The day of the month a debt's payment is due; blank spreads it over the month.
    payment_day: null,
    // The account a debt is paid from; none unless one is chosen.
    payment_account_id: null,
    // A credit card's base cashback, the day its statement closes, whether
    // autopay clears each statement, and where its rewards are paid.
    cashback_rate: null,
    statement_day: null,
    pays_in_full: false,
    rewards_account_id: null,
    // The rest of a loan's latest record, beside the rate and payment above.
    closed_on: null,
    first_payment_on: null,
    amount: null,
    term_months: null,
    secured_by_id: null,
    notes: '',
});

// What the type select offers. Inside a compound account, only the types it
// can hold; otherwise everything, grouped by side of the balance sheet.
const grouped = computed(() => {
    if (props.flotilla) {
        const kind = lists.value.flotilla_kinds[props.flotilla.kind];
        const side = props.holding?.side ?? props.side;

        return { [`In ${props.flotilla.name}`]: kind[side === 'asset' ? 'asset_types' : 'loan_types'].map((key) => [key, types.value[key]]) };
    }

    if (props.parent) {
        const holds = types.value[props.parent.type]?.holds ?? [];

        return { [`Inside ${props.parent.name}`]: holds.map((key) => [key, types.value[key]]) };
    }

    return {
        Assets: Object.entries(types.value).filter(([, type]) => type.side === 'asset'),
        Liabilities: Object.entries(types.value).filter(([, type]) => type.side === 'liability'),
    };
});

const firstTypeOn = (side) => Object.values(grouped.value).flat().find(([, type]) => type.side === side)?.[0];

// A retirement account needs its two facts; nothing else has them. Offer the
// commonest pair when the type becomes retirement and the fields are empty.
const fillRetirementFacts = () => {
    if (form.type === 'retirement') {
        form.plan_type ??= '401k';
        form.tax_type ??= 'traditional';
    }
};

// Refill the form each time the dialog opens: a working copy, so cancelling
// leaves the page as it was.
watch(() => props.open, (open) => {
    if (!open) return;

    form.clearErrors();
    showsMore.value = false;

    if (props.holding) {
        form.type = props.holding.type;
        form.plan_type = props.holding.plan_type;
        form.tax_type = props.holding.tax_type;
        form.parent_id = props.holding.parent_id;
        form.armada_id = props.holding.armada_id;
        form.flotilla_id = props.holding.flotilla_id ?? null;
        // A built name is left out, so the field stays blank and the name
        // keeps following the account's facts unless one is typed in.
        form.name = props.holding.has_own_name ? props.holding.name : '';
        form.institution = props.holding.institution ?? '';
        form.balance = props.holding.balance;
        form.contributed = props.holding.contributed ?? null;
        form.credit_limit = props.holding.credit_limit;
        form.is_liquid = props.holding.is_liquid;
        form.annual_rate = props.holding.annual_rate;
        form.follows_market = props.holding.follows_market;
        form.monthly_contribution = props.holding.monthly_contribution;
        form.escrow = props.holding.escrow ?? 0;
        form.escrow_from = null;
        form.payment_day = props.holding.payment_day ?? null;
        form.payment_account_id = props.holding.payment_account_id ?? null;
        form.cashback_rate = props.holding.cashback_rate ?? null;
        form.statement_day = props.holding.statement_day ?? null;
        form.pays_in_full = props.holding.pays_in_full ?? false;
        form.rewards_account_id = props.holding.rewards_account_id ?? null;
        // The first payment first, so the closing date does not suggest one over it.
        form.first_payment_on = props.holding.first_payment_on ?? null;
        form.closed_on = props.holding.closed_on ?? null;
        form.amount = props.holding.amount ?? null;
        form.term_months = props.holding.term_months ?? null;
        form.secured_by_id = props.holding.secured_by_id;
        form.notes = props.holding.notes ?? '';

        return;
    }

    form.reset();
    form.type = firstTypeOn(props.side);
    form.parent_id = props.parent?.id ?? null;
    form.armada_id = props.armadaId ?? armadas.value.find((armada) => armada.is_default)?.id ?? null;
    form.flotilla_id = props.flotilla?.id ?? null;
    form.annual_rate = types.value[form.type].rate;
    fillRetirementFacts();
    // A new card is taken to be paid in full, if there is an account to pay it from.
    form.pays_in_full = payingAccounts.value.length > 0;
}, { immediate: true });

const isLiability = computed(() => types.value[form.type]?.side === 'liability');
/*
 * A retirement account or HSA may go unnamed, and is then called by its
 * institution and type, as the server builds it: "Fidelity Roth IRA". The
 * placeholder shows the name it will get.
 */
const buildsName = computed(() => Boolean(types.value[form.type]?.builds_name));
const builtName = computed(() => {
    const label = form.type === 'retirement'
        ? [lists.value.retirement_tax_types[form.tax_type]?.label, lists.value.retirement_plans[form.plan_type]?.label].filter(Boolean).join(' ')
        : types.value[form.type]?.label;

    return [form.institution?.trim(), label].filter(Boolean).join(' ');
});

// Brokerage, retirement and HSA accounts may follow the market return, set
// once on the settings page, instead of a rate of their own.
const canFollowMarket = computed(() => Boolean(types.value[form.type]?.follows_market));
const marketReturnRate = computed(() => usePage().props.market_return_rate);

const hasEscrow = computed(() => Boolean(types.value[form.type]?.has_escrow));
const hasLoanRecords = computed(() => Boolean(types.value[form.type]?.has_loan_records));
const totalPayment = computed(() => (Number(form.monthly_contribution) || 0) + (Number(form.escrow) || 0));
// A change to an escrow already recorded leaves what was paid before it alone.
const escrowChanges = computed(() => (props.holding?.escrow_entries?.length ?? 0) > 0 && Number(form.escrow) !== props.holding.escrow);

// A Roth account's own contributions, kept on it rather than on what is inside it.
const isRoth = computed(() => form.type === 'retirement' && form.tax_type === 'roth' && !form.parent_id);

const hasLiquidityChoice = computed(() => Boolean(types.value[form.type]?.has_liquidity_choice));
const hasCreditLimit = computed(() => Boolean(types.value[form.type]?.has_credit_limit));
// A credit card: cashback, statements and autopay.
const hasRewards = computed(() => Boolean(types.value[form.type]?.has_rewards));
// On autopay the statement is the payment, so none is typed.
const isAutopay = computed(() => hasRewards.value && form.pays_in_full);

// A card's type is seldom changed once it is one, so it goes under More.
const foldsType = computed(() => hasRewards.value && props.holding?.type === form.type);
const typeError = computed(() => form.errors.type || form.errors.parent_id);
const hasArmadaChoice = computed(() => armadas.value.length > 0 && !form.parent_id && !form.flotilla_id);
const moreSummary = computed(() => [
    foldsType.value ? types.value[form.type].label : null,
    hasArmadaChoice.value ? (armadas.value.find((armada) => armada.id === form.armada_id)?.name ?? 'Unassigned') : null,
    form.notes ? 'Has notes' : 'No notes',
].filter(Boolean).join(' · '));

// An error on a folded field unfolds it.
watch(() => form.errors, (errors) => {
    if (errors.type || errors.parent_id || errors.armada_id || errors.notes) {
        showsMore.value = true;
    }
});

// Picking a type on a new holding offers that type's usual rate. Left alone
// when editing, where the rate on screen is one somebody chose.
const onTypeChange = () => {
    if (!props.holding) {
        form.annual_rate = types.value[form.type].rate;
    }

    fillRetirementFacts();
};

// While an account holds others, its own balance, rate and contribution are
// not what it is worth — theirs are — so the form says so rather than taking
// figures that will be ignored.
const isCompound = computed(() => (props.holding?.children_count ?? 0) > 0);

const save = () => {
    const options = { preserveScroll: true, onSuccess: () => dialog.value?.close() };

    // A card is secured by nothing and its form doesn't ask, so one changed
    // from a type that was lets go of it.
    const becomesCard = hasRewards.value && !foldsType.value;

    // An emptied escrow is none, not one left as it was.
    form.transform((data) => ({ ...data, secured_by_id: becomesCard ? null : data.secured_by_id, monthly_contribution: isAutopay.value ? 0 : data.monthly_contribution, contributed: data.contributed === '' ? null : data.contributed, closed_on: data.closed_on || null, first_payment_on: data.first_payment_on || null, escrow: hasEscrow.value ? data.escrow || 0 : null, escrow_from: escrowChanges.value ? data.escrow_from || null : null }));

    if (props.holding) {
        form.patch(`/finance/fleet/${props.holding.id}`, options);
    } else {
        form.post('/finance/fleet', options);
    }
};
</script>

<template>
    <FinDialog ref="dialog" :open="open" :title="holding ? `Edit ${holding.name}` : (parent ? `Add an account inside ${parent.name}` : (flotilla ? `Add to ${flotilla.name}` : 'Add to your fleet'))" @close="emit('close')">
        <form class="flex flex-col gap-4" @submit.prevent="save">
            <Field v-if="!foldsType" label="Type" :error="typeError">
                <select v-model="form.type" @change="onTypeChange">
                    <optgroup v-for="(options, label) in grouped" :key="label" :label="label">
                        <option v-for="[key, type] in options" :key="key" :value="key">{{ type.label }}</option>
                    </optgroup>
                </select>
            </Field>

            <div v-if="form.type === 'retirement'" class="grid gap-4 sm:grid-cols-2">
                <Field label="Plan" :error="form.errors.plan_type">
                    <select v-model="form.plan_type">
                        <option v-for="(plan, key) in lists.retirement_plans" :key="key" :value="key">{{ plan.label }}</option>
                    </select>
                </Field>
                <!-- A fieldset rather than a Field: Field is a <label> around one
                     control, and a radio group is several controls, each with
                     a label of its own, under one legend. -->
                <fieldset>
                    <legend class="mb-1 block text-xs font-medium text-fin-grey-600">Tax treatment</legend>
                    <div class="flex h-[2.375rem] items-center gap-5">
                        <label v-for="(taxType, key) in lists.retirement_tax_types" :key="key" class="flex items-center gap-2 text-sm text-fin-charcoal">
                            <input v-model="form.tax_type" type="radio" name="tax_type" :value="key">
                            {{ taxType.label }}
                        </label>
                    </div>
                    <span v-if="form.errors.tax_type" class="mt-1 block text-xs text-fin-red-600">{{ form.errors.tax_type }}</span>
                </fieldset>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <Field label="Name" :error="form.errors.name">
                    <input
                        v-model="form.name" type="text" :required="!buildsName" maxlength="80"
                        :placeholder="buildsName ? builtName : (hasRewards ? 'e.g. Everyday card' : 'e.g. Joint brokerage')"
                    >
                </Field>
                <Field :label="hasRewards ? 'Issuer' : 'Institution'" :error="form.errors.institution">
                    <input v-model="form.institution" type="text" maxlength="80">
                </Field>
            </div>

            <p v-if="isCompound" class="rounded-xl bg-fin-cream-100 px-4 py-3 text-xs text-fin-grey-600">
                This account holds {{ holding.children_count }} {{ holding.children_count === 1 ? 'account' : 'accounts' }}, so its value, growth and
                contributions are theirs added up. Edit those on each account inside it.
            </p>

            <CardFields v-else-if="hasRewards" :card="form" :errors="form.errors" :accounts="payingAccounts" />

            <div v-else class="grid gap-4 sm:grid-cols-3">
                <Field
                    :label="isLiability ? 'Balance owed' : 'Current value'" prefix="$" :error="form.errors.balance"
                    :hint="!isLiability && holding?.positions_count ? 'Ignored while the account has positions.' : ''"
                >
                    <input v-model.number="form.balance" type="number" min="0" step="0.01" required>
                </Field>
                <div>
                    <Field
                        :label="isLiability ? 'Interest rate (APR)' : 'Expected growth'" suffix="% / yr" :error="form.errors.annual_rate || form.errors.follows_market"
                        :hint="canFollowMarket && form.follows_market && holding?.positions_count ? 'Used in place of its positions\' returns.' : ''"
                    >
                        <input v-if="canFollowMarket && form.follows_market" :value="marketReturnRate" type="number" disabled>
                        <input v-else v-model.number="form.annual_rate" type="number" step="0.001" :required="!isLiability">
                    </Field>
                    <label v-if="canFollowMarket" class="mt-1.5 flex items-center gap-2 text-xs font-medium text-fin-charcoal" title="Grows at the market return set on the settings page.">
                        <input v-model="form.follows_market" type="checkbox">
                        Follows market
                    </label>
                </div>
                <Field
                    :label="hasEscrow ? 'Principal and interest' : (isLiability ? 'Monthly payment' : 'Monthly contribution')" prefix="$" :error="form.errors.monthly_contribution"
                    :hint="holding?.set_by_payroll ? 'Set by payroll: the paycheck lines paid into it.' : ''"
                >
                    <input v-model.number="form.monthly_contribution" type="number" min="0" step="0.01" :required="!isLiability" :disabled="holding?.set_by_payroll">
                </Field>
            </div>

            <Field v-if="isRoth" label="Your contributions so far" prefix="$" hint="What you paid in, not what it earned, plus anything converted over five years ago. It can be taken out at any age, so early plans depend on it. Blank is not known." :error="form.errors.contributed">
                <input v-model.number="form.contributed" type="number" min="0" step="0.01">
            </Field>

            <div v-if="hasEscrow" class="grid gap-4 sm:grid-cols-3">
                <Field label="Escrow" prefix="$" hint="Property tax and insurance." :error="form.errors.escrow">
                    <input v-model.number="form.escrow" type="number" min="0" step="0.01">
                </Field>
                <Field v-if="escrowChanges" label="New escrow from" hint="Blank is this month." :error="form.errors.escrow_from">
                    <input v-model="form.escrow_from" type="month">
                </Field>
                <div>
                    <span class="mb-1 block text-xs font-medium text-fin-grey-600">Total monthly payment</span>
                    <span class="flex h-[2.375rem] items-center font-semibold text-fin-black">{{ moneyExact(totalPayment) }}</span>
                </div>
            </div>

            <div v-if="isLiability && !hasRewards" class="grid gap-4 sm:grid-cols-2">
                <Field label="Payment due on day" hint="Of each month. Blank spreads it over the month on the At a glance calendar." :error="form.errors.payment_day">
                    <input v-model.number="form.payment_day" type="number" min="1" max="31" step="1" placeholder="—">
                </Field>
                <Field v-if="payingAccounts.length" label="Paid from" hint="The account it comes out of, in cash on hand and the projections." :error="form.errors.payment_account_id">
                    <select v-model="form.payment_account_id">
                        <option :value="null">No account in particular</option>
                        <option v-for="account in payingAccounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                    </select>
                </Field>
            </div>

            <LoanRecordFields v-if="hasLoanRecords" :loan="form" :errors="form.errors" :refinanced="Boolean(holding?.is_refinanced)" />

            <label v-if="hasLiquidityChoice" class="flex items-center gap-2 text-sm text-fin-charcoal">
                <input v-model="form.is_liquid" type="checkbox">
                Liquid
            </label>

            <Field v-if="hasCreditLimit && !hasRewards && !isCompound" label="Credit limit" prefix="$" :error="form.errors.credit_limit">
                <input v-model.number="form.credit_limit" type="number" min="0" step="0.01">
            </Field>

            <Field v-if="isLiability && !hasRewards && assets.length && !form.flotilla_id" label="Secured against" hint="The asset this debt is borrowed against, if any." :error="form.errors.secured_by_id">
                <select v-model="form.secured_by_id">
                    <option :value="null">Nothing</option>
                    <option v-for="asset in assets" :key="asset.id" :value="asset.id">{{ asset.name }}</option>
                </select>
            </Field>

            <section v-if="hasRewards" class="flex flex-col gap-3 border-t border-fin-grey-200 pt-4">
                <button type="button" class="flex w-full items-center gap-2 text-left text-sm" :aria-expanded="showsMore" @click="showsMore = !showsMore">
                    <span class="font-semibold text-fin-black">More</span>
                    <span class="min-w-0 flex-1 truncate text-fin-grey-600">{{ showsMore ? '' : moreSummary }}</span>
                    <IconChevronDown :size="16" class="shrink-0 text-fin-grey-500 transition-transform" :class="{ 'rotate-180': showsMore }" />
                </button>

                <template v-if="showsMore">
                    <div v-if="foldsType || hasArmadaChoice" class="grid gap-4" :class="{ 'sm:grid-cols-2': foldsType && hasArmadaChoice }">
                        <Field v-if="foldsType" label="Type" :error="typeError">
                            <select v-model="form.type" @change="onTypeChange">
                                <optgroup v-for="(options, label) in grouped" :key="label" :label="label">
                                    <option v-for="[key, type] in options" :key="key" :value="key">{{ type.label }}</option>
                                </optgroup>
                            </select>
                        </Field>
                        <Field v-if="hasArmadaChoice" label="Armada" :error="form.errors.armada_id">
                            <select v-model="form.armada_id">
                                <option :value="null">Unassigned</option>
                                <option v-for="armada in armadas" :key="armada.id" :value="armada.id">{{ armada.name }}</option>
                            </select>
                        </Field>
                    </div>
                    <Field label="Notes" :error="form.errors.notes">
                        <textarea v-model="form.notes" rows="2" maxlength="2000" />
                    </Field>
                </template>
            </section>

            <!-- An account inside another sails with the outer one, and a holding in a flotilla with the flotilla. -->
            <template v-else>
                <Field v-if="hasArmadaChoice" label="Armada" hint="The part of the fleet it belongs with." :error="form.errors.armada_id">
                    <select v-model="form.armada_id">
                        <option :value="null">Unassigned</option>
                        <option v-for="armada in armadas" :key="armada.id" :value="armada.id">{{ armada.name }}</option>
                    </select>
                </Field>

                <Field label="Notes" :error="form.errors.notes">
                    <textarea v-model="form.notes" rows="2" maxlength="2000" />
                </Field>
            </template>

            <div class="mt-2 flex justify-end gap-2">
                <button v-if="holding && removable" type="button" class="fin-btn fin-btn-danger mr-auto" @click="emit('remove')"><IconTrash :size="16" class="hidden sm:block" /> Remove</button>
                <button type="button" class="fin-btn fin-btn-quiet" @click="dialog?.close()">Cancel</button>
                <button type="submit" class="fin-btn fin-btn-primary" :disabled="form.processing">{{ holding ? 'Save changes' : 'Add to fleet' }}</button>
            </div>
        </form>
    </FinDialog>
</template>
