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
import ConfirmModal from '@/Components/ConfirmModal.vue';
import HandoutRowModal from '@/Components/Handouts/HandoutRowModal.vue';
import HandoutStateBadge from '@/Components/Handouts/HandoutStateBadge.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { computed, ref } from 'vue';
import { matchesWords, searchWords } from '@/lib/nameKey';
import { HANDOUT_STATES, rowPayload, togglePiece } from '@/lib/handouts';
import { useCan } from '@/Composables/useCan';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({
    handout: Object,
    rows: { type: Array, default: () => [] },
    stats: Object,
    playerStatuses: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    availablePlayers: { type: Array, default: () => [] },
    outsidePlayers: { type: Array, default: null },
});

const canEdit = computed(() => can('handouts', 'edit'));

// ── Filters (client side; print/export send the same ones) ────────────
const search = ref('');
const searchTokens = computed(() => searchWords(search.value));
const stateFilter = ref([]);
const categoryFilter = ref([]);
const branchFilter = ref([]);
const statusFilter = ref([]);
const activeFilterCount = computed(() => [stateFilter.value, categoryFilter.value, branchFilter.value, statusFilter.value].filter((v) => v.length > 0).length);
function clearFilters() {
    stateFilter.value = [];
    categoryFilter.value = [];
    branchFilter.value = [];
    statusFilter.value = [];
}

const stateOptions = computed(() => HANDOUT_STATES.map((value) => ({ value, label: t(`handout.state.${value}`) })));

// Options are the values present in the list; "none" stands for a row without one.
function optionsFrom(pick, label, noneLabel) {
    const seen = new Map();
    let none = false;
    for (const row of props.rows) {
        const id = pick(row);
        if (id == null) none = true;
        else seen.set(String(id), label(id, row));
    }
    const options = [...seen].map(([value, l]) => ({ value, label: l })).sort((a, b) => a.label.localeCompare(b.label));
    return none ? [...options, { value: 'none', label: noneLabel }] : options;
}
const categoryOptions = computed(() => optionsFrom((r) => r.category?.id, (_, r) => r.category.name, t('uncategorized')));
const branchOptions = computed(() => optionsFrom((r) => r.category?.branch_id,
    (id) => { const b = props.branches.find((x) => x.id === id); return b ? (b.localized_name || b.name) : String(id); }, t('no_branch')));
const statusOptions = computed(() => optionsFrom((r) => r.status_id,
    (id) => { const s = props.playerStatuses.find((x) => x.id === id); return s ? (s.localized_name || s.name) : String(id); }, t('filter.no_status')));

const checked = (list, id) => !list.length || list.includes(id == null ? 'none' : String(id));

const shownRows = computed(() => props.rows.filter((row) => {
    if (stateFilter.value.length && !stateFilter.value.includes(row.state)) return false;
    if (!checked(categoryFilter.value, row.category?.id)) return false;
    if (!checked(branchFilter.value, row.category?.branch_id)) return false;
    if (!checked(statusFilter.value, row.status_id)) return false;
    return !searchTokens.value.length || matchesWords(searchTokens.value, row.player?.fullname, row.player?.membership_id);
}));

const listParams = computed(() => ({
    handout: props.handout.id,
    ...(searchTokens.value.length ? { search: search.value.trim() } : {}),
    ...(stateFilter.value.length ? { state: stateFilter.value } : {}),
    ...(categoryFilter.value.length ? { category_id: categoryFilter.value } : {}),
    ...(branchFilter.value.length ? { branch_id: branchFilter.value } : {}),
    ...(statusFilter.value.length ? { status_id: statusFilter.value } : {}),
}));
const exportHref = computed(() => route('handouts.export', listParams.value));
const printHref = computed(() => route('handouts.print-list', listParams.value));

// ── Inline tick: one click saves the row ──────────────────────────────
const busyRow = ref(null);
function tick(row, pieceId, event) {
    if (!canEdit.value || busyRow.value) return;
    busyRow.value = row.id;
    const box = event?.target;
    router.put(route('handouts.players.update', [props.handout.id, row.id]),
        rowPayload(row, { piece_ids: togglePiece(row.piece_ids, pieceId) }),
        {
            preserveScroll: true, preserveState: true,
            // The box is bound one-way: when the save fails, never answers, or comes back
            // with the row unchanged, Vue would not repaint it. Always put it back to what
            // the server now holds for this row.
            onFinish: () => {
                const current = props.rows.find((r) => r.id === row.id) ?? row;
                if (box) box.checked = current.piece_ids.includes(pieceId);
                busyRow.value = null;
            },
        });
}

