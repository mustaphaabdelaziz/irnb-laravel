<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Badge from '@/Components/Badge.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ExportMenu from '@/Components/ExportMenu.vue';
import IconButton from '@/Components/IconButton.vue';
import PageActions from '@/Components/PageActions.vue';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import FilterBar from '@/Components/FilterBar.vue';
import StatTile from '@/Components/Dashboard/StatTile.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { ref, computed } from 'vue';
import { matchesWords, searchWords } from '@/lib/nameKey';
import { useStatusLabel } from '@/Composables/useStatusLabel';
import { paymentStatusColor } from '@/lib/statusLabels';
import TarificationResult from './Partials/TarificationResult.vue';
import { useCan } from '@/Composables/useCan';
import { useIsPhone } from '@/Composables/useIsPhone';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { forecast, subscriptionInput } from '@/lib/tarification';

const { t } = useI18n();
const { statusLabel } = useStatusLabel();
const { formatMoney } = useFormatMoney();
const isPhone = useIsPhone();

const props = defineProps({
    subscription: Object,
    playerSubscriptions: Array,
    categories: Array,
    playerStatuses: { type: Array, default: () => [] },
    availablePlayers: Array,
    outsidePlayers: { type: Array, default: null },
    stats: Object,
    tarification: { type: Object, default: null },
});

// "2025/2026", or the kind for a one-off charge that has no season.
const periodLabel = computed(() => props.subscription.year_label || t('subscription_kind_exceptional'));

// What each category actually pays, shown only when one of them overrides the default.
const categoryPrices = computed(() => {
    const cats = props.subscription.categories ?? [];
    if (!cats.some((c) => c.pivot?.amount_student != null || c.pivot?.amount_worker != null)) return [];
    return cats.map((c) => ({
        id: c.id,
        name: c.localized_name || c.name,
        student: c.pivot?.amount_student ?? props.subscription.amount_student,
        worker: c.pivot?.amount_worker ?? props.subscription.amount_worker,
    }));
});

const { can } = useCan();

// Absent without Finance → view: the card is not rendered at all.
const tarificationResult = computed(() => props.tarification && forecast({
    tarification: props.tarification.saved,
    roster: props.tarification.roster,
    schedule: props.tarification.schedule,
    subscription: subscriptionInput(props.subscription),
}));

const mixedPrices = computed(() => Number(props.subscription.amount_student) !== Number(props.subscription.amount_worker)
    || categoryPrices.value.length > 0);

// ── Search (the server already sends the list A→Z) ───────────────────
const search = ref('');

// Like Player::scopeSearch: every word must match; بن / بنت are only connectors.
const searchTokens = computed(() =>
    searchWords(search.value)
);

// ── Category + player status filters (several of each) ───────────────
// Options are the values present in the list; "none" stands for a row without one.
const categoryFilter = ref([]);
const statusFilter = ref([]);
// Several payment statuses at once (unpaid + partial…); exempt counts as paid, like the tab.
const paymentFilter = ref([]);
const activeFilterCount = computed(() => [paymentFilter.value, categoryFilter.value, statusFilter.value].filter((value) => value.length > 0).length);
function clearFilters() {
    paymentFilter.value = [];
    categoryFilter.value = [];
    statusFilter.value = [];
}
const paymentOptions = computed(() => ['paid', 'partial', 'unpaid'].map(value => ({ value, label: t(value) })));
const paymentGroup = (ps) => (ps.payment_status === 'exempt' ? 'paid' : ps.payment_status);

const categoryOptions = computed(() => {
    const seen = new Map();
    let none = false;
    for (const ps of props.playerSubscriptions) {
        const c = ps.player?.category;
        if (c) seen.set(String(c.id), c.localized_name || c.name);
        else none = true;
    }
    const options = [...seen].map(([value, label]) => ({ value, label }))
        .sort((a, b) => a.label.localeCompare(b.label));
    return none ? [...options, { value: 'none', label: t('uncategorized') }] : options;
});

