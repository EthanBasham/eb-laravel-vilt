<script setup>
import { computed } from 'vue';
import { IconPlus, IconTrash } from '@tabler/icons-vue';
import GenderToggle from './GenderToggle.vue';

/**
 * One recruit on the roster — and, in `draft`, the row above it where a new one
 * is entered. Built the way BattlePassRow is: every control reports a change as
 * a patch of one field, and the parent decides whether that is a write to the
 * server or a change to the draft.
 */
const props = defineProps({
    // A saved recruit, or the draft being assembled.
    recruit: { type: Object, required: true },
    draft: { type: Boolean, default: false },
    roles: { type: Object, required: true },
    types: { type: Object, required: true },
    genders: { type: Object, required: true },
    nations: { type: Object, required: true },
    // The account's recruit groups, [{ id, name }].
    groups: { type: Array, default: () => [] },
    // The draft's submit button and name field join a <form> declared outside
    // the table, since a <form> cannot wrap a <tr>.
    formId: { type: String, default: null },
});

const emit = defineEmits(['save', 'remove']);

const emitSave = (payload) => emit('save', payload);

/** Who the row is about, for the labels every control needs one of. */
const who = computed(() => {
    if (props.draft) {
        return 'the new recruit';
    }

    return props.recruit.name || 'this recruit';
});

const skillCounts = [0, 1, 2, 3, 4, 5, 6];

// The crew editor's three values, so a recruit and a crew member are counted
// alike: none, or the one or two steps zeroed out on a zero-skill one.
const ZERO_SKILLS = [0, 1, 2];

const field = 'border border-wot-border bg-wot-sunken px-2 py-1 text-sm focus:border-wot-gold';
const select = 'border border-wot-border bg-wot-sunken px-2 py-1 text-sm';
const cell = computed(() => (props.draft ? 'py-3 align-top' : 'py-2'));
</script>

<template>
    <tr :class="draft ? '' : 'hover:bg-wot-sunken'">
        <td class="px-4" :class="cell">
            <!-- Optional: most recruits are anonymous. -->
            <input
                :value="recruit.name ?? ''"
                :form="formId"
                type="text"
                :placeholder="draft ? 'New recruit (optional name)' : '—'"
                class="w-44"
                :class="field"
                :aria-label="`Name of ${who}`"
                @change="emitSave({ name: $event.target.value.trim() || null })"
            >
        </td>

        <td class="px-3" :class="cell">
            <select
                :value="recruit.nation ?? ''"
                :class="select"
                :aria-label="`Nation of ${who}`"
                @change="emitSave({ nation: $event.target.value || null })"
            >
                <option value="">—</option>
                <option v-for="(label, slug) in nations" :key="slug" :value="slug">{{ label }}</option>
            </select>
        </td>

        <td class="px-3" :class="cell">
            <GenderToggle
                :genders="genders"
                :model-value="recruit.gender ?? ''"
                :group="`recruit-gender-${draft ? 'new' : recruit.id}`"
                :legend="`Gender of ${who}`"
                @update:model-value="emitSave({ gender: $event })"
            />
        </td>

        <td class="px-3" :class="cell">
            <!-- Radios under letter boxes, as in the crew editor and the gender
                 switch beside this. -->
            <fieldset class="flex gap-1">
                <legend class="sr-only">Zero-skills of {{ who }}</legend>

                <label
                    v-for="count in ZERO_SKILLS"
                    :key="count"
                    class="cursor-pointer border px-2.5 py-0.5 text-xs font-bold tabular-nums transition-colors focus-within:ring-1 focus-within:ring-wot-gold"
                    :class="recruit.zero_skills === count
                        ? 'border-wot-gold text-wot-gold'
                        : 'border-wot-border text-wot-dim hover:text-wot-text'"
                >
                    <input
                        type="radio"
                        class="sr-only"
                        :name="`recruit-zero-skills-${draft ? 'new' : recruit.id}`"
                        :value="count"
                        :checked="recruit.zero_skills === count"
                        @change="emitSave({ zero_skills: count })"
                    >
                    {{ count }}
                </label>
            </fieldset>
        </td>

        <td class="px-3" :class="cell">
            <select
                :value="recruit.skills"
                class="tabular-nums"
                :class="select"
                :aria-label="`Skills trained by ${who}`"
                @change="emitSave({ skills: Number($event.target.value) })"
            >
                <option v-for="count in skillCounts" :key="count" :value="count">{{ count }}</option>
            </select>
        </td>

        <td class="px-3" :class="cell">
            <select
                :value="recruit.crew_role ?? ''"
                :class="select"
                :aria-label="`Role of ${who}`"
                @change="emitSave({ crew_role: $event.target.value || null })"
            >
                <option value="">Any</option>
                <option v-for="(role, key) in roles" :key="key" :value="key">{{ role.name }}</option>
            </select>
        </td>

        <td class="px-3" :class="cell">
            <select
                :value="recruit.type"
                :class="select"
                :aria-label="`Type of ${who}`"
                @change="emitSave({ type: $event.target.value })"
            >
                <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
            </select>
        </td>

        <!-- The keyboard and touch-screen way to do what dragging a card does. -->
        <td class="px-3" :class="cell">
            <select
                :value="recruit.wot_recruit_group_id ?? ''"
                :class="select"
                :aria-label="`Group ${who} is in`"
                @change="emitSave({ wot_recruit_group_id: $event.target.value ? Number($event.target.value) : null })"
            >
                <option value="">—</option>
                <option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option>
            </select>
        </td>

        <td class="px-3 text-right" :class="cell">
            <button
                v-if="draft"
                type="submit"
                :form="formId"
                class="inline-flex items-center justify-center border border-wot-gold p-1 text-wot-gold transition-colors hover:bg-wot-gold hover:text-wot-abyss"
                title="Add recruit"
                aria-label="Add recruit"
            >
                <IconPlus :size="14" stroke-width="2.25" />
            </button>

            <button
                v-else
                type="button"
                class="inline-flex items-center justify-center border border-wot-border p-1 text-wot-dim transition-colors hover:border-wot-bad hover:text-wot-bad"
                :title="`Remove ${who}`"
                :aria-label="`Remove ${who}`"
                @click="$emit('remove')"
            >
                <IconTrash :size="14" stroke-width="2.25" />
            </button>
        </td>
    </tr>
</template>