// ── Row editor ─────────────────────────────────────────────────────────
const editing = ref(null);
const editAction = computed(() => editing.value ? route('handouts.players.update', [props.handout.id, editing.value.id]) : '');

// ── Remove a player (only while nothing is ticked) ────────────────────
const removing = ref(null);
function removeRow() {
    router.delete(route('handouts.players.destroy', [props.handout.id, removing.value.id]), {
        preserveScroll: true, onFinish: () => { removing.value = null; },
    });
}

// ── Assign everyone covered ────────────────────────────────────────────
const showAssign = ref(false);
const assignForm = useForm({ category_id: '' });
function assign() {
    assignForm.post(route('handouts.assign', props.handout.id), { onSuccess: () => { showAssign.value = false; assignForm.reset(); } });
}

// ── Hand-add one player ────────────────────────────────────────────────
const showAdd = ref(false);
const playerSearch = ref('');
const showOutside = ref(false);
const loadingOutside = ref(false);
const addForm = useForm({ player_id: '' });

function toggleOutside() {
    if (!showOutside.value || props.outsidePlayers) return;
    loadingOutside.value = true;
    router.reload({ only: ['outsidePlayers'], onFinish: () => { loadingOutside.value = false; } });
}
const pickable = computed(() => [
    ...props.availablePlayers,
    ...(showOutside.value ? (props.outsidePlayers ?? []).map((p) => ({ ...p, outside: true })) : []),
]);
const filteredPickable = computed(() => {
    const words = searchWords(playerSearch.value);
    return words.length ? pickable.value.filter((p) => matchesWords(words, p.fullname, p.membership_id)) : pickable.value;
});
function closeAdd() {
    showAdd.value = false;
    showOutside.value = false;
    playerSearch.value = '';
    addForm.reset();
}
function addPlayer() {
    const picked = pickable.value.find((p) => p.id === addForm.player_id);
    addForm.transform((data) => ({ ...data, outside_category: !!picked?.outside }))
        .post(route('handouts.assignOne', props.handout.id), { preserveScroll: true, onSuccess: closeAdd });
}

const pieceName = (id) => props.handout.pieces.find((p) => p.id === id)?.name ?? '';
</script>

