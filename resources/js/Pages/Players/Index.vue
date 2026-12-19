<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import StatStrip from '@/Components/Dashboard/StatStrip.vue';
import Pagination from '@/Components/Pagination.vue';
import FilterBar from '@/Components/FilterBar.vue';
import SearchInput from '@/Components/SearchInput.vue';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ref, watch, computed } from 'vue';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useCan } from '@/Composables/useCan';
import { useBulkSelection } from '@/Composables/useBulkSelection';
import { asList, useListFilters } from '@/Composables/useListFilters';
import BulkEditModal from '@/Components/BulkEditModal.vue';
import StatBars from '@/Components/StatBars.vue';
import Dropdown from '@/Components/Dropdown.vue';
import ExportMenu from '@/Components/ExportMenu.vue';
import MenuButton from '@/Components/MenuButton.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
import PageActions from '@/Components/PageActions.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import AcademicResultsPrint from '@/Pages/Players/Partials/AcademicResultsPrint.vue';
import CompletionBar from '@/Components/Stats/CompletionBar.vue';
import { completionBarProps } from '@/lib/completion';
import { sportLabeller } from '@/lib/sportLabels';
import { PLAYER_FILTERS_KEY, savedPlayerFilters } from '@/lib/playerListFilters';
import { FAMILY_FILTERS, familyFilterKey } from '@/lib/familySituation';

const { t } = useI18n();
const isPhone = useIsPhone();
const { formatMoney } = useFormatMoney();
const { can } = useCan();

const props = defineProps({
    strip: { type: Array, default: () => [] },
    // Finance → view: without it the server sends no debt, and the page shows none.
    canSeeMoney: { type: Boolean, default: false },
    players: Object,
    categories: Array,
    branches: { type: Array, default: () => [] },
    positions: { type: Array, default: () => [] },
    playerStatuses: { type: Array, default: () => [] },
    categoryStats: { type: Array, default: () => [] },
    statusStats: { type: Array, default: () => [] },
    positionStats: { type: Array, default: () => [] },
    ageStats: { type: Array, default: () => [] },
    familyStats: { type: Array, default: () => [] },
    familyNames: { type: Array, default: () => [] },
    documentTypes: { type: Array, default: () => [] },
    documentStats: { type: Object, default: null },
    filters: Object,
    currentSchoolYear: { type: Number, default: null },
});

const search = ref(props.filters?.search || '');
// Every select filter is a list (multi-select): a row matches any checked
// value, and the filters combine with AND. An empty list = no filter.
const lastnameFilter = ref(asList(props.filters?.lastname));
// The backend filters on `category_id` — the param must match or the filter is a no-op.
const categoryFilter = ref(asList(props.filters?.category_id));

// No status checked = every status except "Left the club" (server default).
const statusFilter = ref(asList(props.filters?.status));
const positionFilter = ref(asList(props.filters?.position_id));
const branchFilter = ref(asList(props.filters?.branch_id));
const ageFilter = ref(asList(props.filters?.age));
const bloodGroupFilter = ref(asList(props.filters?.blood_group));
const academicFilter = ref(asList(props.filters?.academic));
const certificateFilter = ref(asList(props.filters?.certificate));
// orphan_father | orphan_mother | orphan | parents_apart, mixable.
const familySituationFilter = ref(asList(props.filters?.family_situation));
// missing | expiring | missing-<typeId>, mixable.
const documentsFilter = ref(asList(props.filters?.documents));
// Active vs Archived view. Backend defaults to active when no `archived` param.
const archivedView = ref(!!Number(props.filters?.archived));
// Page size; empty means the server default (25).
const perPage = ref(props.filters?.per_page || '');

// The stats follow the filters too; the lookup lists never do, so they stay out
// of the reload.
const { params: filterParams, loading: filtering } = useListFilters('players.index', () => ({
    search: search.value,
    lastname: lastnameFilter.value,
    category_id: categoryFilter.value,
    status: statusFilter.value,
    position_id: positionFilter.value,
    branch_id: branchFilter.value,
    age: ageFilter.value,
    blood_group: bloodGroupFilter.value,
    academic: academicFilter.value,
    certificate: certificateFilter.value,
    family_situation: familySituationFilter.value,
    documents: documentsFilter.value,
    archived: archivedView.value ? 1 : undefined,
    per_page: perPage.value,
}), {
    only: ['players', 'filters', 'categoryStats', 'statusStats', 'positionStats', 'ageStats', 'familyStats', 'documentStats'],
    // Typing a search reloads the rows only; the charts follow once it pauses.
    quick: { params: ['search'], only: ['players', 'filters'], settle: 800 },
});

// A filter reload changes the height of the charts above the filter bar, which
// would slide the bar (and the box being typed in) up or down the screen.
// Measure it before the new rows are drawn and scroll back by the difference.
// 'instant' because the page scrolls smoothly by default (app.css).
const filterBar = ref(null);
let filterBarTop = null;
watch(() => props.players, () => {
    filterBarTop = filterBar.value?.getBoundingClientRect().top ?? null;
}, { flush: 'pre' });
watch(() => props.players, () => {
    const top = filterBar.value?.getBoundingClientRect().top;
    if (filterBarTop === null || top === undefined) return;
    const shift = top - filterBarTop;
    if (Math.abs(shift) >= 1) window.scrollBy({ top: shift, behavior: 'instant' });
}, { flush: 'post' });

