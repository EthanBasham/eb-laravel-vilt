<script setup>
import { ref } from 'vue';
import { IconTrash } from '@tabler/icons-vue';
import RecruitCard from './RecruitCard.vue';

/**
 * One group of recruit cards, and the drop target for moving recruits into it.
 *
 * `group` is null for the Ungrouped section, which has a plain heading rather
 * than a name to edit and cannot be deleted.
 *
 * Holds no drag state of its own beyond whether something is over it: the tab
 * knows what is being dragged and what dropping it means, so this only reports
 * the drop. The cards are <li>s, not buttons — Firefox will not start a drag
 * from a <button>, as PerkOrganizer found.
 */
const props = defineProps({
    group: { type: Object, default: null },
    // The recruits in this group that pass the filters.
    recruits: { type: Array, required: true },
    // How many are in it altogether, filters aside.
    total: { type: Number, required: true },
    roles: { type: Object, required: true },
    types: { type: Object, required: true },
    genders: { type: Object, required: true },
    // The id of the recruit being dragged, if any.
    draggingId: { type: Number, default: null },
});

const emit = defineEmits(['rename', 'remove', 'drop', 'dragStart', 'dragEnd']);

const isOver = ref(false);

// dragleave also fires on moving between the section's own children, so only
// leaving for somewhere outside it counts.
const leave = (event) => {
    if (!event.currentTarget.contains(event.relatedTarget)) {
        isOver.value = false;
    }
};

const over = () => {
    if (props.draggingId !== null) {
        isOver.value = true;
    }
};

const drop = () => {
    isOver.value = false;
    emit('drop');
};

const rename = (event) => {
    const name = event.target.value.trim();

    if (!name) {
        event.target.value = props.group.name;

        return;
    }

    if (name !== props.group.name) {
        emit('rename', name);
    }
};

const startDrag = (recruit, event) => {
    // Firefox will not start a drag that carries no data.
    event.dataTransfer.setData('text/plain', String(recruit.id));
    event.dataTransfer.effectAllowed = 'move';
    emit('dragStart', recruit);
};
</script>

<template>
    <section
        class="border p-3 transition-colors"
        :class="isOver ? 'border-wot-gold bg-wot-gold/5' : 'border-wot-border bg-wot-panel/40'"
        :aria-label="group ? `Group ${group.name}` : 'Ungrouped recruits'"
        @dragover.prevent="over"
        @dragleave="leave"
        @drop.prevent="drop"
    >
        <header class="mb-2 flex items-center gap-3">
            <input
                v-if="group"
                :value="group.name"
                type="text"
                maxlength="100"
                class="min-w-0 flex-1 border border-transparent bg-transparent px-1 py-0.5 text-sm font-bold text-wot-heading hover:border-wot-border focus:border-wot-gold focus:bg-wot-sunken"
                :aria-label="`Name of group ${group.name}`"
                @change="rename"
                @keydown.enter.prevent="$event.target.blur()"
            >
            <h3 v-else class="flex-1 px-1 py-0.5 text-sm font-bold text-wot-dim">Ungrouped</h3>

            <span class="text-xs tabular-nums text-wot-dim">
                <template v-if="recruits.length !== total">{{ recruits.length }} of </template>{{ total }}
                {{ total === 1 ? 'recruit' : 'recruits' }}
            </span>

            <button
                v-if="group"
                type="button"
                class="inline-flex items-center justify-center border border-wot-border p-1 text-wot-dim transition-colors hover:border-wot-bad hover:text-wot-bad"
                :title="`Delete group ${group.name} (its recruits become ungrouped)`"
                :aria-label="`Delete group ${group.name}. Its recruits become ungrouped`"
                @click="$emit('remove')"
            >
                <IconTrash :size="14" stroke-width="2.25" />
            </button>
        </header>

        <ul v-if="recruits.length" role="list" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            <RecruitCard
                v-for="recruit in recruits"
                :key="recruit.id"
                :recruit="recruit"
                :roles="roles"
                :types="types"
                :genders="genders"
                draggable="true"
                class="cursor-grab active:cursor-grabbing"
                :class="draggingId === recruit.id ? 'opacity-30' : ''"
                @dragstart="startDrag(recruit, $event)"
                @dragend="$emit('dragEnd')"
            />
        </ul>

        <p v-else class="border border-dashed border-wot-border px-3 py-4 text-center text-xs text-wot-dim">
            <template v-if="total">No recruits here match those filters.</template>
            <template v-else-if="group">Drag recruits here.</template>
            <template v-else>Every recruit is in a group.</template>
        </p>
    </section>
</template>