<template>
    <Head :title="handout.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-3">
                    <Link :href="route('handouts.index')" class="text-slate-400 hover:text-slate-600 dark:text-slate-400 dark:hover:text-slate-300">
                        <svg class="h-5 w-5 rtl:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                    </Link>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ handout.name }}</h1>
                    <Badge v-for="b in handout.branches" :key="`b${b.id}`" :label="b.localized_name || b.name" color="emerald" />
                    <Badge v-for="c in handout.categories" :key="`c${c.id}`" :label="c.localized_name || c.name" color="sky" />
                    <Badge v-for="s in handout.statuses" :key="`s${s.id}`" :label="s.localized_name || s.name" color="slate" />
                </div>
                <PageActions primary-first class="no-print">
                    <IconButton v-if="canEdit" icon="plus" :label="t('handout.add_player')" variant="success" data-help="handout-add-player" @click="showAdd = true" />
                    <ExportMenu :href="exportHref" :label="t('export')" />
                    <IconButton :href="printHref" external target="_blank" icon="print" :label="t('print')" data-help="handout-print" />
                    <IconButton v-if="canEdit" :href="route('handouts.edit', handout.id)" icon="pencil" :label="t('edit')" />
                    <template #primary>
                        <IconButton v-if="canEdit" icon="players" :label="t('handout.assign_all')" variant="primary" data-help="handout-assign" @click="showAssign = true" />
                    </template>
                </PageActions>
            </div>
        </template>

        <div class="space-y-6">
            <p v-if="handout.details" class="text-sm text-slate-600 dark:text-slate-300">{{ handout.details }}</p>

            <div data-help="handout-stats" class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                <StatTile :label="t('total_players')" :value="stats?.total ?? 0" icon="players" />
                <StatTile :label="t('handout.state.taken')" :value="stats?.taken ?? 0" icon="check" tone="positive" />
                <StatTile :label="t('handout.state.partial')" :value="stats?.partial ?? 0" icon="clipboard" />
                <StatTile :label="t('handout.state.not_taken')" :value="stats?.not_taken ?? 0" icon="alert" tone="negative" />
            </div>

            <div class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 px-4 py-2 dark:border-slate-800">
                    <FilterBar :active-count="activeFilterCount" search-last @clear="clearFilters">
                        <MultiSelectFilter v-model="stateFilter" :options="stateOptions" collapse-all
                            :label="t('handout.state_column')" :placeholder="t('handout.state_filter_all')" class="w-44" />
                        <MultiSelectFilter v-if="branchOptions.length > 1" v-model="branchFilter" :options="branchOptions"
                            :label="t('branch')" :placeholder="t('all_branches')" class="w-44" />
                        <MultiSelectFilter v-if="categoryOptions.length > 1" v-model="categoryFilter" :options="categoryOptions"
                            :label="t('category')" :placeholder="t('all_categories')" class="w-44" />
                        <MultiSelectFilter v-if="statusOptions.length > 1" v-model="statusFilter" :options="statusOptions"
                            :label="t('player_status')" :placeholder="t('all_statuses')" class="w-44" />
                        <template #search>
                            <input :value="search" @input="search = $event.target.value" type="search" :placeholder="t('search_name_or_id')" :aria-label="t('search')"
                                class="w-44 rounded-lg border border-slate-300 px-3 py-1.5 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500 sm:w-56 dark:border-slate-700 dark:bg-slate-900" />
                        </template>
                    </FilterBar>
                </div>

                <p v-if="!shownRows.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('handout.no_players') }}</p>

                <!-- Phones: one card per player, pieces as tick chips. -->
                <ul v-else-if="isPhone" class="divide-y divide-slate-100 dark:divide-slate-800">
                    <li v-for="row in shownRows" :key="row.id" class="px-4 py-3" :class="{ 'opacity-60': busyRow === row.id }">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link :href="route('players.show', { player: row.player_id, tab: 'equipment' })" class="block truncate text-sm font-semibold text-primary-700 dark:text-primary-300">{{ row.player?.fullname }}</Link>
                                <p class="truncate text-xs text-slate-500 dark:text-slate-400">{{ row.category?.name || '-' }}<template v-if="row.size"> · {{ row.size }}</template><template v-if="row.shirt_number"> · #{{ row.shirt_number }}</template></p>
                            </div>
                            <HandoutStateBadge :state="row.state" class="shrink-0" />
                        </div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <label v-for="p in handout.pieces" :key="p.id" class="flex items-center gap-1 rounded-full bg-slate-50 px-2 py-1 text-xs dark:bg-slate-800">
                                <input type="checkbox" :checked="row.piece_ids.includes(p.id)" :disabled="!canEdit || busyRow !== null"
                                    class="rounded border-gray-300 text-primary-600 focus:ring-primary-500" @change="tick(row, p.id, $event)" />
                                {{ p.name }}
                            </label>
                            <IconButton v-if="canEdit" icon="pencil" :label="t('handout.edit_row')" plain size="sm" icon-only @click="editing = row" />
                            <IconButton v-if="canEdit && !row.piece_ids.length" icon="trash" :label="t('handout.remove_player')" variant="danger" plain size="sm" icon-only @click="removing = row" />
                        </div>
                    </li>
                </ul>

                <div v-else class="overflow-x-auto rounded-b-2xl">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">#</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('player') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('category') }}</th>
                                <th v-for="p in handout.pieces" :key="p.id" class="px-3 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ p.name }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.state_column') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.taken_at') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.size') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.shirt_number') }}</th>
                                <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 xl:table-cell dark:text-slate-400">{{ t('handout.handed_by') }}</th>
                                <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 xl:table-cell dark:text-slate-400">{{ t('handout.note') }}</th>
                                <th class="px-3 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(row, i) in shownRows" :key="row.id" class="hover:bg-slate-50/60 dark:hover:bg-slate-800" :class="{ 'opacity-60': busyRow === row.id }">
                                <td class="px-3 py-2 text-sm text-slate-400">{{ i + 1 }}</td>
                                <td class="px-3 py-2">
                                    <Link :href="route('players.show', { player: row.player_id, tab: 'equipment' })" class="text-sm font-medium text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ row.player?.fullname }}</Link>
                                    <p class="text-xs text-slate-400">{{ row.player?.membership_id }}</p>
                                </td>
                                <td class="px-3 py-2 text-sm text-slate-600 dark:text-slate-300">{{ row.category?.name || '-' }}</td>
                                <td v-for="p in handout.pieces" :key="p.id" class="px-3 py-2 text-center">
                                    <input type="checkbox" :checked="row.piece_ids.includes(p.id)" :disabled="!canEdit || busyRow !== null"
                                        :aria-label="`${row.player?.fullname} — ${pieceName(p.id)}`"
                                        class="rounded border-gray-300 text-primary-600 focus:ring-primary-500" @change="tick(row, p.id, $event)" />
                                </td>
                                <td class="px-3 py-2"><HandoutStateBadge :state="row.state" /></td>
                                <td class="px-3 py-2 text-sm tabular-nums text-slate-600 dark:text-slate-300"><bdi dir="ltr">{{ row.taken_at || '' }}</bdi></td>
                                <td class="px-3 py-2 text-sm text-slate-600 dark:text-slate-300">{{ row.size }}</td>
                                <td class="px-3 py-2 text-sm tabular-nums text-slate-600 dark:text-slate-300">{{ row.shirt_number }}</td>
                                <td class="hidden px-3 py-2 text-sm text-slate-500 xl:table-cell dark:text-slate-400">{{ row.handed_by_name }}</td>
                                <td class="hidden max-w-[12rem] truncate px-3 py-2 text-sm text-slate-500 xl:table-cell dark:text-slate-400" :title="row.note || ''">{{ row.note }}</td>
                                <td class="px-3 py-2 text-end">
                                    <div v-if="canEdit" class="inline-flex items-center gap-1">
                                        <IconButton icon="pencil" :label="t('handout.edit_row')" plain size="sm" icon-only @click="editing = row" />
                                        <IconButton v-if="!row.piece_ids.length" icon="trash" :label="t('handout.remove_player')" variant="danger" plain size="sm" icon-only @click="removing = row" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <HandoutRowModal :show="editing !== null" :row="editing" :pieces="handout.pieces" :title="editing?.player?.fullname || ''" :action="editAction" @close="editing = null" />

        <ConfirmModal :show="removing !== null" :title="t('handout.remove_player')" :message="t('handout.remove_player_confirm')"
            :confirm-label="t('handout.remove_player')" @confirm="removeRow" @cancel="removing = null" />

        <!-- Assign everyone covered -->
        <ConfirmModal :show="showAssign" variant="primary" :title="t('handout.assign_all')" :message="t('handout.assign_all_hint')"
            :confirm-label="t('handout.assign_all')" :busy="assignForm.processing" @confirm="assign" @cancel="showAssign = false">
            <div v-if="handout.categories.length > 1" class="mt-3">
                <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('category') }}</label>
                <select v-model="assignForm.category_id" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm dark:border-slate-700 dark:bg-slate-900">
                    <option value="">{{ t('all_categories') }}</option>
                    <option v-for="c in handout.categories" :key="c.id" :value="c.id">{{ c.localized_name || c.name }}</option>
                </select>
            </div>
        </ConfirmModal>

        <!-- Hand-add one player -->
        <Teleport to="body">
            <div v-if="showAdd" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50" @click.self="closeAdd">
                <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl dark:bg-slate-900">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('handout.add_player') }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ handout.name }}</p>
                    <input :value="playerSearch" @input="playerSearch = $event.target.value" type="text" :placeholder="t('search_name_or_id')"
                        class="mt-4 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500 dark:border-slate-700" />
                    <label v-if="handout.categories.length" class="mt-3 flex cursor-pointer items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                        <input v-model="showOutside" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500" @change="toggleOutside" />
                        {{ t('handout.show_outside') }}
                        <span v-if="loadingOutside" class="text-xs text-slate-400">…</span>
                    </label>
                    <div class="mt-3 max-h-64 overflow-y-auto rounded-lg border border-slate-200 dark:border-slate-800">
                        <p v-if="!filteredPickable.length" class="px-4 py-6 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_available_players') }}</p>
                        <label v-for="p in filteredPickable" :key="p.id"
                            class="flex cursor-pointer items-center gap-3 px-4 py-2.5 hover:bg-slate-50 dark:hover:bg-slate-800"
                            :class="addForm.player_id === p.id ? 'bg-primary-50 dark:bg-primary-500/10' : ''">
                            <input type="radio" :value="p.id" v-model="addForm.player_id" class="text-primary-600" />
                            <div>
                                <p class="text-sm font-medium text-slate-800 dark:text-slate-200">
                                    {{ p.fullname }}
                                    <Badge v-if="p.outside" :label="t('handout.outside')" color="amber" class="ms-2" />
                                </p>
                                <p class="text-xs text-slate-400">{{ p.membership_id }}<span v-if="p.category"> · {{ p.category }}</span></p>
                            </div>
                        </label>
                    </div>
                    <div class="mt-4 flex justify-end gap-3">
                        <button type="button" class="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800" @click="closeAdd">{{ t('cancel') }}</button>
                        <PrimaryButton :disabled="!addForm.player_id || addForm.processing" @click="addPlayer">{{ t('handout.add_player') }}</PrimaryButton>
                    </div>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>
