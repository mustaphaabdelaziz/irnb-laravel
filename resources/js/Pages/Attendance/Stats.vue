<script setup>
import { computed } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Bar } from 'vue-chartjs';
import { useI18n } from 'vue-i18n';
import '@/lib/registerCharts';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PeriodFilter from '@/Components/Activity/PeriodFilter.vue';
import ChartCard from '@/Components/Dashboard/ChartCard.vue';
import StatTile from '@/Components/Dashboard/StatTile.vue';
import StatTable from '@/Components/Stats/StatTable.vue';
import StatsToolbar from '@/Components/Stats/StatsToolbar.vue';
import BranchSwitch from '@/Components/Attendance/BranchSwitch.vue';
import StatusBreakdown from '@/Components/Attendance/StatusBreakdown.vue';
import ExportMenu from '@/Components/ExportMenu.vue';
import IconButton from '@/Components/IconButton.vue';
import PageActions from '@/Components/PageActions.vue';
import { useAttendanceCodes } from '@/Composables/useAttendanceCodes';
import { useChartTheme } from '@/Composables/useChartTheme';
import { barDataset, baseOptions } from '@/lib/chartTheme';
import { columnTotals } from '@/lib/statTable';
import { hasMarks, hours, monthTick, pct, periodQuery, periodTooLong, statusBars } from '@/lib/attendanceStats';
import StatsPlayerTable from './Partials/StatsPlayerTable.vue';
import StatsRanking from './Partials/StatsRanking.vue';

/**
 * Club-wide attendance statistics for a period (URL: period, from, to), an
 * optional category (category_id) and, when that category is split into
 * training groups, an optional group (group_id). Every number is computed by
 * AttendanceStats on the server; this page lays it out. Status names and
 * colours come from the configured codes.
 */
const props = defineProps({
    period: { type: Object, required: true },
    categoryId: { type: Number, default: null },
    categories: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    branchId: { type: Number, default: null },
    groups: { type: Array, default: () => [] }, // the chosen category's training groups in this branch: [{ id, name }]
    groupId: { type: Number, default: null }, // null = all groups
    totals: { type: Object, required: true },
    deltas: { type: Object, default: () => ({}) },
    monthly: { type: Object, required: true },
    sessionsByMonth: { type: Object, required: true },
    categoryRows: { type: Array, default: () => [] },
    players: { type: Array, default: () => [] },
    ranking: { type: Object, required: true },
    attendanceCodes: { type: Object, default: null },
});
const { t, locale } = useI18n();
const { withMarks, label, color } = useAttendanceCodes();
const { themeVersion } = useChartTheme();
// Hidden custom codes only show while the data on screen has marks for them.
const statuses = computed(() => withMarks([props.totals?.counts, ...(props.categoryRows ?? []).map((r) => r.counts)]));
const rtl = computed(() => locale.value === 'ar');

// The filters the period control and the export keep: category, training group and branch.
const branchQuery = computed(() => (props.branchId ? { branch_id: props.branchId } : {}));
const categoryQuery = computed(() => (props.categoryId ? { category_id: props.categoryId } : {}));
const keep = computed(() => ({ ...categoryQuery.value, ...(props.groupId ? { group_id: props.groupId } : {}), ...branchQuery.value }));
const exportHref = computed(() => route('attendance.stats.export', { ...periodQuery(props.period), ...keep.value }));
// The recorded attendance of this period, branch, category and group, one page per month.
const periodSheetTooLong = computed(() => periodTooLong(props.period.from, props.period.to));
const periodSheetHref = computed(() => route('attendance.sheets.period', { from: props.period.from, to: props.period.to, ...keep.value }));
// A training group belongs to one branch + category: another category or branch starts on all groups.
function pickCategory(value) {
    router.get(route('attendance.stats'), { ...periodQuery(props.period), ...branchQuery.value, ...(value ? { category_id: Number(value) } : {}) }, { preserveScroll: true, replace: true });
}
function pickGroup(value) {
    router.get(route('attendance.stats'), { ...periodQuery(props.period), ...branchQuery.value, ...categoryQuery.value, ...(value ? { group_id: Number(value) } : {}) }, { preserveScroll: true, replace: true });
}
function switchBranch(id) {
    router.get(route('attendance.stats'), { ...periodQuery(props.period), ...categoryQuery.value, branch_id: id }, { preserveScroll: true, replace: true });
}

