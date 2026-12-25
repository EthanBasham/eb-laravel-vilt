<script setup>
/** One of a few choices, side by side: radios, drawn as one control. */
defineProps({
    name: { type: String, required: true },
    label: { type: String, required: true },
    // As [{ value, label }].
    options: { type: Array, required: true },
    // As tall as a field, to sit beside one.
    compact: { type: Boolean, default: false },
});

const model = defineModel({ type: String, required: true });
</script>

<template>
    <fieldset class="flex rounded-xl bg-fin-grey-100 p-1">
        <legend class="sr-only">{{ label }}</legend>
        <label
            v-for="option in options" :key="option.value"
            class="flex-1 cursor-pointer rounded-lg text-center text-sm font-medium has-focus-visible:outline-2 has-focus-visible:outline-fin-green-600"
            :class="[compact ? 'px-2 py-[0.4375rem]' : 'px-3 py-2', model === option.value ? 'bg-fin-white text-fin-black shadow-sm' : 'text-fin-grey-600']"
        >
            <input v-model="model" type="radio" :name="name" :value="option.value" class="sr-only">{{ option.label }}
        </label>
    </fieldset>
</template>
