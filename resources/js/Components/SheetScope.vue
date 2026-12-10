<script setup>
import { provide } from 'vue';

// Marks content as living in a bottom sheet. Buttons and filters inside inject
// `sheetScope` to draw themselves as full-width rows (`kind: 'action'`) or with a
// visible label and inline options (`kind: 'filter'`). `done()` asks the owner to
// close the sheet (after an action ran).
const props = defineProps({
    kind: { type: String, required: true }, // 'action' | 'filter'
});
const emit = defineEmits(['done']);

provide('sheetScope', { kind: props.kind, done: () => emit('done') });
</script>

<template>
    <slot />
</template>
