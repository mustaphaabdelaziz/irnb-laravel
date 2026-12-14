<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useCan } from '@/Composables/useCan.js';

const props = defineProps({
    coach: { type: Object, required: true },
    slots: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    range: { type: Object, required: true },
    sessions: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    unanswered: { type: Array, default: () => [] },
    canSeeMoney: { type: Boolean, default: false },
});
const { t, locale } = useI18n();
const { can } = useCan();

const filters = reactive({ from: props.range.from, to: props.range.to });
const apply = () => router.get(route('coaches.show', props.coach.id), { ...filters }, { preserveScroll: true });

// ISO weekday (1 = Monday): 1 January 2024 was a Monday.
const weekdayName = (n) => new Date(Date.UTC(2024, 0, n)).toLocaleDateString(locale.value, { weekday: 'long', timeZone: 'UTC' });
const money = (v) => (v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString());
const presenceLabel = (row) => (row.state === 'cancelled' ? t('att.state.cancelled') : t(`coach.presence.${row.presence ?? 'none'}`));
const presenceClass = (row) => {
    if (row.state === 'cancelled') return 'text-slate-400 line-through dark:text-slate-500';
    return { present: 'text-emerald-700 dark:text-emerald-400', absent: 'text-rose-700 dark:text-rose-400' }[row.presence] ?? 'text-slate-500 dark:text-slate-400';
};
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800';
const sep = () => (locale.value === 'ar' ? '، ' : ', ');
</script>

<template>
    <Head :title="coach.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-2">
                <Link :href="route('coaches.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('coaches') }}</Link>
                <span class="text-slate-400">/</span>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ coach.name }}</h1>
                <span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.kind.' + coach.kind) }}</span>
                <span class="rounded px-2 py-0.5 text-xs" :class="coach.is_paid ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'">{{ coach.is_paid ? t('coach.paid') : t('coach.volunteer') }}</span>
                <span v-if="!coach.is_active" class="text-xs text-amber-700 dark:text-amber-300">{{ t('coach.inactive') }}</span>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section :class="card">
                <h2 class="mb-3 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.page.assignments') }}</h2>
                <p v-if="!slots.length && !teams.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.page.no_slots') }}</p>
                <table v-if="slots.length" class="w-full text-sm">
                    <tbody>
                        <tr v-for="s in slots" :key="s.id" class="border-t border-slate-100 first:border-0 dark:border-slate-800">
                            <td class="py-2 font-medium text-slate-800 dark:text-slate-200">{{ s.where }}</td>
                            <td>{{ weekdayName(s.weekday) }}</td>
                            <td dir="ltr" class="text-start">{{ s.time }}</td>
                            <td>{{ t(`comp.coach_${s.role}`) }}</td>
                            <td v-if="canSeeMoney" class="text-end tabular-nums">{{ money(s.rate ?? coach.default_rate) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="teams.length" class="mt-3 text-sm text-slate-600 dark:text-slate-300">{{ t('coach.teams') }}: {{ teams.map((x) => x.name).join(sep()) }}</p>
            </section>

            <section :class="card">
                <div class="flex flex-wrap items-end gap-2">
                    <label class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.page.from') }}<input v-model="filters.from" type="date" :class="[input, 'block']" /></label>
                    <label class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.page.to') }}<input v-model="filters.to" type="date" :class="[input, 'block']" /></label>
                    <button type="button" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700" @click="apply">{{ t('coach.page.apply') }}</button>
                </div>
                <div class="mt-3 flex flex-wrap gap-2 text-sm">
                    <span class="rounded-lg bg-emerald-50 px-3 py-1 text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300">{{ t('coach.page.counted') }}: <b>{{ totals.counted }}</b></span>
                    <span class="rounded-lg bg-rose-50 px-3 py-1 text-rose-800 dark:bg-rose-500/10 dark:text-rose-300">{{ t('coach.page.absences') }}: <b>{{ totals.absent }}</b></span>
                    <span class="rounded-lg bg-sky-50 px-3 py-1 text-sky-800 dark:bg-sky-500/10 dark:text-sky-300">{{ t('coach.page.replacements') }}: <b>{{ totals.replacements }}</b></span>
                    <span class="rounded-lg bg-slate-100 px-3 py-1 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.presence.none') }}: <b>{{ totals.unanswered }}</b></span>
                </div>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead>
                            <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                                <th class="py-2 text-start">{{ t('att.date') }}</th>
                                <th class="text-start">{{ t('coach.page.session') }}</th>
                                <th class="text-start">{{ t('coach.page.role') }}</th>
                                <th class="text-start">{{ t('coach.page.presence') }}</th>
                                <th v-if="canSeeMoney" class="text-end">{{ t('coach.rate_per_session') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="row in sessions" :key="row.session_id">
                                <td class="whitespace-nowrap py-2">
                                    <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }}</Link>
                                    <span v-else>{{ row.date }}</span>
                                    <span dir="ltr" class="ms-1 text-slate-500 dark:text-slate-400">{{ row.time }}</span>
                                </td>
                                <td>{{ row.where }}</td>
                                <td>{{ t(`comp.coach_${row.role}`) }}</td>
                                <td :class="presenceClass(row)">
                                    {{ presenceLabel(row) }}
                                    <span v-if="row.replaces" class="ms-1 text-xs text-slate-500 dark:text-slate-400">({{ t('coach.replaces', { name: row.replaces }) }})</span>
                                </td>
                                <td v-if="canSeeMoney" class="text-end tabular-nums">{{ row.counted ? money(row.rate) : '—' }}</td>
                            </tr>
                            <tr v-if="!sessions.length">
                                <td :colspan="canSeeMoney ? 5 : 4" class="py-6 text-center text-slate-500 dark:text-slate-400">{{ t('coach.page.no_sessions') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section :class="card">
                <h2 class="mb-2 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.page.unanswered') }}</h2>
                <p v-if="!unanswered.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.page.all_answered') }}</p>
                <ul v-else class="space-y-1 text-sm">
                    <li v-for="row in unanswered" :key="row.session_id">
                        <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }} · {{ row.where }}</Link>
                        <span v-else>{{ row.date }} · {{ row.where }}</span>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
