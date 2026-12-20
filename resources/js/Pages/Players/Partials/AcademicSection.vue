<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Line } from 'vue-chartjs';
import { useI18n } from 'vue-i18n';
import '@/lib/registerCharts';
import { useChartTheme } from '@/Composables/useChartTheme';
import { baseOptions, lineDataset, mutedInk } from '@/lib/chartTheme';
import { PERIODS, yearLabel } from '@/lib/academic';
import { useCan } from '@/Composables/useCan';
import StatTile from '@/Components/Dashboard/StatTile.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import AcademicGradeModal from '@/Pages/Players/Partials/AcademicGradeModal.vue';
import AcademicYearModal from '@/Pages/Players/Partials/AcademicYearModal.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const props = defineProps({
    player: { type: Object, required: true },
    /** The registration tab the player page is showing: the printout follows it. */
    branchId: { type: Number, default: null },
    certificateThresholds: { type: Object, default: () => ({}) },
    currentSchoolYear: { type: Number, default: null },
    // Slim institution list for the school-year forms (sent for students only).
    institutions: { type: Array, default: () => [] },
});

const { t, locale } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();
const rtl = computed(() => locale.value === 'ar');
const { themeVersion } = useChartTheme();

// Server sends years oldest first, each with its trimesters T1 → T3.
const years = computed(() => props.player.academic_years ?? []);
const newestFirst = computed(() => [...years.value].reverse());
const hasRecords = computed(() => years.value.some((y) => y.records?.length));

// Institutions for the pickers: the server's list plus any quick-added since
// the page loaded (the next page visit brings them from the server anyway).
const addedInstitutions = ref([]);
const institutionList = computed(() => {
    const known = new Set(props.institutions.map((i) => i.id));
    return [...props.institutions, ...addedInstitutions.value.filter((i) => !known.has(i.id))];
});
function onInstitutionAdded(institution) {
    addedInstitutions.value.push(institution);
}

const fmt = (value) => (value === null || value === undefined ? '—' : Number(value).toFixed(2));
const passes = (grade, scale) => Number(grade) >= Number(scale) / 2;
const hasAverage = (y) => y.average !== null && y.average !== undefined;

// One cell per trimester: the year's record for it, or null.
const rows = computed(() => newestFirst.value.map((year) => ({
    year,
    cells: PERIODS.map((period) => ({ period, record: year.records?.find((r) => r.period === period) ?? null })),
})));

// Current school = the latest year's school info.
const currentSchool = computed(() => {
    const y = years.value.at(-1);
    if (!y) return '';
    return [y.education_level ? t(`education_level_${y.education_level}`) : null, y.institution_label, y.field_of_study]
        .filter(Boolean).join(' · ');
});

// Latest trimester: newest year that has grades, its last trimester.
const latest = computed(() => {
    const year = newestFirst.value.find((y) => y.records?.length);
    return year ? { record: year.records.at(-1), scale: year.scale } : null;
});

const averaged = computed(() => years.value.filter(hasAverage));
const currentAverage = computed(() => averaged.value.at(-1) ?? null);
const percent = (y) => (Number(y.average) / Number(y.scale)) * 100;
// Change between the last two year averages, compared in % of their scale, shown on /20.
const yearChange = computed(() => {
    const [prev, last] = averaged.value.slice(-2);
    if (!prev || !last) return null;
    const delta = ((percent(last) - percent(prev)) / 100) * 20;
    return Math.abs(delta) < 0.005 ? 0 : delta;
});
// "2024/2025 → 2025/2026": the two years the change compares, flagged
// provisional when either average still misses trimesters.
const changeMeta = computed(() => {
    const pair = averaged.value.slice(-2);
    if (pair.length < 2) return null;
    const span = pair.map((y) => yearLabel(y.academic_year)).join(' → ');
    return pair.some((y) => y.is_provisional) ? `${span} · ${t('provisional')}` : span;
});

// Tile values are pre-formatted text; U+2066..U+2069 isolate the digits and
// slash so they don't re-order under the Arabic UI (same trick as MembersTab).
const isolate = (text) => `⁦${text}⁩`;
const latestDisplay = computed(() => (latest.value ? isolate(`${fmt(latest.value.record.gpa)} / ${latest.value.scale}`) : null));
// Pass/fail and up/down keep their colour (and an icon, so it is not colour-only).
const latestPasses = computed(() => (latest.value ? passes(latest.value.record.gpa, latest.value.scale) : null));
const latestTone = computed(() => (latestPasses.value === null ? 'neutral' : latestPasses.value ? 'positive' : 'negative'));
const changeTone = computed(() => (!yearChange.value ? 'neutral' : yearChange.value > 0 ? 'positive' : 'negative'));
const changeIcon = computed(() => (!yearChange.value ? 'dot' : yearChange.value > 0 ? 'upload' : 'download'));
const averageDisplay = computed(() => (currentAverage.value ? isolate(`${fmt(currentAverage.value.average)} / ${currentAverage.value.scale}`) : null));
const averageMeta = computed(() => (currentAverage.value
    ? [yearLabel(currentAverage.value.academic_year), currentAverage.value.is_provisional ? t('provisional') : null].filter(Boolean).join(' · ')
    : null));
