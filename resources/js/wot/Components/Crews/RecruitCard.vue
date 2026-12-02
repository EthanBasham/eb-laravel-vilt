<script setup>
import { computed } from 'vue';
import { IconWorld } from '@tabler/icons-vue';
import TankerIcon from './TankerIcon.vue';
import NationFlag from '../NationFlag.vue';

/**
 * One recruit, for reading rather than editing — the table is where the roster
 * is kept up to date, as it is for the Battle Pass crew.
 *
 * Most recruits have no name, so an unnamed one is titled by whether it is a
 * zero-skill recruit; the skill count sits in the corner where a Battle Pass
 * card shows its season.
 */
const props = defineProps({
    recruit: { type: Object, required: true },
    roles: { type: Object, required: true },
    types: { type: Object, required: true },
    genders: { type: Object, required: true },
});

const isZeroSkill = computed(() => props.recruit.zero_skills > 0);

const title = computed(() => props.recruit.name || (isZeroSkill.value ? 'Zero-skill recruit' : 'Recruit'));

// How many zero-skills, as the crew editor counts them.
const zeroSkillsLabel = computed(() => `${props.recruit.zero_skills} zero-skill${props.recruit.zero_skills === 1 ? '' : 's'}`);

// Normal is what most recruits are, so only the others are badged.
const typeLabel = computed(() => (props.recruit.type === 'normal' ? null : props.types[props.recruit.type] ?? props.recruit.type));

const roleName = computed(() => props.roles[props.recruit.crew_role]?.name ?? 'Any role');

const genderName = computed(() => props.genders[props.recruit.gender]?.name ?? 'Recruit');

const skillsLabel = computed(() => `${props.recruit.skills} ${props.recruit.skills === 1 ? 'skill' : 'skills'}`);
</script>

<template>
    <li class="relative flex items-center gap-3 border border-wot-border bg-wot-panel p-3">
        <TankerIcon
            :gender="recruit.gender ?? 'male'"
            class="shrink-0"
            :class="recruit.gender === 'female' ? 'text-wot-pink' : 'text-wot-blue-light'"
            role="img"
            :aria-label="genderName"
        />

        <div class="min-w-0 flex-1">
            <!-- pr-8 keeps a long name out from under the skill count. -->
            <p class="flex items-center gap-2 pr-8 text-sm font-bold text-wot-heading">
                <NationFlag v-if="recruit.nation" :nation="recruit.nation" />
                <IconWorld
                    v-else
                    :size="16"
                    stroke-width="1.75"
                    class="shrink-0 text-wot-dim"
                    role="img"
                    aria-label="No nation"
                />
                <span class="min-w-0 truncate" :class="recruit.name ? '' : 'font-normal text-wot-text'">{{ title }}</span>
            </p>

            <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-wot-dim">
                <span>
                    <template v-if="isZeroSkill">{{ zeroSkillsLabel }} · </template>{{ roleName }}
                </span>

                <span
                    v-if="typeLabel"
                    class="border border-wot-gold px-1 text-[10px] font-bold uppercase tracking-wider text-wot-gold"
                >
                    {{ typeLabel }}
                </span>
            </p>
        </div>

        <span
            class="absolute right-2 top-1.5 text-[10px] font-bold tabular-nums tracking-wider text-wot-dim"
            :title="skillsLabel"
        >
            <span class="sr-only">{{ skillsLabel }}</span><span aria-hidden="true">{{ recruit.skills }}★</span>
        </span>
    </li>
</template>
