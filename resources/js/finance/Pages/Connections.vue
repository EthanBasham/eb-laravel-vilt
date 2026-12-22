<script setup>
import { router, useForm, useHttp } from '@inertiajs/vue3';
import { IconBuildingBank, IconLink, IconPlugConnected, IconRefresh, IconTrash } from '@tabler/icons-vue';
import { computed, onMounted, ref, watch } from 'vue';
import Card from '../Components/Card.vue';
import FinShell from '../Components/FinShell.vue';
import { asDate, moneyExact } from '../lib/format';

/**
 * Banks connected through Plaid, and which of the fleet's accounts each of
 * their accounts stands for. Their balances fill in the quick balance update
 * on Month at a Glance, where they are saved like any other; nothing here
 * changes a balance.
 *
 * Plaid's Link — its own window, where the user signs in to the bank — is a
 * script of Plaid's, loaded only when it is first opened. It needs a link
 * token, fetched then too. Link hands back a public token, which the server
 * trades for the bank's lasting access token; that never comes to the page.
 *
 * A bank that signs in on its own site may send the browser back here, with
 * an oauth_state_id in the address, rather than to the window Link opened.
 * Link then has to be opened again with the token it started with, so that
 * is kept in this browser while Link is open.
 */
const props = defineProps({
    is_configured: Boolean,
    // sandbox or production.
    environment: String,
    // False where the banks are shared from the main site: they can be read
    // and forgotten here, not connected or signed in to.
    manages_connections: Boolean,
    // Each bank, with its accounts, the holding each is matched to and those
    // it could be (ranked_holding_ids, best first).
    items: Array,
    // The holdings an account can stand for.
    holdings: Array,
});

const PLAID_SCRIPT = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js';
const LINK_KEY = 'finance.plaid-link';

const tokens = useHttp({});
const linkError = ref(null);
const opening = ref(false);

const loadPlaid = () => (window.Plaid ? Promise.resolve(window.Plaid) : new Promise((resolve, reject) => {
    const script = document.createElement('script');

    script.src = PLAID_SCRIPT;
    script.onload = () => resolve(window.Plaid);
    script.onerror = () => reject(new Error('Plaid could not be loaded.'));
    document.head.appendChild(script);
}));

// What Link was opened with. Storage can be off; only coming back from a bank's own site needs it.
const rememberLink = (link) => {
    try {
        window.localStorage.setItem(LINK_KEY, JSON.stringify(link));
    } catch { /* As above. */ }
};
const forgetLink = () => {
    try {
        window.localStorage.removeItem(LINK_KEY);
    } catch { /* As above. */ }
};
const rememberedLink = () => {
    try {
        return JSON.parse(window.localStorage.getItem(LINK_KEY));
    } catch {
        return null;
    }
};

/**
 * Shows Link for a token, and on the way back from a bank's own site, with
 * the address it came back to.
 */
const showLink = (Plaid, { token, item_id }, receivedRedirectUri = null) => {
    Plaid.create({
        token,
        ...(receivedRedirectUri ? { receivedRedirectUri } : {}),
        onSuccess: (publicToken) => {
            forgetLink();

            if (item_id) {
                router.post(`/finance/connections/${item_id}/refresh`, {}, { preserveScroll: true });
            } else {
                router.post('/finance/connections', { public_token: publicToken });
            }
        },
        onExit: (error) => {
            forgetLink();

            if (error) linkError.value = error.display_message || error.error_message || 'The bank was not connected.';
        },
    }).open();
};

/**
 * Opens Link: to connect a new bank, or given one already connected, to sign
 * in to it again (after which it is refreshed).
 */
const openLink = async (item = null) => {
    linkError.value = null;
    opening.value = true;

    try {
        const [Plaid, response] = await Promise.all([
            loadPlaid(),
            tokens.post(item ? `/finance/connections/${item.id}/link-token` : '/finance/connections/link-token'),
        ]);

        const link = { token: response.link_token, item_id: item?.id ?? null };

        rememberLink(link);
        showLink(Plaid, link);
    } catch (error) {
        linkError.value = error?.response?.data?.message ?? error?.message ?? 'Plaid could not be opened.';
    } finally {
        opening.value = false;
    }
};

