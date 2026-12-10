<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BottomSheet from '@/Components/BottomSheet.vue';
import SheetScope from '@/Components/SheetScope.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

// A list's filters. Desktop: `display: contents`, so search and filters stay
// items of the page's own flex row exactly as before. Phone: search stays, the
// filters move into a bottom sheet behind a "Filters (n)" button. Filters apply
// live, so "Show results" only closes the sheet.
defineProps({
    activeCount: { type: Number, default: 0 },
    searchLast: { type: Boolean, default: false }, // desktop order: filters before search
    canClear: { type: null, default: null }, // Clear enabled; null = follow activeCount
});
const emit = defineEmits(['clear']);

const { t } = useI18n();
const isPhone = useIsPhone();
const open = ref(false);
</script>

<template>
    <div v-if="!isPhone" class="contents">
        <slot v-if="!searchLast" name="search" />
        <slot />
        <slot v-if="searchLast" name="search" />
    </div>
    <div v-else class="flex w-full items-center gap-2">
        <div class="min-w-0 flex-1"><slot name="search" /></div>
        <button
            type="button"
            aria-haspopup="dialog"
            class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-lg border px-3 text-sm font-medium shadow-sm"
            :class="activeCount
                ? 'border-primary-400 bg-primary-50 text-primary-800 dark:border-primary-600 dark:bg-primary-500/10 dark:text-primary-200'
                : 'border-slate-300 bg-white text-slate-700 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200'"
            @click="open = true"
        >
            {{ t('phone_ui.filters') }}
            <span v-if="activeCount" class="rounded-full bg-primary-600 px-1.5 text-xs font-bold text-white">{{ activeCount }}</span>
        </button>
        <BottomSheet :show="open" :title="t('phone_ui.filters')" @close="open = false">
            <SheetScope kind="filter" @done="open = false">
                <div class="space-y-3 p-2 [&>*]:w-full">
                    <slot />
                </div>
            </SheetScope>
            <template #footer>
                <div class="flex gap-3">
                    <button type="button" :disabled="!(canClear ?? activeCount > 0)"
                        class="min-h-11 flex-1 rounded-lg border border-slate-300 text-sm font-semibold text-slate-700 disabled:opacity-40 dark:border-slate-700 dark:text-slate-200"
                        @click="emit('clear')">{{ t('clear_filters') }}</button>
                    <button type="button"
                        class="min-h-11 flex-1 rounded-lg bg-primary-600 text-sm font-semibold text-white hover:bg-primary-700"
                        @click="open = false">{{ t('phone_ui.show_results') }}</button>
                </div>
            </template>
        </BottomSheet>
    </div>
</template>
