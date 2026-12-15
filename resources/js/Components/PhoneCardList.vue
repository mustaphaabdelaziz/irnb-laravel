<script setup>
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

/**
 * The phone version of a list table: one card per row, the same look as the
 * players list. A page renders it instead of its table when useIsPhone() is
 * true, so nothing scrolls sideways on a phone.
 *
 * Card layout (every slot gets { item }):
 *   [checkbox] [leading] title                 aside
 *                         meta                  actions
 *                         below (full width: holders, many actions…)
 *
 * - `href(item)` makes leading + title + meta one link to the row's page.
 * - `selected` (array of keys) shows a checkbox per card; toggling emits `toggle`.
 * - `bare` drops the outer card frame, for a list already inside a card.
 * - `meta` text is small and grey; put badges there too. `actions` are
 *   icon-only IconButtons (plain, size sm).
 */
const props = defineProps({
    items: { type: Array, default: () => [] },
    itemKey: { type: [String, Function], default: 'id' },
    href: { type: Function, default: null },
    selected: { type: Array, default: null },
    selectable: { type: Function, default: null },
    selectLabel: { type: Function, default: null },
    emptyText: { type: String, default: null },
    bare: { type: Boolean, default: false },
});

const emit = defineEmits(['toggle']);
const { t } = useI18n();

function keyOf(item, index) {
    if (typeof props.itemKey === 'function') return props.itemKey(item, index);

    return item?.[props.itemKey] ?? index;
}
</script>

<template>
    <ul
        class="divide-y divide-slate-100 dark:divide-slate-800"
        :class="bare ? '' : 'overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800'"
    >
        <li
            v-for="(item, index) in items"
            :key="keyOf(item, index)"
            class="flex gap-3 px-4 py-3"
            :class="selected?.includes(keyOf(item, index)) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''"
        >
            <input
                v-if="selected"
                type="checkbox"
                :checked="selected.includes(keyOf(item, index))"
                :disabled="selectable ? !selectable(item) : false"
                :aria-label="selectLabel ? selectLabel(item) : t('select_row')"
                class="mt-1 h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 disabled:cursor-not-allowed disabled:opacity-40 dark:border-slate-600 dark:bg-slate-800"
                @change="emit('toggle', keyOf(item, index))"
            />
            <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                <component :is="href ? Link : 'div'" :href="href ? href(item) : undefined" class="flex min-w-0 items-start gap-3">
                    <slot name="leading" :item="item" />
                    <span class="min-w-0 flex-1">
                        <span class="block break-words text-sm font-semibold text-slate-900 dark:text-slate-100"><slot name="title" :item="item" /></span>
                        <span v-if="$slots.meta" class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500 dark:text-slate-400"><slot name="meta" :item="item" /></span>
                    </span>
                </component>
                <div v-if="$slots.below" class="min-w-0 text-sm text-slate-600 empty:hidden dark:text-slate-300"><slot name="below" :item="item" /></div>
            </div>
            <div v-if="$slots.aside || $slots.actions" class="flex shrink-0 flex-col items-end justify-between gap-1">
                <span v-if="$slots.aside" class="whitespace-nowrap text-sm font-semibold tabular-nums text-slate-900 dark:text-slate-100"><slot name="aside" :item="item" /></span>
                <div v-if="$slots.actions" class="flex flex-wrap items-center justify-end gap-0.5"><slot name="actions" :item="item" /></div>
            </div>
        </li>
        <li v-if="!items.length" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ emptyText ?? t('no_results') }}</li>
    </ul>
</template>