/**
 * Carries on where Link left off when a bank's own site sent the user back.
 * The address is cleaned first, so a reload doesn't try it a second time.
 */
onMounted(async () => {
    const returnedTo = window.location.href;

    if (!props.manages_connections || !new URL(returnedTo).searchParams.has('oauth_state_id')) return;

    const link = rememberedLink();

    router.replace({ url: '/finance/connections', preserveState: true, preserveScroll: true });

    if (!link?.token) {
        linkError.value = 'The bank sent you back, but the sign-in was started in another browser or has ended. Try again.';

        return;
    }

    opening.value = true;

    try {
        showLink(await loadPlaid(), link, returnedTo);
    } catch (error) {
        linkError.value = error?.message ?? 'Plaid could not be opened.';
    } finally {
        opening.value = false;
    }
});

const refresh = (item) => router.post(`/finance/connections/${item.id}/refresh`, {}, { preserveScroll: true });

const disconnect = (item) => {
    const question = props.manages_connections
        ? `Disconnect ${item.institution_name}? Its accounts stop filling in your balances. Your own accounts and their history stay.`
        : `Forget ${item.institution_name} here? It stays connected on the main site. Its matches and transactions here go.`;

    if (window.confirm(question)) {
        router.delete(`/finance/connections/${item.id}`, { preserveScroll: true });
    }
};

/*
 * Every account's match in one form, starting from the suggestion where there
 * is none. Rebuilt whenever the banks change — one connected, refreshed or
 * disconnected comes back as the same page with new props, and the form
 * would otherwise go on sending accounts that are gone — keeping what was
 * picked for any account still there.
 */
const rowsFor = (items, picked = {}) => {
    const rows = items.flatMap((item) => item.accounts.map((account) => ({
        id: account.id,
        holding_id: account.id in picked ? picked[account.id] : account.holding_id,
        suggested: account.id in picked ? null : account.suggested_holding_id,
    })));
    const taken = new Set(rows.map((row) => row.holding_id));

    // A suggestion gives way to a holding already picked for another account.
    return rows.map(({ id, holding_id, suggested }) => ({ id, holding_id: holding_id ?? (taken.has(suggested) ? null : suggested) }));
};
const matches = useForm({ accounts: rowsFor(props.items) });

watch(() => props.items, (items) => {
    const picked = matches.isDirty ? Object.fromEntries(matches.accounts.map((row) => [row.id, row.holding_id])) : {};

    matches.defaults({ accounts: rowsFor(items) });
    matches.accounts = rowsFor(items, picked);
    matches.clearErrors();
});

const matchOf = (account) => matches.accounts.find((row) => row.id === account.id) ?? { holding_id: null };

/*
 * A holding stands for one account only, so one picked for an account can't
 * be picked for another. Goes by what is picked on the page, saved or not:
 * setting an account to Not tracked frees its holding straight away.
 */
const accountLabels = computed(() => Object.fromEntries(props.items.flatMap((item) => item.accounts.map((account) => [account.id, `${item.institution_name} ${account.label}`]))));
const takenBy = computed(() => Object.fromEntries(matches.accounts.filter((row) => row.holding_id !== null).map((row) => [row.holding_id, row.id])));
const isTaken = (holding, account) => holding.id in takenBy.value && takenBy.value[holding.id] !== account.id;
const choiceLabel = (holding, account) => `${holding.name} · ${holding.type_label}${isTaken(holding, account) ? ` (linked to ${accountLabels.value[takenBy.value[holding.id]]})` : ''}`;