// The branch is a choice (always set, never cleared), not a filter, so it is not counted and Reset keeps it.
const activeCount = computed(() => (props.period.period !== 'month' ? 1 : 0) + (props.categoryId ? 1 : 0) + (props.groupId ? 1 : 0));
function resetFilters() {
    router.get(route('attendance.stats'), { ...branchQuery.value }, { preserveScroll: true, replace: true });
}
const vsPrevious = computed(() => {
    if (props.period.period === 'month') return t('stats.vs_previous_month');
    if (props.period.period === 'season') return t('stats.vs_previous_season');
    return t('stats.vs_previous_period');
});

// Any mark in the period, even only not_counted ones (then nothing is expected).
const hasAnyMark = computed(() => Object.values(props.totals?.counts ?? {}).some((n) => n > 0));
const statusChart = computed(() => {
    themeVersion.value; // recolour on theme toggle
    return statusBars(props.monthly, statuses.value, label, color, locale.value);
});
const stackedOptions = computed(() => {
    themeVersion.value;
    return baseOptions({ rtl: rtl.value, stacked: true });
});

const sessionsChart = computed(() => {
    themeVersion.value;
    return {
        labels: props.sessionsByMonth.labels.map((ym) => monthTick(ym, locale.value)),
        datasets: [
            barDataset(t('att.state.held'), props.sessionsByMonth.held, 0),
            barDataset(t('att.state.cancelled'), props.sessionsByMonth.cancelled, 1),
        ],
    };
});
const hasSessions = computed(() => [...props.sessionsByMonth.held, ...props.sessionsByMonth.cancelled].some((n) => n > 0));
const sessionsOptions = computed(() => {
    themeVersion.value;
    return baseOptions({ rtl: rtl.value });
});

const monthlyColumns = computed(() => [
    { key: 'ym', label: t('att.date'), format: 'text' },
    ...statuses.value.map((s) => ({ key: s, label: label(s), format: 'number', total: 'sum' })),
]);
const monthlyRows = computed(() =>
    props.monthly.labels.map((ym, i) => ({ ym, ...Object.fromEntries(statuses.value.map((s) => [s, props.monthly.statuses[s][i]])) })),
);
const monthlyTotals = computed(() => columnTotals(monthlyColumns.value, monthlyRows.value));
const sessionColumns = computed(() => [
    { key: 'ym', label: t('att.date'), format: 'text' },
    { key: 'held', label: t('att.state.held'), format: 'number', total: 'sum' },
    { key: 'cancelled', label: t('att.state.cancelled'), format: 'number', total: 'sum' },
]);
const sessionRows = computed(() =>
    props.sessionsByMonth.labels.map((ym, i) => ({ ym, held: props.sessionsByMonth.held[i], cancelled: props.sessionsByMonth.cancelled[i] })),
);
const sessionTotals = computed(() => columnTotals(sessionColumns.value, sessionRows.value));

const preseasonText = (p) => (!p ? '—' : p.target ? `${p.done}/${p.target}` : String(p.done));

const input = 'h-9 rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';
const card = 'rounded-xl bg-white ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
</script>