const changeDisplay = computed(() => {
    if (yearChange.value === null) return null;
    const v = yearChange.value;
    const body = v > 0 ? `▲ +${v.toFixed(2)}` : v < 0 ? `▼ ${Math.abs(v).toFixed(2)}` : '0.00';
    return isolate(`${body} / 20`);
});

const chartData = computed(() => {
    themeVersion.value; // recolour on theme toggle
    return {
    labels: averaged.value.map((y) => yearLabel(y.academic_year)),
    datasets: [
        { ...lineDataset(t('year_average'), averaged.value.map((y) => Number(percent(y).toFixed(1))), 0), pointRadius: 3 },
        {
            label: t('pass_mark'),
            data: averaged.value.map(() => 50),
            borderColor: mutedInk(),
            borderDash: [6, 4],
            borderWidth: 1,
            pointRadius: 0,
            pointHoverRadius: 0,
            fill: false,
        },
    ],
    };
});

const chartOptions = computed(() => {
    themeVersion.value;
    const options = baseOptions({ rtl: rtl.value });
    // Points sit half a step in from each edge, so the first and last year
    // labels ("2023/2024") are not clipped at the chart border.
    options.scales.x = { ...options.scales.x, offset: true };
    options.scales.y = {
        ...options.scales.y,
        min: 0,
        max: 100,
        ticks: { ...options.scales.y.ticks, stepSize: 25, callback: (v) => `${v}%` },
    };
    return options;
});

const CERTIFICATE_CLASSES = {
    excellence: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/15 dark:text-emerald-300',
    congratulations: 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/15 dark:text-sky-300',
    encouragement: 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-300',
    honor_roll: 'bg-violet-50 text-violet-700 ring-violet-600/20 dark:bg-violet-500/15 dark:text-violet-300',
};

// --- grade modal (add / edit / delete a trimester) ---
const gradeOpen = ref(false);
const gradePreset = ref({});
function openAdd(academicYear = null, period = null) {
    gradePreset.value = { academicYear, period };
    gradeOpen.value = true;
}
const canEdit = computed(() => can('players', 'edit'));
function openEdit(year, record) {
    if (!canEdit.value) return;
    gradePreset.value = { record: { ...record, academic_year: year.academic_year } };
    gradeOpen.value = true;
}

// --- school year: edit info / delete ---
const yearOpen = ref(false);
const editingYear = ref(null);
function openYear(year) {
    editingYear.value = year;
    yearOpen.value = true;
}

const removingYearId = ref(null);
const removingYear = ref(false);
function confirmRemoveYear() {
    removingYear.value = true;
    router.delete(route('players.academic-years.destroy', [props.player.id, removingYearId.value]), {
        preserveScroll: true,
        onSuccess: () => { removingYearId.value = null; },
        onFinish: () => { removingYear.value = false; },
    });
}