// The likeliest holdings still free, best first. The full lists below repeat them.
const RECOMMENDED = 5;
const holdingsById = computed(() => Object.fromEntries(props.holdings.map((holding) => [holding.id, holding])));
const recommendedFor = (account) => account.ranked_holding_ids.map((id) => holdingsById.value[id]).filter((holding) => !isTaken(holding, account)).slice(0, RECOMMENDED);

const unsavedSuggestions = computed(() => props.items.flatMap((item) => item.accounts).filter((account) => account.holding_id === null && account.suggested_holding_id !== null && matchOf(account)?.holding_id === account.suggested_holding_id).length);
const saveMatches = () => matches.put('/finance/connections/matches', { preserveScroll: true });
const matchErrors = computed(() => [...new Set(Object.values(matches.errors))]);

const assets = computed(() => props.holdings.filter((holding) => holding.side === 'asset'));
const liabilities = computed(() => props.holdings.filter((holding) => holding.side === 'liability'));

const statusOf = (item) => ({
    ok: { label: 'Connected', class: 'bg-fin-green-50 text-fin-green-600' },
    login_required: { label: 'Sign in again', class: 'bg-fin-gold-100 text-fin-gold-600' },
    error: { label: 'Error', class: 'bg-fin-red-100 text-fin-red-600' },
}[item.status]);

const kindOf = (account) => [account.subtype ?? account.type].filter(Boolean).join(' ').replace(/^\w/, (letter) => letter.toUpperCase());
const timeOf = (iso) => (iso ? `${asDate(iso.slice(0, 10), { month: 'short', day: 'numeric' })}, ${new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })}` : '—');
</script>

