<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DashboardFilterBar from '@/Components/Dashboard/DashboardFilterBar.vue';
import StatTile from '@/Components/Dashboard/StatTile.vue';
import IconButton from '@/Components/IconButton.vue';
import FinanceTab from '@/Pages/Dashboard/Partials/FinanceTab.vue';
import MembersTab from '@/Pages/Dashboard/Partials/MembersTab.vue';
import OperationsTab from '@/Pages/Dashboard/Partials/OperationsTab.vue';
import OverviewTab from '@/Pages/Dashboard/Partials/OverviewTab.vue';
import '@/lib/registerCharts';
import { visitOutcome } from '@/lib/visitOutcome';
import { useCan } from '@/Composables/useCan';

/**
 * The dashboard shell.
 *
 * Filters and the hero row stay put; only the tab below them changes. A tab's
 * data is fetched the first time it is opened and kept for the session, so
 * moving between tabs costs one request each rather than one per visit — and
 * the first paint never pays for the three tabs nobody is looking at.
 */
const props = defineProps({
    filters: { type: Object, required: true },
    branches: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({ overview: true }) },
    hero: { type: Array, default: () => [] },
    overview: { type: Object, default: null },
    finance: { type: Object, default: null },
    members: { type: Object, default: null },
    operations: { type: Object, default: null },
    // Status names and colours for the attendance card; null without attendance/view.
    attendanceCodes: { type: Object, default: null },
});

const { can: canDo } = useCan();

const { t, locale } = useI18n();

const rtl = computed(() => locale.value === 'ar');

const activeTab = ref(props.filters.tab ?? 'overview');
const loadingTab = ref(false);
// The tab whose last fetch (or a filter reload while it was open) failed.
const tabError = ref(null);

// Tabs already fetched this session. The server is the source of truth for the
// data; this only avoids asking twice for something that has not changed.
const loaded = reactive({ overview: props.overview !== null });

const TABS = ['overview', 'finance', 'members', 'operations'];

const visibleTabs = computed(() => TABS.filter((tab) => props.can[tab] !== false));

