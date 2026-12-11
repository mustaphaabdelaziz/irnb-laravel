<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import IconButton from '@/Components/IconButton.vue';
import { useAttendanceCodes } from '@/Composables/useAttendanceCodes';
import { useClubIdentity } from '@/Composables/useClubIdentity';
import { useIsPhone } from '@/Composables/useIsPhone';
import { KIND_DOT, dayLabel as formatDayLabel, parseDay } from '@/lib/attendanceCalendar';
import MonthNav from './MonthNav.vue';

const props = defineProps({
    categories: { type: Array, default: () => [] },
    categoryId: { type: Number, default: null }, // null = every category
    month: { type: String, required: true }, // YYYY-MM
    sessions: { type: Array, default: () => [] },
});
const emit = defineEmits(['navigate']);
const { t, locale } = useI18n();
const { summaryText } = useAttendanceCodes();
const { appName } = useClubIdentity();
const isPhone = useIsPhone();

const monthLabel = computed(() => parseDay(`${props.month}-01`).toLocaleDateString(locale.value, { month: 'long', year: 'numeric' }));
const dayLabel = (key) => formatDayLabel(key, locale.value);
const go = (params) => emit('navigate', { category_id: props.categoryId, month: props.month, ...params });
const pickCategory = (value) => go({ category_id: value ? Number(value) : null });

// Print header: the category filter as it reads in the toolbar, for the printed page.
const categoryLabel = computed(() => props.categories.find((c) => c.id === props.categoryId)?.name ?? t('att.all_categories'));

const stateClass = { planned: 'text-slate-500 dark:text-slate-400', held: 'text-emerald-600 dark:text-emerald-400', cancelled: 'text-slate-400' };
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const print = () => window.print();
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-2 print:hidden">
            <select :value="categoryId ?? ''" :class="input" :aria-label="t('att.category')" @change="pickCategory($event.target.value)">
                <option value="">{{ t('att.all_categories') }}</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
            <MonthNav :month="month" @change="(m) => go({ month: m })" />
            <IconButton icon="print" :label="t('print')" class="ms-auto" @click="print" />
        </div>

        <div class="att-agenda-print space-y-3">
            <div class="hidden print:block">
                <p v-if="appName" class="text-sm font-semibold">{{ appName }}</p>
                <h2 class="text-lg font-bold">{{ t('att.view.agenda') }} — {{ monthLabel }}</h2>
                <p class="text-sm">{{ categoryLabel }}</p>
            </div>

            <p v-if="!sessions.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('att.no_sessions') }}</p>
            <ul v-else-if="isPhone" class="divide-y divide-slate-100 overflow-hidden rounded-xl bg-white ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                <li v-for="s in sessions" :key="s.id" :class="{ 'text-slate-400 line-through': s.state === 'cancelled' }">
                    <Link :href="route('attendance.sessions.show', s.id)" class="flex min-h-14 items-start justify-between gap-3 px-4 py-3">
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold capitalize text-primary-700 dark:text-primary-300">{{ dayLabel(s.date) }}</span>
                            <span class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-slate-500 dark:text-slate-400">
                                <span dir="ltr">{{ s.start_time }}–{{ s.end_time }}</span>
                                <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full" :class="KIND_DOT[s.kind]"></span>{{ t(`att.kind.${s.kind}`) }}</span>
                            </span>
                            <span class="mt-0.5 block truncate text-xs text-slate-600 dark:text-slate-300">{{ [s.categories.map((c) => c.name).join(' · '), s.group].filter(Boolean).join(' · ') }}</span>
                            <span v-if="s.title" class="block truncate text-xs text-slate-500 dark:text-slate-400">{{ s.title }}</span>
                        </span>
                        <span class="shrink-0 text-end text-xs">
                            <span class="block font-medium" :class="stateClass[s.state]">{{ t(`att.state.${s.state}`) }}</span>
                            <span class="block text-slate-500 dark:text-slate-400" :title="summaryText(s.summary)">{{ s.marked ? t('att.marked', { n: s.marked }) : '—' }}</span>
                        </span>
                    </Link>
                </li>
            </ul>
            <div v-else class="overflow-x-auto rounded-xl bg-white ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="w-full min-w-[44rem] text-sm">
                    <thead>
                        <tr class="bg-slate-50 text-xs text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                            <th class="p-2 text-start font-semibold">{{ t('att.date') }}</th>
                            <th class="p-2 text-start font-semibold">{{ t('att.col.time') }}</th>
                            <th class="p-2 text-start font-semibold">{{ t('att.col.kind') }}</th>
                            <th class="p-2 text-start font-semibold">{{ t('att.categories') }}</th>
                            <th class="p-2 text-start font-semibold">{{ t('att.title_goal') }}</th>
                            <th class="p-2 text-start font-semibold">{{ t('att.col.state') }}</th>
                            <th class="p-2 text-end font-semibold">{{ t('att.col.marked') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in sessions" :key="s.id" class="border-t border-slate-100 hover:bg-slate-50 dark:border-slate-800 dark:hover:bg-slate-800/40" :class="{ 'text-slate-400 line-through': s.state === 'cancelled' }">
                            <td class="whitespace-nowrap p-2 font-medium capitalize">
                                <Link :href="route('attendance.sessions.show', s.id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ dayLabel(s.date) }}</Link>
                            </td>
                            <td class="whitespace-nowrap p-2"><span dir="ltr">{{ s.start_time }}–{{ s.end_time }}</span></td>
                            <td class="whitespace-nowrap p-2">
                                <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full" :class="KIND_DOT[s.kind]"></span>{{ t(`att.kind.${s.kind}`) }}</span>
                            </td>
                            <td class="p-2">{{ [s.categories.map((c) => c.name).join(' · '), s.group].filter(Boolean).join(' · ') }}</td>
                            <td class="max-w-[16rem] truncate p-2 print:max-w-none print:overflow-visible print:whitespace-normal" :title="s.title ?? ''">{{ s.title }}</td>
                            <td class="whitespace-nowrap p-2" :class="stateClass[s.state]" :title="s.cancel_reason ?? ''">{{ t(`att.state.${s.state}`) }}</td>
                            <td class="whitespace-nowrap p-2 text-end" :title="summaryText(s.summary)">{{ s.marked ? t('att.marked', { n: s.marked }) : '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<style>
/* Printed agenda: force black-on-white regardless of dark mode, which is a
   class on <html> (not a print-vs-screen distinction) and would otherwise
   print near-black rows with barely-visible text. */
@media print {
    .att-agenda-print,
    .att-agenda-print * {
        background-color: #fff !important;
        color: #000 !important;
    }
}
</style>