// The statuses the subscription covers (its ticked ones, else all but "left"),
// plus any an assignee actually holds, so the filter shows even when every
// player on it shares one status.
const statusOptions = computed(() => {
    const present = new Set(props.playerSubscriptions.map(ps => ps.player?.status_id ?? null));
    const ticked = new Set((props.subscription.statuses ?? []).map(s => s.id));
    const covered = (s) => (ticked.size ? ticked.has(s.id) : s.code !== 'left');
    const options = props.playerStatuses
        .filter(s => present.has(s.id) || covered(s))
        .map(s => ({ value: String(s.id), label: s.localized_name || s.name }));
    return present.has(null) ? [...options, { value: 'none', label: t('filter.no_status') }] : options;
});

const checked = (list, id) => !list.length || list.includes(id == null ? 'none' : String(id));

const searchedList = computed(() => props.playerSubscriptions.filter((ps) => {
    if (!checked(categoryFilter.value, ps.player?.category?.id)) return false;
    if (!checked(statusFilter.value, ps.player?.status_id)) return false;
    if (paymentFilter.value.length && !paymentFilter.value.includes(paymentGroup(ps))) return false;
    if (!searchTokens.value.length) return true;
    return matchesWords(searchTokens.value, ps.player?.fullname, ps.player?.membership_id);
}));

// ── Tabs ─────────────────────────────────────────────────────────────
const activeTab = ref('all'); // all | paid | unpaid | partial

const inTab = (tab, ps) => {
    if (tab === 'paid')    return ps.payment_status === 'paid' || ps.payment_status === 'exempt';
    if (tab === 'unpaid')  return ps.payment_status === 'unpaid';
    if (tab === 'partial') return ps.payment_status === 'partial';
    return true;
};

const filteredList = computed(() => searchedList.value.filter(ps => inTab(activeTab.value, ps)));

// ── Assign all (by category) ─────────────────────────────────────────
const showAssignModal = ref(false);
const assignForm = useForm({ category_id: '', assign_all: true });

// Only the subscription's own categories can be assigned (all when it has none).
const assignableCategories = computed(() =>
    props.subscription.categories?.length ? props.subscription.categories : props.categories
);

function assign() {
    assignForm.post(route('subscriptions.assign', props.subscription.id), {
        onSuccess: () => { showAssignModal.value = false; assignForm.reset(); },
    });
}

// ── Assign single player ──────────────────────────────────────────────
const showAddPlayerModal = ref(false);
const playerSearch = ref('');
const addPlayerForm = useForm({ player_id: '' });

// Active members of the subscription's branches it doesn't otherwise apply to,
// fetched the first time it is ticked.
const showOutside = ref(false);
const loadingOutside = ref(false);

function toggleOutside() {
    if (!showOutside.value || props.outsidePlayers) return;
    loadingOutside.value = true;
    router.reload({ only: ['outsidePlayers'], onFinish: () => { loadingOutside.value = false; } });
}

const pickablePlayers = computed(() => [
    ...(props.availablePlayers ?? []),
    ...(showOutside.value ? (props.outsidePlayers ?? []).map(p => ({ ...p, outside: true })) : []),
]);

const filteredAvailable = computed(() => {
    const words = searchWords(playerSearch.value);
    if (!words.length) return pickablePlayers.value;
    return pickablePlayers.value.filter(p =>
        matchesWords(words, p.fullname, p.membership_id)
    );
});

const pickedPlayer = computed(() => pickablePlayers.value.find(p => p.id === addPlayerForm.player_id));

function closeAddPlayer() {
    showAddPlayerModal.value = false;
    showOutside.value = false;
    playerSearch.value = '';
    addPlayerForm.reset();
}

function addSinglePlayer() {
    addPlayerForm
        .transform(data => ({ ...data, outside_category: !!pickedPlayer.value?.outside }))
        .post(route('subscriptions.assignOne', props.subscription.id), { onSuccess: closeAddPlayer });
}

