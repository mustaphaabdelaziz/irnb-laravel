<script setup>
import { onMounted, ref } from 'vue';

const model = defineModel({
    type: String,
    required: true,
});

const input = ref(null);

onMounted(() => {
    if (input.value.hasAttribute('autofocus')) {
        input.value.focus();
    }
});

defineExpose({ focus: () => input.value.focus() });

// Bound by hand, not with v-model: v-model ignores the text while a phone
// keyboard is still composing a word, so a search typed here waited for a space.
// A number field still hands back a number, as v-model did (looseToNumber).
function onInput(event) {
    const { value, type } = event.target;
    if (type !== 'number') {
        model.value = value;
        return;
    }
    const n = parseFloat(value);
    model.value = Number.isNaN(n) ? value : n;
}
</script>

<template>
    <input
        class="rounded-lg border-slate-300 text-slate-900 shadow-sm transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/40 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:placeholder:text-slate-500 dark:disabled:bg-slate-900 dark:disabled:text-slate-500"
        :value="model"
        @input="onInput"
        ref="input"
    />
</template>