// --- Remembered filters ---
// The filters stick until the user clears them, even after leaving the page or
// restarting the app. A visit with its own query string (a dashboard drill-down,
// a bookmark) wins; a bare visit (the sidebar link) restores the last filters.
// An Inertia visit already asks for them (rememberedFilterOptions, app.js);
// for a full page load, setting the refs here, before the first render, lets
// useListFilters' watcher reload the list with them.
const FILTERS_KEY = PLAYER_FILTERS_KEY;
const listFilterRefs = {
    lastname: lastnameFilter, category_id: categoryFilter, status: statusFilter, position_id: positionFilter,
    branch_id: branchFilter, age: ageFilter, blood_group: bloodGroupFilter, academic: academicFilter,
    certificate: certificateFilter, documents: documentsFilter, family_situation: familySituationFilter,
};

if (!window.location.search) {
    const saved = savedPlayerFilters();
    if (saved) {
        if (typeof saved.search === 'string') search.value = saved.search;
        // Lists, or a single value saved before filters took several.
        for (const [key, r] of Object.entries(listFilterRefs)) {
            if (saved[key] !== undefined) r.value = asList(saved[key]);
        }
        if (saved.archived) archivedView.value = true;
        if (saved.per_page) perPage.value = String(saved.per_page);
    }
}

watch(filterParams, (params) => {
    try {
        if (Object.keys(params).length) localStorage.setItem(FILTERS_KEY, JSON.stringify(params));
        else localStorage.removeItem(FILTERS_KEY);
    } catch { /* storage unavailable: filters just aren't remembered */ }
}, { immediate: true });

// Page size is a view preference, not a filter: it does not light up "clear".
const hasActiveFilters = computed(() => Object.keys(filterParams.value).some((k) => k !== 'per_page'));

// Filters behind the phone "Filters (n)" button (search stays outside).
const activeFilterCount = computed(() => [
    categoryFilter.value, branchFilter.value, lastnameFilter.value, statusFilter.value,
    bloodGroupFilter.value, academicFilter.value, certificateFilter.value, documentsFilter.value,
    familySituationFilter.value,
].filter((value) => Array.isArray(value) && value.length > 0).length);

function clearFilters() {
    search.value = '';
    for (const r of Object.values(listFilterRefs)) r.value = [];
    archivedView.value = false;
}

// The board table and the academic printout are per category: offered with
// that category only when exactly one is checked.
const singleCategory = computed(() => (categoryFilter.value.length === 1 ? categoryFilter.value[0] : ''));

// Options of the select filters.
const branchOptions = computed(() => props.branches.map((b) => ({ value: b.id, label: b.localized_name || b.name })));
// "none" = players with no status at all; mixable with the statuses.
const statusOptions = computed(() => [
    ...props.playerStatuses.map((s) => ({ value: s.id, label: s.localized_name || s.name })),
    { value: 'none', label: t('filter.no_status') },
]);
const leftStatus = computed(() => props.playerStatuses.find((s) => s.code === 'left') || null);
const statusPlaceholder = computed(() => (leftStatus.value
    ? t('filter.status_all_but_left', { name: leftStatus.value.localized_name || leftStatus.value.name })
    : t('all_statuses')));
const academicOptions = computed(() => ['at_risk', 'good', 'none'].map((v) => ({ value: v, label: t(`academic_${v}`) })));
const certificateOptions = computed(() => ['excellence', 'congratulations', 'encouragement', 'honor_roll']
    .map((v) => ({ value: v, label: t(`certificate_${v}`) })));
const familySituationOptions = computed(() => FAMILY_FILTERS.map((v) => ({ value: v, label: t(familyFilterKey(v)) })));
const documentOptions = computed(() => [
    { value: 'missing', label: t('doc_filter_missing') },
    { value: 'expiring', label: t('doc_filter_expiring') },
    ...props.documentTypes.map((dt) => ({ value: `missing-${dt.id}`, label: dt.localized_name || dt.name, group: t('doc_filter_missing_type') })),
]);

const exportHref = computed(() => route('players.export', filterParams.value));
// The same filters as the export, printed as an A4 list (PDF).
const printListHref = computed(() => route('players.print-list', filterParams.value));
// The same list as an A4 sheet of each player's missing documents (documents → view).
const printDocumentsHref = computed(() => route('players.print-documents', filterParams.value));

