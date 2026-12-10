<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BottomSheet from '@/Components/BottomSheet.vue';
import Icon from '@/Components/Icon.vue';
import SheetScope from '@/Components/SheetScope.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

// A page header's buttons. Desktop: all inline, as before. Phone: only the
// `primary` slot stays in the bar; everything else moves into a "⋯" bottom
// sheet, where IconButton/ExportMenu draw themselves as full-width rows.
defineProps({
    primaryFirst: { type: Boolean, default: false }, // desktop order: primary before the rest
});

const { t } = useI18n();
const isPhone = useIsPhone();
const open = ref(false);
</script>

<template>
    <div v-if="!isPhone" class="flex flex-wrap items-center gap-2">
        <slot v-if="primaryFirst" name="primary" />
        <slot />
        <slot v-if="!primaryFirst" name="primary" />
    </div>
    <div v-else class="flex shrink-0 items-center gap-2">
        <button
            type="button"
            :aria-label="t('more_actions')"
            :title="t('more_actions')"
            aria-haspopup="dialog"
            class="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-white text-lg text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 dark:bg-slate-900 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800"
            @click="open = true"
        >
            <Icon name="more" />
        </button>
        <slot name="primary" />
        <BottomSheet :show="open" :title="t('more_actions')" @close="open = false">
            <SheetScope kind="action" @done="open = false">
                <div class="flex flex-col gap-0.5">
                    <slot />
                </div>
            </SheetScope>
        </BottomSheet>
    </div>
</template>
