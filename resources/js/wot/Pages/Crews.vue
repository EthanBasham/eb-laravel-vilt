<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { IconCheck, IconPencil } from '@tabler/icons-vue';
import AppShell from '../Components/AppShell.vue';
import PageHeader from '../Components/PageHeader.vue';
import StatTile from '../Components/StatTile.vue';
import ViewTabs from '../Components/ViewTabs.vue';
import BattlePassTab from '../Components/Crews/BattlePassTab.vue';
import BooksTable from '../Components/Crews/BooksTable.vue';
import CrewBoard from '../Components/Crews/CrewBoard.vue';
import GuideTab from '../Components/Crews/GuideTab.vue';
import RecruitsTab from '../Components/Crews/RecruitsTab.vue';
import { n } from '../lib/format';

defineProps({
    crews: { type: Object, required: true },
    recruits: { type: Array, default: () => [] },
    recruit_groups: { type: Array, default: () => [] },
    books: { type: Object, required: true },
    battle_pass: { type: Array, default: () => [] },
    // The Guide tab: the guides kept, the catalogue of perks, and which of
    // them each role can train.
    guides: { type: Array, default: () => [] },
    perks: { type: Object, default: () => ({}) },
    role_perks: { type: Object, default: () => ({}) },
    settings: { type: Object, required: true },
    xp_progression: { type: Array, default: () => [] },
    roles: { type: Object, default: () => ({}) },
    statuses: { type: Object, default: () => ({}) },
    genders: { type: Object, default: () => ({}) },
    recruit_types: { type: Object, default: () => ({}) },
    // Deferred: a thousand vehicles that only the Battle Pass tab needs.
    vehicles: { type: Array, default: null },
});

const views = [
    { key: 'crews', label: 'Crews' },
    { key: 'books', label: 'Books' },
    { key: 'recruits', label: 'Recruits' },
    { key: 'battle-pass', label: 'Battle Pass' },
    { key: 'guide', label: 'Guide' },
];
const view = ref('crews');

// The two rosters, Recruits and Battle Pass, open as cards to read; these swap
// them for the table each is kept up to date in. Held here because the button
// sits beside the tabs, and one per roster so leaving one in Edit does not open
// the other in it.
const editing = ref({ recruits: false, 'battle-pass': false });

const isRosterView = computed(() => view.value in editing.value);
</script>

<template>
    <Head title="Crews" />

    <AppShell>
        <PageHeader title="Crews" />

        <dl class="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <StatTile dense label="Crews recorded" :value="n(crews.totals.crews)" />
            <StatTile dense tone="good" label="All zero-skill" :value="n(crews.totals.zero_skill_crews)" />
            <StatTile dense tone="gold" label="Maxed crews" :value="n(crews.totals.max_crews)" />
            <StatTile dense label="Recruits" :value="n(recruits.length)" />
        </dl>

        <ViewTabs v-model="view" :views="views" label="Crew views">
            <template v-if="isRosterView" #aside>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 border px-3 py-1.5 text-xs font-bold uppercase tracking-wider transition-colors"
                    :class="editing[view]
                        ? 'border-wot-gold text-wot-gold'
                        : 'border-wot-border text-wot-dim hover:text-wot-text'"
                    :aria-pressed="editing[view]"
                    @click="editing[view] = !editing[view]"
                >
                    <component :is="editing[view] ? IconCheck : IconPencil" :size="14" stroke-width="2.25" />
                    {{ editing[view] ? 'Done' : 'Edit' }}
                </button>
            </template>
        </ViewTabs>

        <CrewBoard
            v-if="view === 'crews'"
            :crews="crews"
            :settings="settings"
            :xp-progression="xp_progression"
        />

        <section v-else-if="view === 'books'" class="mt-4" aria-labelledby="books-heading">
            <h2 id="books-heading" class="sr-only">Books</h2>

            <BooksTable :books="books" />
        </section>

        <RecruitsTab
            v-else-if="view === 'recruits'"
            :recruits="recruits"
            :groups="recruit_groups"
            :editing="editing.recruits"
            :roles="roles"
            :types="recruit_types"
            :genders="genders"
        />

        <BattlePassTab
            v-else-if="view === 'battle-pass'"
            :crews="battle_pass"
            :editing="editing['battle-pass']"
            :roles="roles"
            :statuses="statuses"
            :genders="genders"
            :vehicles="vehicles"
        />

        <GuideTab
            v-else
            :guides="guides"
            :roles="roles"
            :perks="perks"
            :role-perks="role_perks"
        />
    </AppShell>
</template>