// The print menu: every printout of the page behind one toolbar button. The
// category table needs exactly one category: listed greyed with the reason
// otherwise, so it is never a mystery where it went.
const academicPrint = ref(null);
const withFormat = (href, format) => {
    const url = new URL(href, window.location.origin);
    url.searchParams.set('format', format);
    return url.pathname + url.search;
};
const printItems = computed(() => {
    const boardHref = singleCategory.value ? route('players.board-table', { category_id: singleCategory.value }) : null;
    return [
        { key: 'list', icon: 'players', label: t('print_menu.list'), hint: t('print_menu.filtered_hint'), href: printListHref.value, target: '_blank' },
        can('documents', 'view')
            ? { key: 'documents', icon: 'clipboard', label: t('print_menu.documents'), hint: t('print_menu.filtered_hint'), href: printDocumentsHref.value, target: '_blank' }
            : null,
        {
            key: 'board',
            icon: 'categories',
            label: t('print_board_table'),
            hint: t('print_menu.board_hint'),
            disabled: !boardHref,
            disabledHint: t('print_menu.board_needs_category'),
            href: boardHref ? withFormat(boardHref, 'pdf') : null,
            target: '_blank',
            formats: boardHref
                ? ['xlsx', 'csv'].map((format) => ({ key: format, label: t(`print_menu.format_${format}`), href: withFormat(boardHref, format), download: true }))
                : null,
        },
        { key: 'academic', icon: 'star', label: `${t('print_menu.academic')}…`, hint: t('print_academic_results_hint'), onClick: () => academicPrint.value?.open() },
    ];
});

// The strip's "missing" link: the current list, narrowed to players missing a
// document. It replaces the documents filter, which would widen a narrower
// list (and its values OR together), so with a documents filter on there is
// no link and the count shows on its own.
const documentMissingHref = computed(() => (props.documentStats?.missing && !documentsFilter.value.length
    ? route('players.index', { ...filterParams.value, documents: ['missing'] })
    : null));

// Secondary header actions: shown inline on wide screens, folded into a
// "more" menu below xl so the fixed-height header never overflows. Template
// and export are format menus (ExportMenu) and sit in the toolbar instead.
const secondaryActions = computed(() => [
    { key: 'import', label: t('import'), icon: 'upload', onClick: () => { showImport.value = true; } },
    ...(can('players', 'edit') ? [{ key: 'join-dates', label: t('join_dates_queue'), icon: 'calendar', onClick: () => router.visit(route('players.join-dates.index')) }] : []),
    ...(can('players', 'merge') ? [{ key: 'duplicates', label: t('dup.find'), icon: 'copy', onClick: () => router.visit(route('players.duplicates.index')) }] : []),
]);

// Distribution panels: map each stat source to the stat cards' {key, label, count}.
const categoryChips = computed(() => props.categoryStats.map((s) => {
    const category = props.categories.find((c) => c.id === s.category_id);
    return { key: s.category_id ?? '', label: category ? categoryLabel.value(category) : (s.name || t('uncategorized')), count: s.count };
}));
const statusChips = computed(() => props.statusStats.map((s) => ({
    key: s.status_id ?? 'none', label: s.status_id ? s.name : t('filter.no_status'), count: s.count,
})));
// Two sports may share a position name; those get " · Sport" appended.
const positionLabel = computed(() => sportLabeller(props.positions));
const positionChips = computed(() => props.positionStats.map((s) => {
    const position = props.positions.find((p) => p.id === s.position_id);
    return { key: s.position_id ?? '', label: position ? positionLabel.value(position) : (s.name || t('unassigned')), count: s.count };
}));
// Two sports may share a category name; those get " · Sport" appended too.
const categoryLabel = computed(() => sportLabeller(props.categories, (c) => c.localized_name || c.name));
const categoryOptions = computed(() => props.categories.map((c) => ({ value: c.id, label: categoryLabel.value(c) })));
const bloodGroups = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
const ageLabel = (bucket) => (bucket === 'u10' ? '< 10' : bucket === 'unknown' ? t('unknown') : bucket);
const ageChips = computed(() => props.ageStats.map((s) => ({
    key: s.bucket, label: ageLabel(s.bucket), count: s.count,
})));

// Biggest families; the trailing "others" slice completes the total but can't filter.
const familyChips = computed(() => props.familyStats.map((s) => (s.others
    ? { key: '__others', label: t('other'), count: s.count, static: true }
    : { key: s.name, label: s.name, count: s.count })));
const familyOptions = computed(() => props.familyNames.map((f) => ({
    value: f.name, label: `${f.name} (${f.count})`,
})));


// The statistics fold away so the list can sit at the top; remembered across visits.
const statsOpen = ref(localStorage.getItem('players.stats') !== 'closed');
watch(statsOpen, (open) => localStorage.setItem('players.stats', open ? 'open' : 'closed'));

// List/grid view toggle, remembered across visits.
const view = ref(localStorage.getItem('players.view') || 'list');
watch(view, (v) => localStorage.setItem('players.view', v));

const showImport = ref(false);
const importForm = useForm({ file: null });

// The server reads both .xlsx and .csv, so the picked file is posted as is.
function onImportFile(e) {
    importForm.clearErrors();
    importForm.file = e.target.files?.[0] ?? null;
}

function submitImport() {
    importForm.post(route('players.import.store'), {
        forceFormData: true,
        onSuccess: () => { showImport.value = false; importForm.reset(); },
    });
}

// --- Row selection (list view) ---
// filterParams is the reset signal: when the filters change the rows are
// replaced, so a carried-over selection would act on off-screen players.
const { selected, allSelected, toggleAll, toggleOne, clear: clearSelection } =
    useBulkSelection(computed(() => props.players.data), filterParams);

