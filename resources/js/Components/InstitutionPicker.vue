<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import IconButton from '@/Components/IconButton.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { institutionOptions } from '@/lib/institutions';

// The institution of a school year: "Name — City", only the year level's
// institutions (plus the one already picked). "+ New" (institutions → add) asks the parent to open
// the quick add, which must live outside the parent's <form>.
const props = defineProps({
    modelValue: { type: [String, Number], default: '' },
    institutions: { type: Array, default: () => [] },
    // The year's education level: only its institution type is listed.
    level: { type: String, default: '' },
    // The old typed name of a year with no institution yet, shown as a hint.
    legacy: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue', 'add']);
const { t } = useI18n();
const { can } = useCan();

const options = computed(() => institutionOptions(props.institutions, props.level, props.modelValue));
</script>

<template>
    <div>
        <div class="flex items-start gap-2">
            <SearchableSelect class="min-w-0 flex-1" :model-value="modelValue ?? ''" :options="options" :placeholder="t('inst.pick')"
                @update:model-value="emit('update:modelValue', $event)" />
            <IconButton v-if="can('institutions', 'add')" icon="plus" :label="t('inst.new')" size="sm" class="mt-1 shrink-0" @click="emit('add')" />
        </div>
        <p v-if="legacy && !modelValue" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('inst.legacy', { text: legacy }) }}</p>
    </div>
</template>
