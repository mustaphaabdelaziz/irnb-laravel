<script setup>
import Badge from '@/Components/Badge.vue';
import { useI18n } from 'vue-i18n';
import { stateColor } from '@/lib/handouts';

defineProps({ state: { type: String, required: true } });
const { t } = useI18n();
</script>

<template>
    <Badge :label="t(`handout.state.${state}`)" :color="stateColor(state)" />
</template>