// --- Single-row actions (confirm-gated) ---
const archiveId = ref(null);
const restoreId = ref(null);
const forceId = ref(null);
const opts = { preserveScroll: true, onSuccess: () => clearSelection() };

function doArchive() { const id = archiveId.value; archiveId.value = null; router.delete(route('players.destroy', id), opts); }
function doRestore() { const id = restoreId.value; restoreId.value = null; router.put(route('players.restore', id), {}, opts); }
function doForce() { const id = forceId.value; forceId.value = null; router.delete(route('players.forceDelete', id), opts); }

// --- Bulk edit ---
const showBulkEdit = ref(false);

// Only fields backed by a real lookup are offered; the backend enforces the
// same allow-list, this just builds the controls.
const bulkFields = computed(() => [
    {
        key: 'category_id',
        label: t('category'),
        options: props.categories.map((c) => ({ value: c.id, label: categoryLabel.value(c) })),
    },
    {
        key: 'position_id',
        label: t('position'),
        options: props.positions.map((p) => ({ value: p.id, label: positionLabel.value(p) })),
    },
    {
        key: 'status_id',
        label: t('membership_status'),
        options: props.playerStatuses.map((s) => ({ value: s.id, label: s.localized_name || s.name })),
        branchOptions: props.branches.map((b) => ({ value: b.id, label: b.localized_name || b.name })),
    },
    {
        key: 'branches',
        label: t('branch'),
        multiple: true,
        needsJoinDate: true,
        options: props.branches.map((b) => ({ value: b.id, label: b.localized_name || b.name })),
    },
]);

// --- Bulk actions (confirm-gated) ---
const bulkAction = ref(null); // 'archive' | 'restore' | 'force'
const bulkMessage = computed(() => ({
    archive: t('confirm_bulk_archive', { count: selected.value.length }),
    restore: t('confirm_bulk_restore', { count: selected.value.length }),
    force: t('confirm_bulk_force_delete', { count: selected.value.length }),
}[bulkAction.value] || ''));
function runBulk() {
    const action = bulkAction.value;
    bulkAction.value = null;
    const routes = { archive: 'players.bulkArchive', restore: 'players.bulkRestore', force: 'players.bulkForceDelete' };
    router.post(route(routes[action]), { ids: selected.value }, opts);
}
</script>