const th = 'px-3 py-3 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400';
const gradeClass = (grade, scale) => (passes(grade, scale) ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400');
</script>

<template>
    <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 dark:border-slate-800 px-5 py-4">
            <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('academic_progress') }}</h3>
            <div class="flex items-center gap-2">
                <IconButton :href="route('players.academic-report', branchId ? { player: player.id, branch: branchId } : player.id)" external target="_blank" icon="print" :label="t('print_academic_report')" size="sm" />
                <IconButton v-if="can('players', 'add')" icon="plus" :label="t('add_gpa')" variant="primary" size="sm" @click="openAdd()" />
            </div>
        </div>

        <div v-if="currentSchool || hasRecords" class="space-y-5 px-5 py-4">
            <p v-if="currentSchool" class="text-sm">
                <span class="text-slate-500 dark:text-slate-400">{{ t('current_school') }}:</span>
                <span class="ms-1 font-medium text-slate-900 dark:text-slate-100">{{ currentSchool }}</span>
            </p>

            <div v-if="hasRecords" class="grid gap-3 sm:grid-cols-3">
                <StatTile :label="t('latest_gpa')" :value="latestDisplay" format="text" :tone="latestTone" :icon="latestPasses === false ? 'alert' : 'check'" />
                <StatTile :label="t('year_average')" :value="averageDisplay" format="text" tone="neutral" :meta="averageMeta" />
                <StatTile :label="t('year_change')" :value="changeDisplay" format="text" :tone="changeTone" :icon="changeIcon" :meta="changeMeta" />
            </div>

            <div v-if="averaged.length >= 2" class="h-64">
                <Line :data="chartData" :options="chartOptions" />
            </div>
        </div>

        <div v-if="!years.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_gpa_records') }}</div>
        <!-- Phones: one card per school year (PhoneCardList), the trimesters as a 3-cell strip -->
        <PhoneCardList v-else-if="isPhone" bare class="border-t border-slate-100 dark:border-slate-800" :items="rows" :item-key="(r) => r.year.id">
            <template #title="{ item }"><bdi dir="ltr" class="tabular-nums">{{ yearLabel(item.year.academic_year) }}</bdi></template>
            <template #meta="{ item }">
                <span v-if="item.year.education_level">{{ t(`education_level_${item.year.education_level}`) }}</span>
                <span v-if="item.year.institution_label">{{ item.year.institution_label }}</span>
                <span v-if="item.year.field_of_study">{{ item.year.field_of_study }}</span>
            </template>
            <template #aside="{ item }">
                <template v-if="hasAverage(item.year)">
                    <bdi dir="ltr" class="tabular-nums" :class="gradeClass(item.year.average, item.year.scale)">
                        {{ fmt(item.year.average) }}<span class="text-xs font-normal text-slate-400"> / {{ item.year.scale }}</span>
                    </bdi>
                    <span v-if="item.year.is_provisional" class="block text-end text-[10px] font-medium text-amber-600 dark:text-amber-400">{{ t('provisional') }}</span>
                </template>
                <span v-else class="font-normal text-slate-400">—</span>
            </template>
            <template #actions="{ item }">
                <IconButton v-if="can('players', 'edit')" icon="pencil" :label="t('edit_year')" plain size="sm" icon-only @click="openYear(item.year)" />
                <IconButton v-if="can('players', 'delete')" icon="trash" :label="t('delete_year')" variant="danger" plain size="sm" icon-only @click="removingYearId = item.year.id" />
            </template>
            <template #below="{ item }">
                <div class="grid grid-cols-3 gap-1.5">
                    <div v-for="cell in item.cells" :key="cell.period" class="flex flex-col items-center gap-0.5 rounded-lg bg-slate-50 px-1 py-1.5 text-center dark:bg-slate-800/60">
                        <span class="text-[10px] font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t(`period_${cell.period}`) }}</span>
                        <component :is="canEdit ? 'button' : 'div'" v-if="cell.record" :type="canEdit ? 'button' : undefined"
                            :title="cell.record.remark || undefined"
                            class="flex w-full flex-col items-center gap-1 rounded-lg px-1 py-0.5"
                            :class="{ 'hover:bg-white dark:hover:bg-slate-700': canEdit }"
                            @click="openEdit(item.year, cell.record)">
                            <bdi dir="ltr" class="text-sm font-semibold tabular-nums" :class="gradeClass(cell.record.gpa, item.year.scale)">
                                {{ fmt(cell.record.gpa) }}<span class="text-xs font-normal text-slate-400"> / {{ item.year.scale }}</span>
                            </bdi>
                            <span v-if="cell.record.certificate"
                                class="rounded-full px-2 py-0.5 text-[10px] font-semibold leading-tight ring-1 ring-inset"
                                :class="CERTIFICATE_CLASSES[cell.record.certificate]">{{ t(`certificate_short_${cell.record.certificate}`) }}</span>
                        </component>
                        <IconButton v-else-if="can('players', 'add')" icon="plus" :label="t('add_gpa')" plain size="sm" icon-only
                            class="border border-dashed border-slate-300 dark:border-slate-700"
                            @click="openAdd(item.year.academic_year, cell.period)" />
                        <span v-else class="text-sm text-slate-400">—</span>
                    </div>
                </div>
            </template>
        </PhoneCardList>
        <div v-else class="overflow-x-auto border-t border-slate-100 dark:border-slate-800">
            <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                <thead class="bg-slate-50 dark:bg-slate-950">
                    <tr>
                        <th :class="[th, 'text-start']">{{ t('academic_year') }}</th>
                        <th :class="[th, 'text-start']">{{ t('education_level') }}</th>
                        <th :class="[th, 'text-start']">{{ t('institution') }}</th>
                        <th :class="[th, 'text-start']">{{ t('field_of_study') }}</th>
                        <th v-for="p in PERIODS" :key="p" :class="[th, 'text-center']">{{ t(`period_${p}`) }}</th>
                        <th :class="[th, 'text-center']">{{ t('year_average') }}</th>
                        <th class="px-3 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <tr v-for="{ year: y, cells } in rows" :key="y.id" class="align-top">
                        <td class="whitespace-nowrap px-3 py-3 text-sm font-medium tabular-nums text-slate-700 dark:text-slate-200"><bdi dir="ltr">{{ yearLabel(y.academic_year) }}</bdi></td>
                        <td class="whitespace-nowrap px-3 py-3 text-sm text-slate-700 dark:text-slate-200">{{ y.education_level ? t(`education_level_${y.education_level}`) : '—' }}</td>
                        <td class="px-3 py-3 text-sm text-slate-600 dark:text-slate-300">{{ y.institution_label || '—' }}</td>
                        <td class="px-3 py-3 text-sm text-slate-600 dark:text-slate-300">{{ y.field_of_study || '—' }}</td>
                        <td v-for="cell in cells" :key="cell.period" class="px-2 py-2 text-center">
                            <component :is="canEdit ? 'button' : 'div'" v-if="cell.record" :type="canEdit ? 'button' : undefined"
                                :title="cell.record.remark || undefined"
                                class="flex w-full min-w-[6.5rem] flex-col items-center gap-1 rounded-lg px-2 py-1"
                                :class="{ 'hover:bg-slate-50 dark:hover:bg-slate-800': canEdit }"
                                @click="openEdit(y, cell.record)">
                                <bdi dir="ltr" class="text-sm font-semibold tabular-nums" :class="gradeClass(cell.record.gpa, y.scale)">
                                    {{ fmt(cell.record.gpa) }}<span class="text-xs font-normal text-slate-400"> / {{ y.scale }}</span>
                                </bdi>
                                <span v-if="cell.record.certificate"
                                    class="rounded-full px-2 py-0.5 text-[10px] font-semibold leading-tight ring-1 ring-inset"
                                    :class="CERTIFICATE_CLASSES[cell.record.certificate]">{{ t(`certificate_short_${cell.record.certificate}`) }}</span>
                            </component>
                            <IconButton v-else-if="can('players', 'add')" icon="plus" :label="t('add_gpa')" plain size="sm"
                                class="border border-dashed border-slate-300 dark:border-slate-700"
                                @click="openAdd(y.academic_year, cell.period)" />
                            <span v-else class="text-sm text-slate-400">—</span>
                        </td>
                        <td class="whitespace-nowrap px-3 py-3 text-center">
                            <template v-if="hasAverage(y)">
                                <bdi dir="ltr" class="text-sm font-semibold tabular-nums" :class="gradeClass(y.average, y.scale)">
                                    {{ fmt(y.average) }}<span class="text-xs font-normal text-slate-400"> / {{ y.scale }}</span>
                                </bdi>
                                <span v-if="y.is_provisional" class="mt-1 block text-[10px] font-medium text-amber-600 dark:text-amber-400">{{ t('provisional') }}</span>
                            </template>
                            <span v-else class="text-sm text-slate-400">—</span>
                        </td>
                        <td class="whitespace-nowrap px-3 py-3 text-end">
                            <div class="inline-flex items-center gap-1">
                                <IconButton v-if="can('players', 'edit')" icon="pencil" :label="t('edit_year')" plain size="sm" @click="openYear(y)" />
                                <IconButton v-if="can('players', 'delete')" icon="trash" :label="t('delete_year')" variant="danger" plain size="sm" @click="removingYearId = y.id" />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <AcademicGradeModal
            :show="gradeOpen"
            :player="player"
            :years="years"
            :certificate-thresholds="certificateThresholds"
            :preset="gradePreset"
            :current-school-year="currentSchoolYear"
            :institutions="institutionList"
            @close="gradeOpen = false"
            @institution-added="onInstitutionAdded"
        />
        <AcademicYearModal :show="yearOpen" :player="player" :year="editingYear" :years="years" :institutions="institutionList"
            @close="yearOpen = false" @institution-added="onInstitutionAdded" />
        <ConfirmModal
            :show="removingYearId !== null"
            :title="t('delete_year')"
            :message="t('delete_year_warning')"
            :busy="removingYear"
            @confirm="confirmRemoveYear"
            @cancel="removingYearId = null"
        />
    </div>
</template>