<template>
    <Head :title="t('att.stats_title')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100">{{ t('att.stats_title') }}</h1>
                <PageActions class="print:hidden">
                    <IconButton :href="route('attendance.index')" icon="calendar" :label="t('attendance')" />
                    <IconButton data-help="stats-alerts-link" :href="route('attendance.alerts')" icon="alert" :label="t('att.risk.title')" />
                    <IconButton data-help="stats-ranking-link" :href="route('attendance.ranking')" icon="flag" :label="t('att.ranking.title')" />
                    <IconButton data-help="stats-injuries-link" :href="route('attendance.injuries')" icon="drop" :label="t('att.injury.title')" />
                    <IconButton :href="periodSheetTooLong ? null : periodSheetHref" external target="_blank" icon="print" :label="t('att.sheet.print_period')" :title="periodSheetTooLong ? t('att.sheet.period_too_long') : t('att.sheet.print_period_hint')" :disabled="periodSheetTooLong" />
                    <ExportMenu :href="exportHref" :label="t('export')" :formats="['xlsx', 'csv', 'pdf']" />
                </PageActions>
            </div>
        </template>

        <div class="space-y-5">
            <StatsToolbar :active-count="activeCount" class="print:hidden" @reset="resetFilters">
                <BranchSwitch :branches="branches" :branch-id="branchId" @switch="switchBranch" />
                <PeriodFilter :period="period" :href="route('attendance.stats')" :keep="keep" />
                <select :value="categoryId ?? ''" :class="input" :aria-label="t('att.category')" @change="pickCategory($event.target.value)">
                    <option value="">{{ t('att.all_categories') }}</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <select v-if="groups.length" :value="groupId ?? ''" :class="input" :aria-label="t('att.group')" @change="pickGroup($event.target.value)">
                    <option value="">{{ t('att.all_groups') }}</option>
                    <option v-for="g in groups" :key="g.id" :value="g.id">{{ g.name }}</option>
                </select>
            </StatsToolbar>

            <section data-help="stats-tiles" class="grid gap-3 sm:grid-cols-3 xl:grid-cols-6">
                <StatTile :label="t('att.stats.held_sessions')" :value="totals.held" format="number" icon="calendar" tone="primary" :delta="deltas?.held" :period-label="vsPrevious" />
                <StatTile :label="t('att.stats.cancelled_sessions')" :value="totals.cancelled" format="number" icon="close" tone="neutral" />
                <StatTile :label="t('att.stats.marks')" :value="totals.expected" format="number" icon="check" tone="neutral" />
                <StatTile :label="t('att.col.late_minutes')" :value="totals.late_minutes" format="number" icon="task" tone="warning" :delta="deltas?.late_minutes" :period-label="vsPrevious" />
                <StatTile :label="t('att.col.missed_hours')" :value="totals.missed_hours" format="number" icon="alert" tone="negative" :delta="deltas?.missed_hours" :period-label="vsPrevious" />
                <StatTile :label="t('att.col.score_pct')" :value="totals.score_pct" format="percent" icon="flag" tone="positive" :delta="deltas?.score_pct" :period-label="vsPrevious" />
            </section>

            <div :class="[card, 'p-4']">
                <p v-if="!hasAnyMark" class="text-center text-sm text-slate-500 dark:text-slate-400">{{ t('att.stats.no_data') }}</p>
                <StatusBreakdown v-else :counts="totals.counts" :pct="totals.pct" />
                <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ t('att.stats.score_help') }}</p>
            </div>

            <section class="grid gap-5 lg:grid-cols-2">
                <ChartCard
                    :title="t('att.stats.by_month')"
                    :empty="!hasMarks(monthly)"
                    has-table
                    height="h-72"
                    :csv="{ filename: 'attendance-by-month', columns: monthlyColumns, rows: monthlyRows, totals: monthlyTotals }"
                >
                    <Bar :data="statusChart" :options="stackedOptions" />
                    <template #table>
                        <StatTable :columns="monthlyColumns" :rows="monthlyRows" row-key="ym" :totals="monthlyTotals" dense />
                    </template>
                </ChartCard>

                <ChartCard
                    :title="t('att.stats.sessions_by_month')"
                    :empty="!hasSessions"
                    has-table
                    height="h-72"
                    :csv="{ filename: 'attendance-sessions-by-month', columns: sessionColumns, rows: sessionRows, totals: sessionTotals }"
                >
                    <Bar :data="sessionsChart" :options="sessionsOptions" />
                    <template #table>
                        <StatTable :columns="sessionColumns" :rows="sessionRows" row-key="ym" :totals="sessionTotals" dense />
                    </template>
                </ChartCard>
            </section>

            <section :class="[card, 'overflow-x-auto']">
                <h2 class="px-4 pt-4 text-sm font-semibold text-slate-900 dark:text-slate-100">{{ t('att.stats.by_category') }}</h2>
                <!-- No forced width: it fits when there is room; when there isn't, the category column stays pinned. -->
                <table class="mt-2 w-full text-sm">
                    <thead>
                        <tr class="bg-slate-50 text-xs text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                            <th class="sticky start-0 z-[1] bg-slate-50 p-2 text-start font-semibold shadow-[inset_-1px_0_0_theme(colors.slate.200)] rtl:shadow-[inset_1px_0_0_theme(colors.slate.200)] dark:shadow-[inset_-1px_0_0_theme(colors.slate.800)] dark:rtl:shadow-[inset_1px_0_0_theme(colors.slate.800)] dark:bg-slate-800">{{ t('att.category') }}</th>
                            <th class="p-2 text-end font-semibold">{{ t('att.state.held') }}</th>
                            <th class="p-2 text-end font-semibold">{{ t('att.state.cancelled') }}</th>
                            <th class="p-2 text-end font-semibold">{{ t('att.kind.preseason') }}</th>
                            <th class="p-2 text-end font-semibold">{{ t('att.stats.marks') }}</th>
                            <th v-for="s in statuses" :key="s" class="p-2 text-end font-semibold">
                                <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full" :style="{ backgroundColor: color(s) }"></span>{{ label(s) }}</span>
                            </th>
                            <th class="p-2 text-end font-semibold">{{ t('att.col.late_minutes') }}</th>
                            <th class="p-2 text-end font-semibold">{{ t('att.col.missed_hours') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in categoryRows"
                            :key="row.category_id"
                            class="border-t border-slate-100 dark:border-slate-800"
                            :class="{ 'bg-primary-50/60 dark:bg-primary-500/10': row.category_id === categoryId }"
                        >
                            <td class="sticky start-0 z-[1] p-2 font-medium shadow-[inset_-1px_0_0_theme(colors.slate.200)] rtl:shadow-[inset_1px_0_0_theme(colors.slate.200)] dark:shadow-[inset_-1px_0_0_theme(colors.slate.800)] dark:rtl:shadow-[inset_1px_0_0_theme(colors.slate.800)]" :class="row.category_id === categoryId ? 'bg-primary-50 dark:bg-slate-800' : 'bg-white dark:bg-slate-900'">{{ row.name }}</td>
                            <td class="p-2 text-end tabular-nums">{{ row.held }}</td>
                            <td class="p-2 text-end tabular-nums">{{ row.cancelled }}</td>
                            <td class="p-2 text-end tabular-nums"><bdi dir="ltr">{{ preseasonText(row.preseason) }}</bdi></td>
                            <td class="p-2 text-end tabular-nums">{{ row.expected }}</td>
                            <td v-for="s in statuses" :key="s" class="whitespace-nowrap p-2 text-end tabular-nums">
                                {{ row.counts[s] }} <bdi dir="ltr" class="text-xs text-slate-400">{{ pct(row.pct[s]) }}</bdi>
                            </td>
                            <td class="p-2 text-end tabular-nums">{{ row.late_minutes }}</td>
                            <td class="p-2 text-end tabular-nums">{{ hours(row.missed_hours) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <StatsRanking :ranking="ranking" :branch-id="branchId" />
            <StatsPlayerTable :rows="players" :period="period" :branch-id="branchId" />
        </div>
    </AuthenticatedLayout>
</template>
