<script setup>
/** One of a few choices, side by side: radios, drawn as one control. */
defineProps({
    name: { type: String, required: true },
    label: { type: String, required: true },
    // As [{ value, label }].
    options: { type: Array, required: true },
});

const model = defineModel({ type: String, required: true });
</script>

<template>
    <fieldset class="flex rounded-xl bg-fin-grey-100 p-1">
        <legend class="sr-only">{{ label }}</legend>
        <label
            v-for="option in options" :key="option.value"
            class="flex-1 cursor-pointer rounded-lg px-3 py-2 text-center text-sm font-medium has-focus-visible:outline-2 has-focus-visible:outline-fin-green-600"
            :class="model === option.value ? 'bg-fin-white text-fin-black shadow-sm' : 'text-fin-grey-600'"
        >
            <input v-model="model" type="radio" :name="name" :value="option.value" class="sr-only">{{ option.label }}
        </label>
    </fieldset>
</template>