<template>
    <Head :title="t('players')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-2 sm:gap-3">
                <h1 class="min-w-0 truncate text-lg font-bold text-slate-900 dark:text-slate-100 sm:text-xl">{{ t('players') }}</h1>
                <PageActions class="shrink-0">
                    <!-- Desktop: secondary actions inline on xl, folded into a menu below xl.
                         Phone (inside the ⋯ sheet): one row each. -->
                    <template v-if="isPhone">
                        <IconButton
                            v-for="action in secondaryActions"
                            :key="action.key"
                            :href="action.href || null"
                            external
                            :icon="action.icon"
                            :label="action.label"
                            @click="action.onClick?.()"
                        />
                    </template>
                    <template v-else>
                        <div class="hidden items-center gap-2 xl:flex">
                            <component
                                :is="action.href ? 'a' : 'button'"
                                v-for="action in secondaryActions"
                                :key="action.key"
                                :href="action.href"
                                :type="action.href ? undefined : 'button'"
                                :data-help="action.key === 'join-dates' ? 'join-dates-link' : null"
                                @click="action.onClick?.()"
                                class="inline-flex h-9 items-center gap-1.5 whitespace-nowrap rounded-lg border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 shadow-sm transition-colors hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-1 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800 dark:focus-visible:ring-offset-slate-900"
                            >
                                <Icon :name="action.icon" class="text-base" />
                                {{ action.label }}
                            </component>
                        </div>
                    </template>

                    <!-- Template and export: format menus, always in the toolbar -->
                    <ExportMenu :href="route('players.import.template')" :label="t('template')" icon="document" />
                    <ExportMenu :href="exportHref" :label="t('export')" />
                    <!-- Every printout of the page behind one button -->
                    <MenuButton icon="print" :label="t('print')" :items="printItems" data-help="players-print" />

                    <template v-if="!isPhone">
                        <Dropdown align="right" width="48" class="xl:hidden">
                            <template #trigger>
                                <button
                                    type="button"
                                    :aria-label="t('more_actions')"
                                    :title="t('more_actions')"
                                    aria-haspopup="menu"
                                    class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-300 bg-white text-lg text-slate-600 shadow-sm transition-colors hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-1 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800 dark:focus-visible:ring-offset-slate-900"
                                >
                                    <Icon name="more" />
                                </button>
                            </template>
                            <template #content>
                                <div role="menu">
                                    <component
                                        :is="action.href ? 'a' : 'button'"
                                        v-for="action in secondaryActions"
                                        :key="action.key"
                                        :href="action.href"
                                        :type="action.href ? undefined : 'button'"
                                        role="menuitem"
                                        @click="action.onClick?.()"
                                        class="flex w-full items-center gap-2.5 px-4 py-2.5 text-start text-sm text-slate-700 transition-colors hover:bg-slate-100 focus:bg-slate-100 focus:outline-none dark:text-slate-200 dark:hover:bg-slate-700 dark:focus:bg-slate-700"
                                    >
                                        <Icon :name="action.icon" class="text-base text-slate-400 dark:text-slate-400" />
                                        {{ action.label }}
                                    </component>
                                </div>
                            </template>
                        </Dropdown>
                    </template>

                    <template #primary>
                        <IconButton :href="route('players.create')" icon="plus" :label="t('new_player')" variant="primary" data-help="add-player" />
                    </template>
                </PageActions>
            </div>
        </template>

        <Link
            v-if="$page.props.categoryMovesCount > 0"
            :href="route('players.category-moves.index')"
            data-help="category-moves-banner"
            class="mb-4 flex items-center justify-between gap-3 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200 hover:bg-amber-100 dark:bg-amber-950/40 dark:text-amber-200 dark:ring-amber-900 dark:hover:bg-amber-950/60"
        >
            <span>{{ t('category_moves.banner', { count: $page.props.categoryMovesCount }, $page.props.categoryMovesCount) }}</span>
            <span class="font-semibold">{{ t('category_moves.review') }}</span>
        </Link>

        <StatStrip :tiles="strip || []" class="mb-4" />

        <div class="space-y-4">
            <!-- Distributions as ranked bars (count + % of the players listed); click a row to filter.
                 Two cards on the first wide row, three on the second: no empty cell.
                 A card emptied by a filter stays in place, so the search box below does not jump. -->
            <section class="space-y-3">
                <button type="button" @click="statsOpen = !statsOpen" :aria-expanded="statsOpen" aria-controls="player-stats"
                    class="inline-flex items-center gap-1.5 rounded-md text-sm font-semibold text-slate-600 transition-colors hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2 dark:text-slate-300 dark:hover:text-white dark:focus-visible:ring-offset-slate-950">
                    <Icon name="chevron" class="text-base transition-transform" :class="statsOpen ? '' : '-rotate-90 rtl:rotate-90'" />
                    {{ t('statistics') }}
                </button>
                <div v-if="statsOpen" id="player-stats" class="grid gap-4 md:grid-cols-2 xl:grid-cols-6">
                    <StatBars v-if="statusChips.length || hasActiveFilters" v-model="statusFilter" :title="t('by_status')" :stats="statusChips" class="xl:col-span-3" />
                    <StatBars v-if="categoryChips.length || hasActiveFilters" v-model="categoryFilter" :title="t('by_category')" :stats="categoryChips" :note="!branchFilter.length && branches.length > 1 ? t('chart_note.bars_can_exceed_total') : null" class="xl:col-span-3" />
                    <StatBars v-if="positionChips.length || hasActiveFilters" v-model="positionFilter" :title="t('by_position')" :stats="positionChips" class="xl:col-span-2" />
                    <StatBars v-if="ageChips.length || hasActiveFilters" v-model="ageFilter" :title="t('by_age')" :stats="ageChips" class="xl:col-span-2" />
                    <StatBars v-if="familyChips.length || hasActiveFilters" v-model="lastnameFilter" :title="t('by_family_name')" :stats="familyChips" class="md:col-span-2 xl:col-span-2" />
                </div>
            </section>

            <!-- Filters + view toggle -->
            <div ref="filterBar" class="flex flex-wrap items-center gap-3">
                <FilterBar :active-count="activeFilterCount" :can-clear="hasActiveFilters" @clear="clearFilters">
                    <template #search>
                        <div class="w-full sm:w-64">
                            <SearchInput v-model="search" :loading="filtering" :placeholder="t('search_for_member')" data-help="players-search" />
                        </div>
                    </template>
                    <MultiSelectFilter v-model="categoryFilter" data-help="players-category" :options="categoryOptions" :label="t('category')" :placeholder="t('all_categories')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-if="branches.length" v-model="branchFilter" :options="branchOptions" :label="t('branch')" :placeholder="t('all_branches')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="lastnameFilter" :options="familyOptions" :label="t('filter_by_lastname')" :placeholder="t('filter_by_lastname')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="statusFilter" :options="statusOptions" :label="t('status')" :placeholder="statusPlaceholder" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="bloodGroupFilter" :options="bloodGroups.map((g) => ({ value: g, label: g }))" :label="t('blood_group')" :placeholder="t('all_blood_groups')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="academicFilter" :options="academicOptions" :label="t('filter.studies')" :placeholder="t('academic_all')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="certificateFilter" :options="certificateOptions" :label="t('certificate')" :placeholder="t('certificate_filter_all')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="documentsFilter" :options="documentOptions" :label="t('documents')" :placeholder="t('doc_filter_all')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                    <MultiSelectFilter v-model="familySituationFilter" :options="familySituationOptions" :label="t('family.title')" :placeholder="t('family.filter_all')" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                </FilterBar>
                <IconButton v-if="hasActiveFilters && !isPhone" icon="filteroff" :label="t('clear_filters')" variant="danger" @click="clearFilters" />
                <!-- Toggles share a row on phones: status left, view right -->
                <div class="flex w-full items-center justify-between gap-3 sm:w-auto sm:flex-1">
                    <div class="inline-flex rounded-xl bg-slate-100 p-0.5 dark:bg-slate-800">
                        <button type="button" @click="archivedView = false" :aria-pressed="!archivedView" class="rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
                            :class="!archivedView ? 'bg-white text-slate-900 shadow-sm dark:bg-slate-700 dark:text-white' : 'text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 dark:text-slate-400'">{{ t('active') }}</button>
                        <button type="button" @click="archivedView = true" :aria-pressed="archivedView" class="rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
                            :class="archivedView ? 'bg-white text-slate-900 shadow-sm dark:bg-slate-700 dark:text-white' : 'text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 dark:text-slate-400'">{{ t('archived') }}</button>
                    </div>
                    <div v-if="!isPhone" class="inline-flex rounded-xl bg-slate-100 p-0.5 dark:bg-slate-800">
                        <IconButton icon="menu" :label="t('list_view')" variant="ghost" size="sm" :pressed="view === 'list'" @click="view = 'list'" />
                        <IconButton icon="dashboard" :label="t('grid_view')" variant="ghost" size="sm" :pressed="view === 'grid'" @click="view = 'grid'" />
                    </div>
                </div>
            </div>

            <!-- Results. While a filter is on they keep at least a screen of height: a
                 short result must not shorten the page and drag the scroll position up. -->
            <div class="space-y-4" :class="{ 'min-h-screen': hasActiveFilters }">
                <CompletionBar
                    v-if="documentStats"
                    v-bind="completionBarProps(documentStats)"
                    :links="{ missing: documentMissingHref }"
                    size="sm"
                />
                <!-- Bulk action bar (list view) -->
                <div v-if="(view === 'list' || isPhone) && selected.length" class="flex flex-wrap items-center gap-3 rounded-xl bg-primary-50 dark:bg-primary-900/20 px-4 py-2.5 ring-1 ring-primary-200 dark:ring-primary-800">
                    <span class="text-sm font-medium text-primary-800 dark:text-primary-200">{{ t('selected_count', { count: selected.length }) }}</span>
                    <div class="ms-auto flex flex-wrap items-center gap-2">
                        <IconButton v-if="!archivedView" icon="pencil" :label="t('bulk_edit')" variant="primary" @click="showBulkEdit = true" />
                        <IconButton v-if="!archivedView" icon="archive" :label="t('archive_selected')" @click="bulkAction = 'archive'" />
                        <IconButton v-if="archivedView" icon="restore" :label="t('restore_selected')" variant="success" @click="bulkAction = 'restore'" />
                        <IconButton v-if="archivedView" icon="trash" :label="t('delete_permanently_selected')" variant="danger" @click="bulkAction = 'force'" />
                    </div>
                </div>

                <!-- Phones: one card per player (replaces both list and grid) -->
                <div v-if="isPhone" class="space-y-3 transition-opacity" :class="{ 'opacity-60': filtering }" :aria-busy="filtering">
                    <ul class="divide-y divide-slate-100 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                        <li v-for="player in players.data" :key="player.id" class="flex gap-3 px-4 py-3"
                            :class="selected.includes(player.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''">
                            <input type="checkbox" :checked="selected.includes(player.id)" :aria-label="t('select_row')" @change="toggleOne(player.id)"
                                class="mt-3 h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                            <Link :href="route('players.show', player.id)" class="flex min-w-0 flex-1 items-start gap-3">
                                <img v-if="player.picture_url" :src="player.picture_url" :alt="player.firstname" loading="lazy" class="h-11 w-11 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                                <span v-else class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-base font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20">
                                    {{ (player.lastname || player.firstname || '?').charAt(0).toUpperCase() }}
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-semibold text-slate-900 dark:text-slate-100">{{ player.fullname || `${player.lastname} ${player.firstname}` }}</span>
                                    <span class="block truncate font-mono text-xs text-slate-500 dark:text-slate-400">{{ player.membership_id }}</span>
                                    <span class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                        <span>{{ player.category?.localized_name || player.category?.name || '-' }}</span>
                                        <Badge v-if="player.status" :label="player.status.localized_name || player.status.name" color="primary" />
                                        <Badge v-if="Number(player.missing_documents_count) > 0" :label="t('doc_missing_count', { count: Number(player.missing_documents_count) })" color="rose" />
                                    </span>
                                </span>
                            </Link>
                            <div class="flex shrink-0 flex-col items-end justify-between gap-1">
                                <span v-if="canSeeMoney" class="text-sm font-semibold tabular-nums" :class="player.total_debt > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">{{ formatMoney(player.total_debt || 0) }}</span>
                                <div class="flex items-center gap-1">
                                    <IconButton v-if="!player.archived" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="archiveId = player.id" />
                                    <IconButton v-if="player.archived" icon="restore" :label="t('restore')" variant="success" plain size="sm" @click="restoreId = player.id" />
                                    <IconButton v-if="player.archived" icon="trash" :label="t('delete_permanently')" variant="danger" plain size="sm" @click="forceId = player.id" />
                                </div>
                            </div>
                        </li>
                        <li v-if="!players.data.length" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</li>
                    </ul>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <label class="inline-flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                            <select v-model="perPage" class="rounded-lg border-slate-300 py-1 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900">
                                <option value="">25</option>
                                <option v-for="n in [50, 100, 200]" :key="n" :value="String(n)">{{ n }}</option>
                            </select>
                            {{ t('per_page') }}
                        </label>
                        <Pagination :links="players" />
                    </div>
                </div>

                <!-- Grid view -->
                <div v-else-if="view === 'grid'" class="space-y-4 transition-opacity" :class="{ 'opacity-60': filtering }" :aria-busy="filtering">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        <Link v-for="player in players.data" :key="player.id" :href="route('players.show', player.id)"
                            class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 transition-shadow hover:shadow-md dark:bg-slate-900 dark:ring-slate-800">
                            <div class="flex items-center gap-3">
                                <img v-if="player.picture_url" :src="player.picture_url" :alt="player.firstname" class="h-14 w-14 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                                <div v-else class="flex h-14 w-14 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-xl font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300">
                                    {{ (player.firstname || '?').charAt(0).toUpperCase() }}
                                </div>
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-bold text-slate-900 dark:text-slate-100">{{ player.fullname || `${player.lastname} ${player.firstname}` }}</p>
                                    <p class="truncate font-mono text-xs text-slate-400">{{ player.membership_id }}</p>
                                    <p class="truncate text-xs text-slate-500 dark:text-slate-400">{{ player.category?.localized_name || player.category?.name || '-' }}</p>
                                </div>
                            </div>
                            <div class="mt-3 flex items-center justify-between border-t border-slate-100 pt-2 text-xs dark:border-slate-800">
                                <Badge v-if="player.archived" :label="t('archived')" color="slate" />
                                <Badge v-else :label="t('active')" color="emerald" />
                                <span v-if="canSeeMoney" class="font-semibold" :class="player.total_debt > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">{{ formatMoney(player.total_debt || 0) }}</span>
                            </div>
                            <div class="mt-2 flex items-center justify-end gap-1">
                                <IconButton v-if="!player.archived" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click.prevent.stop="archiveId = player.id" />
                                <IconButton v-if="player.archived" icon="restore" :label="t('restore')" variant="success" plain size="sm" @click.prevent.stop="restoreId = player.id" />
                                <IconButton v-if="player.archived" icon="trash" :label="t('delete_permanently')" variant="danger" plain size="sm" @click.prevent.stop="forceId = player.id" />
                            </div>
                        </Link>
                    </div>
                    <p v-if="!players.data.length" class="py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</p>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <label class="inline-flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                            <select v-model="perPage" class="rounded-lg border-slate-300 py-1 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700">
                                <option value="">25</option>
                                <option v-for="n in [50, 100, 200]" :key="n" :value="String(n)">{{ n }}</option>
                            </select>
                            {{ t('per_page') }}
                        </label>
                        <Pagination :links="players" />
                    </div>
                </div>

                <!-- Table -->
                <div v-else :class="{ 'opacity-60': filtering }" :aria-busy="filtering" class="overflow-hidden transition-opacity rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                            <thead class="bg-slate-50 dark:bg-slate-950">
                                <tr>
                                    <!-- Column priority: the name cell always carries the membership ID
                                         (and, below xl, category + status; the sidebar opens at lg, so lg is narrower than md) so the table fits its
                                         container at every desktop width; overflow-x stays as a safety net. -->
                                    <th class="w-10 px-3 py-3">
                                        <input type="checkbox" :checked="allSelected" :aria-label="t('select_all')" @change="toggleAll" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                    </th>
                                    <th class="px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                                    <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('category') }}</th>
                                    <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('position') }}</th>
                                    <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('status') }}</th>
                                    <th class="px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('documents') }}</th>
                                    <th v-if="canSeeMoney" class="px-3 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('debt') }}</th>
                                    <th class="px-3 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400"><span class="sr-only">{{ t('actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <tr v-for="(player, index) in players.data" :key="player.id" class="hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors"
                                    :class="selected.includes(player.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''">
                                    <td class="px-3 py-3">
                                        <input type="checkbox" :checked="selected.includes(player.id)" :aria-label="t('select_row')" @change="toggleOne(player.id)" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                    </td>
                                    <td class="min-w-[14rem] px-3 py-3">
                                        <Link :href="route('players.show', player.id)" :data-help="index === 0 ? 'player-row-first' : null" class="group flex items-center gap-3">
                                            <img v-if="player.picture_url" :src="player.picture_url" :alt="player.firstname" loading="lazy" class="h-9 w-9 shrink-0 rounded-full object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                                            <span v-else class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary-50 text-sm font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20">
                                                {{ (player.lastname || player.firstname || '?').charAt(0).toUpperCase() }}
                                            </span>
                                            <span class="min-w-0">
                                                <span class="block text-sm font-medium leading-snug text-slate-900 group-hover:text-primary-600 dark:text-slate-100 dark:group-hover:text-primary-300">{{ player.fullname || `${player.lastname} ${player.firstname}` }}</span>
                                                <span class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500 dark:text-slate-400">
                                                    <span class="font-mono" dir="ltr">{{ player.membership_id }}</span>
                                                    <span class="xl:hidden">· {{ player.category?.localized_name || player.category?.name || '-' }}</span>
                                                    <Badge v-if="player.status" class="xl:hidden" :label="player.status.localized_name || player.status.name" color="primary" />
                                                </span>
                                            </span>
                                        </Link>
                                    </td>
                                    <td class="hidden whitespace-nowrap px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">{{ player.category?.localized_name || player.category?.name || '-' }}</td>
                                    <td class="hidden whitespace-nowrap px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">
                                        {{ player.position?.abbreviation || '-' }}
                                        <span v-if="player.other_positions?.length" class="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500 dark:bg-slate-800 dark:text-slate-400"
                                            :title="player.other_positions.map((p) => p.abbreviation).join(', ')">
                                            +{{ player.other_positions.length }}
                                        </span>
                                    </td>
                                    <td class="hidden whitespace-nowrap px-3 py-3 xl:table-cell">
                                        <!-- Membership status (منخرط/معتزل…); the active/archived split is the view toggle. -->
                                        <Badge v-if="player.status" :label="player.status.localized_name || player.status.name" color="primary" />
                                        <span v-else class="text-sm text-slate-400">-</span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3">
                                        <Badge v-if="Number(player.missing_documents_count) > 0" :label="t('doc_missing_count', { count: Number(player.missing_documents_count) })" color="rose" />
                                        <Icon v-else name="check" class="text-emerald-500 dark:text-emerald-400" :title="t('doc_complete')" />
                                    </td>
                                    <td v-if="canSeeMoney" class="whitespace-nowrap px-3 py-3 text-end text-sm font-semibold tabular-nums"
                                        :class="player.total_debt > 0 ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400'">
                                        {{ formatMoney(player.total_debt || 0) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3 text-end">
                                        <!-- icon-only: a name sliding open would widen the column and shift the whole table -->
                                        <div class="flex items-center justify-end gap-0.5">
                                            <IconButton :href="route('players.show', player.id)" icon="eye" :label="t('details')" variant="primary" plain size="sm" icon-only />
                                            <IconButton :href="route('players.edit', player.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                                            <IconButton v-if="!player.archived" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="archiveId = player.id" />
                                            <IconButton v-if="player.archived" icon="restore" :label="t('restore')" variant="success" plain size="sm" icon-only @click="restoreId = player.id" />
                                            <IconButton v-if="player.archived" icon="trash" :label="t('delete_permanently')" variant="danger" plain size="sm" icon-only @click="forceId = player.id" />
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!players.data.length">
                                    <td :colspan="canSeeMoney ? 8 : 7" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="px-4 py-2">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <label class="inline-flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                                <select v-model="perPage" class="rounded-lg border-slate-300 py-1 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700">
                                    <option value="">25</option>
                                    <option v-for="n in [50, 100, 200]" :key="n" :value="String(n)">{{ n }}</option>
                                </select>
                                {{ t('per_page') }}
                            </label>
                            <Pagination :links="players" />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Import modal -->
        <Teleport to="body">
            <div v-if="showImport" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showImport = false">
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('import_players') }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ t('import_players_hint') }}</p>
                    <form @submit.prevent="submitImport" class="mt-4 space-y-4">
                        <input
                            type="file"
                            accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                            @change="onImportFile"
                            required
                            class="w-full text-sm text-slate-600 dark:text-slate-300 file:me-4 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-primary-700 hover:file:bg-primary-100 dark:file:bg-primary-500/10 dark:file:text-primary-300 dark:hover:file:bg-primary-500/15"
                        />
                        <p v-if="importForm.errors.file" class="text-sm text-rose-600 dark:text-rose-400">{{ importForm.errors.file }}</p>
                        <div class="flex items-center justify-between gap-3 pt-2">
                            <ExportMenu :href="route('players.import.template')" :label="t('download_template')" align="left" />
                            <div class="flex gap-2">
                                <button type="button" @click="showImport = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                                <button type="submit" :disabled="importForm.processing || !importForm.file" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">{{ t('import') }}</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <ConfirmModal :show="!!archiveId" :message="t('confirm_archive_player')" @confirm="doArchive" @cancel="archiveId = null" />
        <ConfirmModal :show="!!restoreId" :message="t('confirm_restore_player')" @confirm="doRestore" @cancel="restoreId = null" />
        <ConfirmModal :show="!!forceId" :message="t('confirm_force_delete_player')" @confirm="doForce" @cancel="forceId = null" />
        <ConfirmModal :show="!!bulkAction" :message="bulkMessage" @confirm="runBulk" @cancel="bulkAction = null" />

        <BulkEditModal
            :show="showBulkEdit"
            :ids="selected"
            action="players.bulkUpdate"
            :fields="bulkFields"
            @close="showBulkEdit = false"
            @saved="clearSelection"
        />

        <!-- Opened from the print menu -->
        <AcademicResultsPrint ref="academicPrint" :categories="categories" :category-id="singleCategory" :current-school-year="currentSchoolYear" />
    </AuthenticatedLayout>
</template>