// ── Export + print ────────────────────────────────────────────────────
// The list as shown: tab, search, categories and statuses.
const listParams = computed(() => ({
    subscription: props.subscription.id,
    filter: activeTab.value,
    ...(searchTokens.value.length ? { search: search.value.trim() } : {}),
    ...(categoryFilter.value.length ? { category_id: categoryFilter.value } : {}),
    ...(statusFilter.value.length ? { status_id: statusFilter.value } : {}),
    ...(paymentFilter.value.length ? { payment_status: paymentFilter.value } : {}),
}));
// ExportMenu adds the format.
const exportHref = computed(() => route('subscriptions.export', listParams.value));
// The same list as an A4 sheet (PDF), laid out like the players list.
const printListHref = computed(() => route('subscriptions.print-list', listParams.value));

// ── Helpers ───────────────────────────────────────────────────────────
// Counted from the searched list, so the badges follow the search.
const tabCount = (tab) => searchedList.value.filter(ps => inTab(tab, ps)).length;
</script>

<template>
    <Head :title="subscription.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                    <Link :href="route('subscriptions.index')" class="text-slate-400 dark:text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                        </svg>
                    </Link>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ subscription.name }} ({{ periodLabel }})</h1>
                    <div v-if="subscription.branches?.length" class="flex flex-wrap gap-1">
                        <Badge v-for="b in subscription.branches" :key="b.id" :label="b.localized_name || b.name" color="emerald" />
                    </div>
                    <div v-if="subscription.statuses?.length" class="flex flex-wrap gap-1" :title="t('subscription_statuses')">
                        <Badge v-for="s in subscription.statuses" :key="s.id" :label="s.localized_name || s.name" color="slate" />
                    </div>
                </div>
                <PageActions primary-first class="no-print">
                    <!-- Add single player -->
                    <IconButton icon="plus" :label="t('add_player')" variant="success" data-help="sub-add-player" @click="showAddPlayerModal = true" />
                    <!-- Export (current tab) -->
                    <ExportMenu :href="exportHref" :label="t('export')" />
                    <!-- Print -->
                    <IconButton :href="printListHref" external target="_blank" icon="print" :label="t('print')" />
                    <IconButton :href="route('subscriptions.edit', subscription.id)" icon="pencil" :label="t('edit')" />
                    <template #primary>
                        <!-- Assign all -->
                        <IconButton icon="players" :label="t('assign_subscription')" variant="primary" data-help="sub-assign" @click="showAssignModal = true" />
                    </template>
                </PageActions>
            </div>
        </template>

        <div class="space-y-6">
            <!-- Stats cards -->
            <div data-help="sub-stats" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                <StatTile :label="t('student_pricing')" :value="subscription.amount_student" format="money" icon="money" tone="neutral" />
                <StatTile :label="t('worker_pricing')" :value="subscription.amount_worker" format="money" icon="money" tone="neutral" />
                <StatTile :label="t('total_players')" :value="stats?.total ?? 0" icon="players" />
                <StatTile :label="t('paid')" :value="stats?.paid_count ?? 0" icon="check" tone="positive" />
                <StatTile :label="t('unpaid')" :value="stats?.unpaid_count ?? 0" icon="alert" tone="negative" />
                <StatTile :label="t('collected')" :value="stats?.total_collected ?? 0" format="money" icon="wallet" />
            </div>

            <!-- Category prices (only when a category overrides the default) -->
            <div v-if="categoryPrices.length" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <p class="border-b border-slate-100 px-5 py-3 text-sm font-semibold text-slate-900 dark:border-slate-800 dark:text-slate-100">{{ t('category_prices') }}</p>
                <!-- Phones: one card per category (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare :items="categoryPrices">
                    <template #title="{ item: row }">{{ row.name }}</template>
                    <template #meta="{ item: row }">
                        <span>{{ t('student_pricing') }}: <span class="tabular-nums">{{ formatMoney(row.student) }}</span></span>
                        <span>{{ t('worker_pricing') }}: <span class="tabular-nums">{{ formatMoney(row.worker) }}</span></span>
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500 dark:bg-slate-950 dark:text-slate-400">
                            <tr>
                                <th class="px-5 py-2 text-start font-semibold">{{ t('category') }}</th>
                                <th class="px-5 py-2 text-end font-semibold">{{ t('student_pricing') }}</th>
                                <th class="px-5 py-2 text-end font-semibold">{{ t('worker_pricing') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="row in categoryPrices" :key="row.id">
                                <td class="px-5 py-2 font-medium text-slate-700 dark:text-slate-200">{{ row.name }}</td>
                                <td class="px-5 py-2 text-end">{{ formatMoney(row.student) }}</td>
                                <td class="px-5 py-2 text-end">{{ formatMoney(row.worker) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tarification forecast (Finance → view only) -->
            <div v-if="tarificationResult && tarificationResult.prompt" class="no-print flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-2xl bg-white px-5 py-3 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <p class="text-sm text-slate-500 dark:text-slate-400">{{ t(tarificationResult.prompt) }}</p>
                <Link v-if="can('subscriptions', 'edit')" :href="route('subscriptions.edit', subscription.id)" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-300">{{ t('tarification.edit_costs') }}</Link>
            </div>
            <div v-else-if="tarificationResult" class="no-print rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-slate-900 dark:text-slate-100">{{ t('tarification.title') }}</h2>
                    <Link v-if="can('subscriptions', 'edit')" :href="route('subscriptions.edit', subscription.id)" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-300">{{ t('tarification.edit_costs') }}</Link>
                </div>
                <TarificationResult :result="tarificationResult" :collected="tarification.collected" :mixed-prices="mixedPrices" />
            </div>

            <!-- Payment percentage bar -->
            <div class="rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="flex items-center justify-between mb-2">
                    <span class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('payment_rate') }}</span>
                    <span class="text-lg font-bold" :class="stats?.paid_percentage >= 80 ? 'text-emerald-600 dark:text-emerald-400' : stats?.paid_percentage >= 50 ? 'text-amber-600 dark:text-amber-400' : 'text-rose-600 dark:text-rose-400'">
                        {{ stats?.paid_percentage ?? 0 }}%
                    </span>
                </div>
                <div class="h-3 w-full overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                    <div class="h-full rounded-full transition-all duration-500"
                        :class="stats?.paid_percentage >= 80 ? 'bg-emerald-500' : stats?.paid_percentage >= 50 ? 'bg-amber-500' : 'bg-rose-500'"
                        :style="{ width: (stats?.paid_percentage ?? 0) + '%' }">
                    </div>
                </div>
                <p class="mt-1.5 text-xs text-slate-500 dark:text-slate-400">{{ t('players_paid_of', { paid: stats?.paid_count ?? 0, total: stats?.total ?? 0 }) }}</p>
            </div>

            <!-- Tabs + Player subscriptions table -->
            <!-- No overflow-hidden here: it would clip the export menu when the list is short; the table wrapper rounds its own bottom corners. -->
            <div class="rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800 print-area">
                <!-- Tab bar -->
                <div class="no-print flex flex-wrap border-b border-slate-100 dark:border-slate-800">
                    <button v-for="tab in ['all','paid','unpaid','partial']" :key="tab"
                        @click="activeTab = tab"
                        class="relative px-5 py-3 text-sm font-medium transition-colors"
                        :class="activeTab === tab
                            ? 'text-primary-600 after:absolute after:bottom-0 after:left-0 after:right-0 after:h-0.5 after:bg-primary-600 dark:text-primary-300'
                            : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200'">
                        {{ t(tab) }}
                        <span class="ml-1.5 rounded-full px-1.5 py-0.5 text-xs"
                            :class="activeTab === tab ? 'bg-primary-100 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300' : 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400'">
                            {{ tabCount(tab) }}
                        </span>
                    </button>
                    <!-- Search + export current tab -->
                    <div class="no-print ml-auto flex flex-wrap items-center gap-2 px-4 py-2">
                        <FilterBar :active-count="activeFilterCount" search-last @clear="clearFilters">
                        <MultiSelectFilter v-model="paymentFilter" :options="paymentOptions" collapse-all
                            :label="t('subscription_payment_filter')" :placeholder="t('subscription_payment_filter_all')" class="w-44" />
                        <MultiSelectFilter v-if="categoryOptions.length > 1" v-model="categoryFilter" :options="categoryOptions"
                            :label="t('category')" :placeholder="t('all_categories')" class="w-44" />
                        <MultiSelectFilter v-if="statusOptions.length > 1" v-model="statusFilter" :options="statusOptions"
                            :label="t('player_status')" :placeholder="t('all_statuses')" class="w-44" />
                        <template #search>
                        <input :value="search" @input="search = $event.target.value" type="search" :placeholder="t('search_name_or_id')" :aria-label="t('search')"
                            class="w-44 sm:w-56 rounded-lg border border-slate-300 dark:border-slate-700 dark:bg-slate-900 px-3 py-1.5 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500" />
                        </template>
                        </FilterBar>
                        <!-- Icon-only: a sliding label wraps this full row, moving the button away from the pointer. -->
                        <ExportMenu :href="exportHref" :label="`${t('export')} ${t(activeTab)}`" icon-only />
                        <IconButton :href="printListHref" external target="_blank" icon="print" :label="`${t('print')} ${t(activeTab)}`" icon-only />
                    </div>
                </div>

                <div v-if="!filteredList.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">
                    {{ t('no_players_in_list') }}
                </div>
                <ul v-else-if="isPhone" class="divide-y divide-slate-100 dark:divide-slate-800">
                    <li v-for="ps in filteredList" :key="ps.id" class="px-4 py-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link :href="route('players.show', { player: ps.player_id, tab: 'money' })" class="block truncate text-sm font-semibold text-primary-700 dark:text-primary-300">{{ ps.player?.fullname }}</Link>
                                <p class="truncate text-xs text-slate-500 dark:text-slate-400">
                                    <span class="font-mono">{{ ps.player?.membership_id }}</span> · {{ ps.player?.category?.localized_name || ps.player?.category?.name || '-' }}
                                </p>
                            </div>
                            <Badge :label="statusLabel('payment', ps.payment_status)" :color="paymentStatusColor(ps.payment_status)" class="shrink-0 whitespace-nowrap" />
                        </div>
                        <Badge v-if="ps.status_not_covered" :label="t('subscription_status_not_covered')" color="amber" class="mt-1" :title="t('subscription_status_not_covered_hint')" />
                        <dl class="mt-2 grid grid-cols-3 gap-2 text-xs">
                            <div><dt class="text-slate-500 dark:text-slate-400">{{ t('amount') }}</dt><dd class="font-medium tabular-nums text-slate-800 dark:text-slate-200">{{ formatMoney(ps.amount_owed) }}</dd></div>
                            <div><dt class="text-slate-500 dark:text-slate-400">{{ t('amount_paid') }}</dt><dd class="font-medium tabular-nums text-emerald-700 dark:text-emerald-300">{{ formatMoney(ps.amount_paid) }}</dd></div>
                            <div><dt class="text-slate-500 dark:text-slate-400">{{ t('remaining') }}</dt><dd class="font-semibold tabular-nums" :class="ps.remaining_amount > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-slate-500 dark:text-slate-400'">{{ formatMoney(ps.remaining_amount) }}</dd></div>
                        </dl>
                    </li>
                    <li class="flex flex-wrap justify-between gap-2 bg-slate-50 px-4 py-3 text-xs font-semibold text-slate-700 dark:bg-slate-950 dark:text-slate-200">
                        <span>{{ t('total') }} ({{ t('players_count_paren', { count: filteredList.length }) }})</span>
                        <span class="tabular-nums text-rose-700 dark:text-rose-300">{{ formatMoney(filteredList.reduce((s, ps) => s + parseFloat(ps.remaining_amount || 0), 0)) }}</span>
                    </li>
                </ul>
                <div v-else class="overflow-x-auto rounded-b-2xl">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">#</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('player') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('category') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('amount') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('amount_paid') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('remaining') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('status') }}</th>
                                <th class="no-print px-4 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(ps, idx) in filteredList" :key="ps.id" class="hover:bg-slate-50/60 dark:hover:bg-slate-800">
                                <td class="px-4 py-3 text-sm text-slate-400 dark:text-slate-400">{{ idx + 1 }}</td>
                                <td class="px-4 py-3">
                                    <Link :href="route('players.show', { player: ps.player_id, tab: 'money' })" class="text-sm font-medium text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">
                                        {{ ps.player?.fullname }}
                                    </Link>
                                    <Badge v-if="ps.status_not_covered" :label="t('subscription_status_not_covered')" color="amber" class="ms-2"
                                        :title="t('subscription_status_not_covered_hint')" />
                                    <p class="text-xs text-slate-400 dark:text-slate-400">{{ ps.player?.membership_id }}</p>
                                </td>
                                <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">{{ ps.player?.category?.localized_name || ps.player?.category?.name || '-' }}</td>
                                <td class="px-4 py-3 text-end text-sm">{{ formatMoney(ps.amount_owed) }}</td>
                                <td class="px-4 py-3 text-end text-sm text-emerald-700 dark:text-emerald-300">{{ formatMoney(ps.amount_paid) }}</td>
                                <td class="px-4 py-3 text-end text-sm font-semibold"
                                    :class="ps.remaining_amount > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-slate-400 dark:text-slate-400'">
                                    {{ formatMoney(ps.remaining_amount) }}
                                </td>
                                <td class="px-4 py-3">
                                    <Badge :label="statusLabel('payment', ps.payment_status)" :color="paymentStatusColor(ps.payment_status)" />
                                </td>
                                <td class="no-print px-4 py-3 text-end">
                                    <IconButton :href="route('players.show', { player: ps.player_id, tab: 'money' })" icon="eye" :label="t('view')" plain size="sm" />
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <td colspan="3" class="px-4 py-3 text-sm font-semibold text-slate-700 dark:text-slate-200">
                                    {{ t('total') }} ({{ t('players_count_paren', { count: filteredList.length }) }})
                                </td>
                                <td class="px-4 py-3 text-end text-sm font-semibold text-slate-700 dark:text-slate-200">
                                    {{ formatMoney(filteredList.reduce((s, ps) => s + parseFloat(ps.amount_owed || 0), 0)) }}
                                </td>
                                <td class="px-4 py-3 text-end text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                                    {{ formatMoney(filteredList.reduce((s, ps) => s + parseFloat(ps.amount_paid || 0), 0)) }}
                                </td>
                                <td class="px-4 py-3 text-end text-sm font-semibold text-rose-700 dark:text-rose-300">
                                    {{ formatMoney(filteredList.reduce((s, ps) => s + parseFloat(ps.remaining_amount || 0), 0)) }}
                                </td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <!-- ── Assign all modal ─────────────────────────────────────────── -->
        <Teleport to="body">
            <div v-if="showAssignModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50" @click.self="showAssignModal = false">
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('assign_subscription') }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ subscription.name }} ({{ periodLabel }})</p>
                    <form @submit.prevent="assign" class="mt-4 space-y-4">
                        <div data-help="sub-assign-category">
                            <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('category') }}</label>
                            <select v-model="assignForm.category_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="">{{ t('all_categories') }}</option>
                                <option v-for="cat in assignableCategories" :key="cat.id" :value="cat.id">{{ cat.localized_name || cat.name }}</option>
                            </select>
                        </div>
                        <div class="flex justify-end gap-3">
                            <button type="button" @click="showAssignModal = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                            <PrimaryButton :disabled="assignForm.processing" data-help="sub-assign-submit">{{ t('assign') }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <!-- ── Add single player modal ─────────────────────────────────── -->
        <Teleport to="body">
            <div v-if="showAddPlayerModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50" @click.self="closeAddPlayer">
                <div class="w-full max-w-lg rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('add_player_to_subscription') }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ subscription.name }} ({{ periodLabel }})</p>

                    <!-- Search -->
                    <div class="mt-4">
                        <input :value="playerSearch" @input="playerSearch = $event.target.value" data-help="sub-player-search" type="text" :placeholder="t('search_name_or_id')"
                            class="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500" />
                    </div>

                    <!-- Players of its branches filed under another category -->
                    <label v-if="subscription.categories?.length" data-help="sub-outside-category" class="mt-3 flex cursor-pointer items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                        <input v-model="showOutside" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500" @change="toggleOutside" />
                        {{ t('subscription_show_outside_category') }}
                        <span v-if="loadingOutside" class="text-xs text-slate-400">…</span>
                    </label>

                    <!-- Player list -->
                    <div class="mt-3 max-h-64 overflow-y-auto rounded-lg border border-slate-200 dark:border-slate-800">
                        <div v-if="!filteredAvailable.length" class="px-4 py-6 text-center text-sm text-slate-500 dark:text-slate-400">
                            {{ t('no_available_players') }}
                        </div>
                        <label v-for="player in filteredAvailable" :key="player.id"
                            :data-help="addPlayerForm.player_id === player.id ? 'sub-picked-player' : null"
                            class="flex cursor-pointer items-center gap-3 px-4 py-2.5 hover:bg-slate-50 dark:hover:bg-slate-800"
                            :class="addPlayerForm.player_id === player.id ? 'bg-primary-50 dark:bg-primary-500/10' : ''">
                            <input type="radio" :value="player.id" v-model="addPlayerForm.player_id" class="text-primary-600" />
                            <div>
                                <p class="text-sm font-medium text-slate-800 dark:text-slate-200">
                                    {{ player.fullname }}
                                    <Badge v-if="player.outside" :label="t('subscription_outside_category')" color="amber" class="ms-2" />
                                </p>
                                <p class="text-xs text-slate-400 dark:text-slate-400">
                                    {{ player.membership_id }}
                                    <span v-if="player.category" class="ml-2">· {{ player.category?.localized_name || player.category?.name }}</span>
                                    <span class="ml-2">· {{ player.is_student ? t('student') : t('worker') }}</span>
                                </p>
                            </div>
                        </label>
                    </div>

                    <div v-if="addPlayerForm.player_id" data-help="sub-amount-will-be" class="mt-3 rounded-lg bg-slate-50 dark:bg-slate-950 px-4 py-2 text-sm text-slate-600 dark:text-slate-300">
                        {{ t('amount_will_be') }}
                        <strong>{{ formatMoney(pickedPlayer?.price ?? 0) }}</strong>
                        ({{ pickedPlayer?.is_student ? t('student') : t('worker') }} {{ t('rate') }})
                    </div>

                    <div class="mt-4 flex justify-end gap-3">
                        <button type="button" @click="closeAddPlayer"
                            class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">
                            {{ t('cancel') }}
                        </button>
                        <PrimaryButton :disabled="!addPlayerForm.player_id || addPlayerForm.processing" data-help="sub-add-confirm" @click="addSinglePlayer">
                            {{ t('add_to_subscription') }}
                        </PrimaryButton>
                    </div>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>

<style>
@media print {
    nav, header, .no-print, button, a[href] { display: none !important; }
    .print-area { display: block !important; }
    body { font-size: 12px; }
}
</style>
