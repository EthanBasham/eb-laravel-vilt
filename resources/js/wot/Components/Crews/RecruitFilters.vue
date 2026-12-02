<script setup>
import { IconWorld } from '@tabler/icons-vue';
import FilterChipRow from '../FilterChipRow.vue';
import NationFlag from '../NationFlag.vue';

/**
 * The filter bar over the recruit cards: zero-skills, skills, role, type,
 * nation and gender.
 *
 * Every row is `picked`, for the reason BattlePassFilters gives: the roster is
 * a list you look someone up in, so nothing lit shows everyone and lighting a
 * chip is what narrows. Holds no state — the roster owns the filters.
 */
defineProps({
    // { zero_skills, skills, roles, types, nations, genders } — what is lit
    // in each row.
    filters: { type: Object, required: true },
    // What each row offers: every value, whether or not a recruit holds it.
    // Roles and nations end in NONE, for any role and no nation.
    skills: { type: Array, required: true },
    roles: { type: Array, required: true },
    nations: { type: Array, required: true },
    roleDefs: { type: Object, required: true },
    types: { type: Object, required: true },
    genders: { type: Object, required: true },
    // The value standing in for "any role" and "no nation" in those rows.
    none: { type: String, required: true },
    shown: { type: Number, required: true },
    total: { type: Number, required: true },
});

defineEmits(['toggle', 'clear']);
</script>

<template>
    <div class="relative mb-3 space-y-2 border border-wot-border bg-wot-panel p-3">
        <p class="absolute right-3 top-3 text-xs tabular-nums text-wot-dim" aria-live="polite">
            {{ shown }} of {{ total }} recruits
        </p>

        <FilterChipRow
            label="Zero-skills"
            mode="picked"
            label-width="w-20"
            :items="[0, 1, 2]"
            :selected="filters.zero_skills"
            :item-label="(count) => `${count} zero-skill${count === 1 ? '' : 's'}`"
            titled
            @toggle="$emit('toggle', 'zero_skills', $event)"
            @clear="$emit('clear', 'zero_skills')"
        >
            <template #default="{ item }">{{ item }}</template>
        </FilterChipRow>

        <FilterChipRow
            label="Skills"
            mode="picked"
            label-width="w-20"
            :items="skills"
            :selected="filters.skills"
            :item-label="(count) => `${count} ${count === 1 ? 'skill' : 'skills'}`"
            titled
            @toggle="$emit('toggle', 'skills', $event)"
            @clear="$emit('clear', 'skills')"
        >
            <template #default="{ item }">{{ item }}</template>
        </FilterChipRow>

        <FilterChipRow
            label="Role"
            mode="picked"
            label-width="w-20"
            :items="roles"
            :selected="filters.roles"
            :item-label="(role) => (role === none ? 'Any role' : roleDefs[role]?.name)"
            titled
            @toggle="$emit('toggle', 'roles', $event)"
            @clear="$emit('clear', 'roles')"
        >
            <template #default="{ item }">{{ item === none ? 'Any' : roleDefs[item]?.letter }}</template>
        </FilterChipRow>

        <FilterChipRow
            label="Type"
            mode="picked"
            label-width="w-20"
            :items="Object.keys(types)"
            :selected="filters.types"
            @toggle="$emit('toggle', 'types', $event)"
            @clear="$emit('clear', 'types')"
        >
            <template #default="{ item }">{{ types[item] }}</template>
        </FilterChipRow>

        <FilterChipRow
            label="Nation"
            mode="picked"
            label-width="w-20"
            variant="flag"
            :items="nations"
            :selected="filters.nations"
            :item-label="(nation) => (nation === none ? 'No nation' : null)"
            titled
            @toggle="$emit('toggle', 'nations', $event)"
            @clear="$emit('clear', 'nations')"
        >
            <template #default="{ item }">
                <IconWorld
                    v-if="item === none"
                    :size="13"
                    stroke-width="1.75"
                    class="mx-1 inline-block text-wot-text"
                />
                <NationFlag v-else :nation="item" />
            </template>
        </FilterChipRow>

        <FilterChipRow
            label="Gender"
            mode="picked"
            label-width="w-20"
            :items="Object.keys(genders)"
            :selected="filters.genders"
            @toggle="$emit('toggle', 'genders', $event)"
            @clear="$emit('clear', 'genders')"
        >
            <template #default="{ item }">{{ genders[item].name }}</template>
        </FilterChipRow>
    </div>
</template>