<template>
    <FinShell title="Bank connections" subtitle="Banks connected through Plaid fill in your quick balance update">
        <template #actions>
            <button v-if="manages_connections" type="button" class="fin-btn fin-btn-primary" :disabled="!is_configured || opening" @click="openLink()"><IconPlugConnected :size="16" /> Connect a bank</button>
        </template>

        <div class="flex flex-col gap-5">
            <p v-if="!is_configured" class="rounded-2xl border border-fin-gold-300 bg-fin-gold-100 px-5 py-4 text-sm text-fin-charcoal">
                Plaid isn't set up here: set PLAID_CLIENT_ID and PLAID_SECRET in .env.
            </p>
            <p v-else-if="environment === 'sandbox'" class="rounded-2xl border border-fin-grey-200 bg-fin-cream-50 px-5 py-3 text-sm text-fin-grey-600">
                Sandbox: banks are Plaid's test ones. Sign in with <span class="font-mono">user_good</span> and <span class="font-mono">pass_good</span>.
            </p>
            <p v-if="is_configured && !manages_connections" class="rounded-2xl border border-fin-grey-200 bg-fin-cream-50 px-5 py-3 text-sm text-fin-grey-600">
                Banks here are shared from the main site. Connect and reconnect them there, then bring them over with <span class="font-mono">finance:plaid-import</span>.
            </p>
            <p v-if="linkError" class="rounded-2xl bg-fin-red-100 px-5 py-3 text-sm text-fin-red-600">{{ linkError }}</p>

            <div v-if="!items.length" class="rounded-2xl border border-fin-grey-200 bg-fin-white px-5 py-8 text-center text-sm text-fin-grey-500">
                <IconBuildingBank :size="28" class="mx-auto mb-2 text-fin-grey-400" />
                <template v-if="manages_connections">No banks connected yet. Connect one, then match its accounts to yours; their balances will be ready to check in each quick balance update.</template>
                <template v-else>No banks imported yet.</template>
            </div>

            <form v-else class="flex flex-col gap-5" @submit.prevent="saveMatches">
                <ul v-if="matchErrors.length" class="rounded-xl bg-fin-red-100 px-4 py-3 text-sm text-fin-red-600">
                    <li v-for="message in matchErrors" :key="message">{{ message }}</li>
                </ul>

                <Card v-for="item in items" :key="item.id" :title="item.institution_name" :subtitle="`Refreshed ${timeOf(item.refreshed_at)}`" flush>
                    <template #actions>
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-medium" :class="statusOf(item).class" :title="item.error_code ?? ''">{{ statusOf(item).label }}</span>
                        <button v-if="item.needs_login && manages_connections" type="button" class="fin-btn fin-btn-primary" :disabled="opening" @click="openLink(item)"><IconLink :size="16" /> Reconnect</button>
                        <button v-else type="button" class="fin-icon-btn" :aria-label="`Refresh ${item.institution_name}`" title="Refresh" @click="refresh(item)"><IconRefresh :size="16" /></button>
                        <button type="button" class="fin-icon-btn" :aria-label="`${manages_connections ? 'Disconnect' : 'Forget'} ${item.institution_name}`" :title="manages_connections ? 'Disconnect' : 'Forget here'" @click="disconnect(item)"><IconTrash :size="16" /></button>
                    </template>

                    <div class="overflow-x-auto">
                        <!-- Fixed widths, so the columns line up from one bank's table to the next. -->
                        <table class="w-full min-w-[44rem] table-fixed text-sm">
                            <colgroup>
                                <col class="w-[34%]">
                                <col class="w-[14%]">
                                <col class="w-[16%]">
                                <col class="w-[36%]">
                            </colgroup>
                            <thead>
                                <tr class="border-y border-fin-grey-200 bg-fin-cream-50 text-left text-xs text-fin-grey-500">
                                    <th class="px-5 py-2 font-medium">Account</th>
                                    <th class="px-3 py-2 text-right font-medium">Balance</th>
                                    <th class="px-3 py-2 font-medium">As of</th>
                                    <th class="px-5 py-2 font-medium">Stands for</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="account in item.accounts" :key="account.id" class="border-b border-fin-grey-100 last:border-0">
                                    <td class="px-5 py-2.5">
                                        <span class="font-medium text-fin-black">{{ account.label }}</span>
                                        <span class="block text-xs text-fin-grey-500">{{ kindOf(account) }}<template v-if="account.official_name"> · {{ account.official_name }}</template></span>
                                    </td>
                                    <td class="px-3 py-2.5 text-right tabular-nums text-fin-charcoal">{{ account.current_balance === null ? '—' : moneyExact(account.current_balance) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2.5 text-xs text-fin-grey-500">{{ timeOf(account.balance_at) }}</td>
                                    <td class="px-5 py-2.5">
                                        <div class="fin-field">
                                            <select v-model="matchOf(account).holding_id" :aria-label="`What ${account.label} stands for`">
                                                <option :value="null">Not tracked</option>
                                                <optgroup v-if="recommendedFor(account).length" label="Recommended">
                                                    <option v-for="holding in recommendedFor(account)" :key="holding.id" :value="holding.id">{{ choiceLabel(holding, account) }}</option>
                                                </optgroup>
                                                <optgroup label="Assets">
                                                    <option v-for="holding in assets" :key="holding.id" :value="holding.id" :disabled="isTaken(holding, account)">{{ choiceLabel(holding, account) }}</option>
                                                </optgroup>
                                                <optgroup label="Liabilities">
                                                    <option v-for="holding in liabilities" :key="holding.id" :value="holding.id" :disabled="isTaken(holding, account)">{{ choiceLabel(holding, account) }}</option>
                                                </optgroup>
                                            </select>
                                        </div>
                                        <span v-if="account.holding_id === null && account.suggested_holding_id !== null && matchOf(account).holding_id === account.suggested_holding_id" class="mt-1 block text-xs text-fin-gold-600">Suggested: not saved yet</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </Card>

                <div class="flex items-center justify-end gap-3">
                    <span v-if="unsavedSuggestions" class="text-sm text-fin-grey-600">{{ unsavedSuggestions }} suggested {{ unsavedSuggestions === 1 ? 'match' : 'matches' }} to check</span>
                    <button type="submit" class="fin-btn fin-btn-primary" :disabled="matches.processing">Save matches</button>
                </div>
            </form>
        </div>
    </FinShell>
</template>
