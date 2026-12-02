<script setup>
import { router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { IconPlus } from '@tabler/icons-vue';
import RecruitCard from './RecruitCard.vue';
import RecruitFilters from './RecruitFilters.vue';
import RecruitGroupSection from './RecruitGroupSection.vue';
import RecruitRow from './RecruitRow.vue';
import EmptyState from '../EmptyState.vue';
import { useNations } from '../../composables/useNations';

/**
 * The recruits roster: who is waiting in the barracks, and how they are trained.
 *
 * Built after BattlePassTab: cards for reading, and `editing` swaps them for
 * the table the roster is kept up to date in, a field at a time as each control
 * is left. No status, season or tank — a recruit is not anywhere yet.
 *
 * Once any group exists, the cards are laid out a section per group with the
 * ungrouped ones last, and a card is dragged from one section to another to
 * move it. The table's Group column does the same from the keyboard or a touch
 * screen, where native drag and drop does nothing.
 */
const props = defineProps({
    recruits: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    roles: { type: Object, default: () => ({}) },
    types: { type: Object, default: () => ({}) },
    genders: { type: Object, default: () => ({}) },
    // Owned by the page, whose button for it sits beside the tabs.
    editing: { type: Boolean, default: false },
});

const page = usePage();

// Groups ride along with every write: deleting one ungroups its recruits, and
// moving a recruit changes a group's count.
const RECRUITS_ONLY = { preserveScroll: true, only: ['recruits', 'recruit_groups'] };

const blank = () => ({ wot_recruit_group_id: null, name: '', nation: '', gender: 'male', zero_skills: 0, skills: 1, crew_role: '', type: 'normal' });
const adding = reactive(blank());

// A name is optional, so the + adds whatever the draft holds.
const addRecruit = () => {
    router.post('/wot/crews/recruits', {
        ...adding,
        name: adding.name?.trim() || null,
        nation: adding.nation || null,
        crew_role: adding.crew_role || null,
    }, {
        ...RECRUITS_ONLY,
        onSuccess: () => Object.assign(adding, blank()),
    });
};

const saveRecruit = (recruit, payload, options = {}) => router.patch(`/wot/crews/recruits/${recruit.id}`, payload, { ...RECRUITS_ONLY, ...options });

const removeRecruit = (recruit) => router.delete(`/wot/crews/recruits/${recruit.id}`, RECRUITS_ONLY);

// Groups

const newGroupName = ref('');

const addGroup = () => {
    const name = newGroupName.value.trim();

    if (!name) {
        return;
    }

    router.post('/wot/crews/recruit-groups', { name }, {
        ...RECRUITS_ONLY,
        onSuccess: () => (newGroupName.value = ''),
    });
};

const renameGroup = (group, name) => router.patch(`/wot/crews/recruit-groups/${group.id}`, { name }, RECRUITS_ONLY);

const removeGroup = (group) => router.delete(`/wot/crews/recruit-groups/${group.id}`, RECRUITS_ONLY);

/*
 * Where a dropped card has been moved to, ahead of the server's answer, so it
 * lands in its new section the moment it is let go rather than a round trip
 * later. Cleared whenever fresh recruits arrive, which carry the real answer.
 */
const movedTo = reactive(new Map());

watch(() => props.recruits, () => movedTo.clear());

const groupOf = (recruit) => (movedTo.has(recruit.id) ? movedTo.get(recruit.id) : recruit.wot_recruit_group_id);

const dragging = ref(null);

const dropInto = (groupId) => {
    const recruit = dragging.value;

    dragging.value = null;

    if (!recruit || groupOf(recruit) === groupId) {
        return;
    }

    movedTo.set(recruit.id, groupId);

    saveRecruit(recruit, { wot_recruit_group_id: groupId }, { onError: () => movedTo.delete(recruit.id) });
};

/*
 * The card view's filters, as on the Battle Pass tab. NONE stands in for a
 * recruit for any role or of no nation, so either can be narrowed to like any
 * other value.
 */
const NONE = 'none';

const filters = reactive({ zero_skills: [], skills: [], roles: [], types: [], nations: [], genders: [] });

const toggleFilter = (row, value) => {
    const lit = filters[row];

    filters[row] = lit.includes(value) ? lit.filter((item) => item !== value) : [...lit, value];
};

const clearFilter = (row) => (filters[row] = []);

const { nationsOf } = useNations();

// Every value a recruit can hold, whether or not anyone on the roster holds it
// yet: the chips stay put rather than appearing and vanishing as the roster
// changes. Nations the config does not know are still appended from the roster.
const filterSkills = [0, 1, 2, 3, 4, 5, 6];

const filterRoles = computed(() => [...Object.keys(props.roles), NONE]);

const filterNations = computed(() => [
    ...new Set([
        ...Object.keys(page.props.nations ?? {}),
        ...nationsOf(props.recruits.filter((recruit) => recruit.nation), { includeUnknown: true }),
    ]),
    NONE,
]);

const passes = (lit, value) => lit.length === 0 || lit.includes(value ?? NONE);

const shownRecruits = computed(() => props.recruits.filter((recruit) => passes(filters.zero_skills, recruit.zero_skills)
    && passes(filters.skills, recruit.skills)
    && passes(filters.roles, recruit.crew_role || null)
    && passes(filters.types, recruit.type)
    && passes(filters.nations, recruit.nation || null)
    && passes(filters.genders, recruit.gender)));

/** A section per group, then the ungrouped: what passes the filters, and how many in all. */
const sections = computed(() => [...props.groups, null].map((group) => {
    const id = group?.id ?? null;

    return {
        key: id ?? 'ungrouped',
        group,
        id,
        recruits: shownRecruits.value.filter((recruit) => groupOf(recruit) === id),
        total: props.recruits.filter((recruit) => groupOf(recruit) === id).length,
    };
}));

const columns = ['Name', 'Nation', 'Gender', 'Zero-skills', 'Skills', 'Role', 'Type', 'Group'];
</script>

<template>
    <section class="mt-4" aria-labelledby="recruits-heading">
        <h2 id="recruits-heading" class="sr-only">Recruits</h2>

        <!-- The add row's form, declared outside the table and joined to its
             controls by id, as on the Battle Pass tab: a <form> cannot wrap a
             <tr>. -->
        <form v-if="editing" id="add-recruit" @submit.prevent="addRecruit"></form>

        <template v-if="!editing">
            <!-- A real form, so Enter adds the group. -->
            <form class="mb-3 flex items-center gap-2" @submit.prevent="addGroup">
                <input
                    v-model="newGroupName"
                    type="text"
                    maxlength="100"
                    required
                    placeholder="New group"
                    class="w-56 border border-wot-border bg-wot-sunken px-2 py-1 text-sm focus:border-wot-gold"
                    aria-label="Name of the new group"
                >
                <button
                    type="submit"
                    class="inline-flex items-center gap-1.5 border border-wot-gold px-2.5 py-1 text-xs font-bold uppercase tracking-wider text-wot-gold transition-colors hover:bg-wot-gold hover:text-wot-abyss"
                >
                    <IconPlus :size="14" stroke-width="2.25" />
                    Add group
                </button>
                <p v-if="groups.length" class="text-xs text-wot-dim">Drag a recruit onto a group to move it there.</p>
            </form>

            <template v-if="recruits.length">
                <RecruitFilters
                    :filters="filters"
                    :skills="filterSkills"
                    :roles="filterRoles"
                    :nations="filterNations"
                    :role-defs="roles"
                    :types="types"
                    :genders="genders"
                    :none="NONE"
                    :shown="shownRecruits.length"
                    :total="recruits.length"
                    @toggle="toggleFilter"
                    @clear="clearFilter"
                />

                <div v-if="groups.length" class="space-y-3">
                    <RecruitGroupSection
                        v-for="section in sections"
                        :key="section.key"
                        :group="section.group"
                        :recruits="section.recruits"
                        :total="section.total"
                        :roles="roles"
                        :types="types"
                        :genders="genders"
                        :dragging-id="dragging?.id ?? null"
                        @rename="renameGroup(section.group, $event)"
                        @remove="removeGroup(section.group)"
                        @drop="dropInto(section.id)"
                        @drag-start="dragging = $event"
                        @drag-end="dragging = null"
                    />
                </div>

                <ul v-else-if="shownRecruits.length" role="list" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    <RecruitCard
                        v-for="recruit in shownRecruits"
                        :key="recruit.id"
                        :recruit="recruit"
                        :roles="roles"
                        :types="types"
                        :genders="genders"
                    />
                </ul>

                <EmptyState v-else>No recruits match those filters.</EmptyState>
            </template>

            <EmptyState v-else>No recruits recorded yet. Choose Edit to add one.</EmptyState>
        </template>

        <div v-else class="overflow-x-auto border border-wot-border bg-wot-panel">
            <!-- Borders per section rather than divide-y on the table, for the
                 reason BattlePassTab gives: a collapsed edge picks solid over
                 dashed. -->
            <table class="min-w-full text-sm">
                <thead class="border-b border-wot-border bg-wot-sunken">
                    <tr>
                        <th
                            v-for="(column, index) in columns"
                            :key="column"
                            scope="col"
                            class="py-3 text-xs font-bold uppercase tracking-wider text-wot-dim"
                            :class="[index === 0 ? 'px-4' : 'px-3', 'text-left']"
                        >
                            {{ column }}
                        </th>
                        <th scope="col" class="px-3 py-3 text-right text-xs font-bold uppercase tracking-wider text-wot-dim">
                            <span class="sr-only">Actions</span>
                        </th>
                    </tr>
                </thead>

                <!-- The add row heads the roster, each field in the column it
                     will land in. The dashed rule marks it as not yet written. -->
                <tbody class="border-b border-dashed border-wot-border">
                    <RecruitRow
                        draft
                        form-id="add-recruit"
                        :recruit="adding"
                        :roles="roles"
                        :types="types"
                        :genders="genders"
                        :nations="page.props.nations"
                        :groups="groups"
                        @save="Object.assign(adding, $event)"
                    />
                </tbody>

                <tbody class="divide-y divide-wot-border-soft">
                    <RecruitRow
                        v-for="recruit in recruits"
                        :key="recruit.id"
                        :recruit="recruit"
                        :roles="roles"
                        :types="types"
                        :genders="genders"
                        :nations="page.props.nations"
                        :groups="groups"
                        @save="saveRecruit(recruit, $event)"
                        @remove="removeRecruit(recruit)"
                    />

                    <tr v-if="!recruits.length">
                        <td :colspan="columns.length + 1" class="px-4 py-8 text-center text-sm text-wot-dim">
                            No recruits recorded yet. Add one above.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