function selectTab(tab) {
    if (tab === activeTab.value) return;
    activeTab.value = tab;

    if (loaded[tab]) {
        // Nothing to load; this also supersedes any fetch still in flight.
        loadingTab.value = false;
        if (tabError.value === tab) tabError.value = null;
        // Keep the URL honest even when nothing needs fetching.
        router.get(route('dashboard'), { ...queryFromFilters(), tab }, {
            only: ['filters'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            showProgress: false,
        });

        return;
    }

    fetchTab(tab, ['filters', tab]);
}

function fetchTab(tab, only) {
    // Inertia has no per-visit exception hook, so "finished without success"
    // is the failure signal. onFinish also runs after a cancel/interrupt: that
    // visit was superseded, so it is not a failure and the newer one owns the busy state.
    let ok = false;
    loadingTab.value = true;
    router.get(route('dashboard'), { ...queryFromFilters(), tab }, {
        only,
        preserveState: true,
        preserveScroll: true,
        replace: true,
        showProgress: false,
        onSuccess: () => {
            ok = true;
            loaded[tab] = true;
            if (tabError.value === tab) tabError.value = null;
        },
        onFinish: (visit) => {
            const outcome = visitOutcome(visit, ok);
            if (outcome === 'superseded') return;
            loadingTab.value = false;
            if (outcome === 'failed') tabError.value = tab;
        },
    });
}

function retry() {
    const tab = activeTab.value;
    loaded[tab] = false;
    fetchTab(tab, ['filters', 'hero', tab]);
}

function queryFromFilters() {
    return {
        range: props.filters.range,
        branch: props.filters.branch || undefined,
        compare: props.filters.compare ? 1 : 0,
    };
}

// A filter change invalidates every tab that was fetched under the old one.
watch(
    () => [props.filters.range, props.filters.branch, props.filters.compare],
    () => {
        tabError.value = null;
        Object.keys(loaded).forEach((tab) => {
            loaded[tab] = tab === activeTab.value;
        });
    },
);

/** Presentation for each hero tile. The server names the tile; this dresses it. */
const TILE_STYLE = {
    members: { icon: 'players', tone: 'primary' },
    collection_rate: { icon: 'check', tone: 'positive' },
    net_cash_flow: { icon: 'money', tone: 'primary' },
    outstanding_debt: { icon: 'alert', tone: 'warning' },
    equipment_on_loan: { icon: 'box', tone: 'neutral' },
    treasury: { icon: 'money', tone: 'positive' },
};

const periodLabel = computed(() => t(`dashboard.vs_${props.filters.range}`));

const heroTiles = computed(() => props.hero.map((tile) => ({
    ...tile,
    label: t(`dashboard.kpi_${tile.key}`),
    icon: TILE_STYLE[tile.key]?.icon ?? 'dot',
    tone: TILE_STYLE[tile.key]?.tone ?? 'primary',
    meta: tile.meta?.overdue ? t('dashboard.overdue_count', { count: tile.meta.overdue }) : null,
})));
</script>

<template>
    <Head :title="t('dashboard')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex w-full flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-lg font-semibold tracking-tight text-foreground">{{ t('dashboard') }}</h1>
                    <p class="hidden text-xs text-muted-foreground sm:block">{{ t('dashboard.subtitle') }}</p>
                </div>

                <div class="flex items-center gap-2">
                    <DashboardFilterBar
                        :filters="filters"
                        :branches="branches"
                        :active-tab="activeTab"
                        :loading="loadingTab"
                        @loading="(v) => (loadingTab = v)"
                        @failed="(tab) => (tabError = tab)"
                    />
                    <IconButton v-if="canDo('finance', 'view')" :href="route('reports.financial')" external target="_blank" rel="noopener noreferrer" icon="document" :label="t('export.format.pdf')" />
                </div>
            </div>
        </template>

        <div class="space-y-6">
            <section
                class="grid gap-4 sm:grid-cols-2"
                :class="heroTiles.length > 2 ? 'lg:grid-cols-3 xl:grid-cols-6' : ''"
                :aria-label="t('dashboard.key_figures')"
            >
                <StatTile
                    v-for="tile in heroTiles"
                    :key="tile.key"
                    :label="tile.label"
                    :value="tile.value"
                    :format="tile.format"
                    :delta="tile.delta"
                    :spark="tile.spark"
                    :icon="tile.icon"
                    :tone="tile.tone"
                    :meta="tile.meta"
                    :period-label="periodLabel"
                />
            </section>

            <div class="border-b border-border/70">
                <nav class="-mb-px flex gap-1 overflow-x-auto" :aria-label="t('dashboard.sections')">
                    <button
                        v-for="tab in visibleTabs"
                        :key="tab"
                        type="button"
                        class="whitespace-nowrap border-b-2 px-4 py-2.5 text-sm font-medium transition-colors"
                        :class="activeTab === tab
                            ? 'border-primary text-primary dark:text-primary-300'
                            : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'"
                        :aria-current="activeTab === tab ? 'page' : undefined"
                        @click="selectTab(tab)"
                    >
                        {{ t(`dashboard.tab_${tab}`) }}
                    </button>
                </nav>
            </div>

            <div v-if="tabError === activeTab" role="alert" class="flex flex-col items-center gap-3 rounded-xl border border-border/70 px-5 py-8 text-sm text-muted-foreground">
                <p>{{ t('stats.load_failed') }}</p>
                <IconButton icon="refresh" :label="t('stats.retry')" size="sm" @click="retry" />
            </div>

            <!-- A failed, never-loaded tab shows only the alert, not a tab stuck loading. -->
            <template v-if="!(tabError === activeTab && !loaded[activeTab])">
                <OverviewTab v-if="activeTab === 'overview'" :data="overview" :loading="loadingTab" :rtl="rtl" />
                <FinanceTab v-else-if="activeTab === 'finance'" :data="finance" :loading="loadingTab" :rtl="rtl" :period-label="periodLabel" />
                <MembersTab v-else-if="activeTab === 'members'" :data="members" :loading="loadingTab" :rtl="rtl" :branch-id="filters.branch" />
                <OperationsTab v-else :data="operations" :loading="loadingTab" :rtl="rtl" />
            </template>
        </div>
    </AuthenticatedLayout>
</template>
