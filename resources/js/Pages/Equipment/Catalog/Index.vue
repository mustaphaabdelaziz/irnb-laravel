<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import StatStrip from '@/Components/Dashboard/StatStrip.vue';
import SearchInput from '@/Components/SearchInput.vue';
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import Pagination from '@/Components/Pagination.vue';
import ExportMenu from '@/Components/ExportMenu.vue';
import IconButton from '@/Components/IconButton.vue';
import PageActions from '@/Components/PageActions.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useBulkSelection } from '@/Composables/useBulkSelection';
import { useCan } from '@/Composables/useCan';
import { useIsPhone } from '@/Composables/useIsPhone';
import { computed, ref, watch } from 'vue';
import { asList, useListFilters } from '@/Composables/useListFilters';
import { EQUIPMENT_FILTERS_KEY, saveListFilters, savedEquipmentFilters } from '@/lib/playerListFilters';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';

const { t } = useI18n();
const { can } = useCan();
const { formatMoney } = useFormatMoney();
const isPhone = useIsPhone();

const props = defineProps({
    strip: { type: Array, default: () => [] },
    catalogs: Object,
    filters: Object,
    // Managed in Settings > Equipment Categories.
    equipmentCategories: { type: Array, default: () => [] },
    // Finance → view: the server sends no price without it.
    canSeeMoney: { type: Boolean, default: false },
});

const search = ref(props.filters?.search || '');
// Multi-select: a catalog in any checked category is listed.
const categoryFilter = ref(asList(props.filters?.category));

const { params: filterParams, loading: filtering } = useListFilters('equipment.catalogs.index', () => ({
    search: search.value,
    category: categoryFilter.value,
}), { only: ['catalogs', 'filters'] });

// --- Remembered filters ---
// The filters stick until the user clears them, even after leaving the page or
// restarting the app. A visit with its own query string wins; a bare visit
// (the sidebar link, a back link) restores the last filters. An Inertia visit
// already asks for them (app.js); for a full page load, setting the refs here,
// before the first render, lets useListFilters' watcher reload with them.
if (!window.location.search) {
    const saved = savedEquipmentFilters();
    if (saved) {
        if (typeof saved.search === 'string') search.value = saved.search;
        if (saved.category !== undefined) categoryFilter.value = asList(saved.category);
    }
}

watch(filterParams, (params) => saveListFilters(EQUIPMENT_FILTERS_KEY, params), { immediate: true });

const catalogRows = computed(() => props.catalogs?.data ?? []);
const {
    selected,
    allSelected,
    toggleAll,
    toggleOne,
    clear: clearSelection,
} = useBulkSelection(catalogRows, filterParams);

const deleteId = ref(null);
const bulkDeletePending = ref(false);

function destroy() {
    router.delete(route('equipment.catalogs.destroy', deleteId.value), {
        onSuccess: () => { deleteId.value = null; },
    });
}

function bulkDestroy() {
    router.post(route('equipment.catalogs.bulk-destroy'), { ids: selected.value }, {
        onSuccess: () => {
            bulkDeletePending.value = false;
            clearSelection();
        },
    });
}

// --- Equipment (catalog) import (.xlsx or .csv, read on the server) ---
const showImport = ref(false);
const importForm = useForm({ file: null });

function onImportFile(e) {
    importForm.clearErrors();
    importForm.file = e.target.files?.[0] ?? null;
}

function submitImport() {
    importForm.post(route('equipment.catalogs.import'), {
        forceFormData: true,
        onSuccess: () => { showImport.value = false; importForm.reset(); },
    });
}

</script>

<template>
    <Head :title="t('equipments')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('equipments') }}</h1>
                <PageActions primary-first>
                    <IconButton v-if="can('equipment', 'edit')" icon="upload" :label="t('import')" data-help="eq-import" @click="showImport = true" />
                    <ExportMenu :href="route('equipment.catalogs.export')" :label="t('export')" data-help="eq-export" />
                    <IconButton :href="route('equipment.inventory')" icon="clipboard" :label="t('inventory_report')" data-help="eq-inventory-report" />
                    <template #primary>
                        <IconButton v-if="can('equipment', 'add')" :href="route('equipment.catalogs.create')" icon="plus" :label="t('add_equipment')" variant="primary" data-help="eq-add-catalog" />
                    </template>
                </PageActions>
            </div>
        </template>

        <StatStrip :tiles="strip || []" class="mb-4" />

        <div class="space-y-4">
            <!-- Filters -->
            <div class="flex flex-wrap items-center gap-3">
                <div class="w-full sm:w-64">
                    <SearchInput v-model="search" :loading="filtering" :placeholder="t('search')" />
                </div>
                <MultiSelectFilter v-model="categoryFilter" collapse-all :options="equipmentCategories.map((cat) => ({ value: cat, label: cat }))" :label="t('category')" :placeholder="t('all_categories')" class="min-w-0 flex-1 sm:w-52 sm:flex-none" />
            </div>

            <div v-if="selected.length" class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-primary-50 px-4 py-2.5 ring-1 ring-primary-200 dark:bg-primary-900/20 dark:ring-primary-800">
                <span class="text-sm font-medium text-primary-800 dark:text-primary-200">
                    {{ t('selected_count', { count: selected.length }) }}
                </span>
                <IconButton v-if="can('equipment', 'delete')" icon="trash" :label="t('delete_selected')" variant="danger" @click="bulkDeletePending = true" />
            </div>

            <!-- Phones: one card per equipment (same pattern as the players list) -->
            <div v-if="isPhone" class="space-y-3 transition-opacity" :class="{ 'opacity-60': filtering }" :aria-busy="filtering">
                <ul class="divide-y divide-slate-100 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                    <li v-for="cat in catalogs.data" :key="cat.id" class="flex gap-3 px-4 py-3"
                        :class="selected.includes(cat.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''">
                        <input type="checkbox" :checked="selected.includes(cat.id)" :aria-label="t('select_item', { name: cat.name })" @change="toggleOne(cat.id)"
                            class="mt-3 h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                        <Link :href="route('equipment.catalogs.show', cat.id)" :data-help="'eq-catalog-link-' + cat.id" class="flex min-w-0 flex-1 items-start gap-3">
                            <img v-if="cat.picture_url" :src="cat.picture_url" :alt="cat.name" loading="lazy" class="h-11 w-11 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                            <span v-else class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-base font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20">
                                {{ (cat.name || '?').charAt(0).toUpperCase() }}
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block break-words text-sm font-semibold text-slate-900 dark:text-slate-100">{{ cat.name }}</span>
                                <span class="block truncate text-xs text-slate-500 dark:text-slate-400">{{ [cat.category, cat.brand].filter(Boolean).join(' · ') || '-' }}</span>
                                <span class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                                    <Badge :label="`${cat.units_total ?? 0} ${t('equipment.units')}`" color="primary" />
                                    <span v-if="(cat.items_count ?? 0) > 1">{{ cat.items_count }} {{ t('equipment.lots') }}</span>
                                </span>
                            </span>
                        </Link>
                        <div class="flex shrink-0 flex-col items-end justify-between gap-1">
                            <span v-if="canSeeMoney" class="text-sm font-semibold tabular-nums text-slate-700 dark:text-slate-200">{{ formatMoney(cat.purchase_price) }}</span>
                            <div class="flex items-center gap-1">
                                <IconButton v-if="can('equipment', 'edit')" :href="route('equipment.catalogs.edit', cat.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                                <IconButton v-if="can('equipment', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = cat.id" />
                            </div>
                        </div>
                    </li>
                    <li v-if="!catalogs.data?.length" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</li>
                </ul>
                <Pagination :links="catalogs" />
            </div>

            <!-- Catalog table. Column priority: below xl (the sidebar opens at lg, so lg is
                 narrower than md) category + brand ride under the name. -->
            <div v-else :class="{ 'opacity-60': filtering }" :aria-busy="filtering" class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 transition-opacity dark:ring-slate-800">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="w-10 px-3 py-3 text-start">
                                    <input
                                        type="checkbox"
                                        :checked="allSelected"
                                        :aria-label="t('select_all')"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800"
                                        @change="toggleAll"
                                    />
                                </th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                                <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('category') }}</th>
                                <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('brand') }}</th>
                                <th v-if="canSeeMoney" class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('price') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('items') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="cat in catalogs.data"
                                :key="cat.id"
                                class="hover:bg-slate-50 dark:hover:bg-slate-800"
                                :class="selected.includes(cat.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''"
                            >
                                <td class="w-10 px-3 py-3">
                                    <input
                                        type="checkbox"
                                        :checked="selected.includes(cat.id)"
                                        :aria-label="t('select_item', { name: cat.name })"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800"
                                        @change="toggleOne(cat.id)"
                                    />
                                </td>
                                <td class="min-w-[12rem] px-3 py-3">
                                    <Link :href="route('equipment.catalogs.show', cat.id)" :data-help="'eq-catalog-link-' + cat.id" class="break-words text-sm font-medium text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ cat.name }}</Link>
                                    <span class="block text-xs text-slate-500 dark:text-slate-400 xl:hidden">{{ [cat.category, cat.brand].filter(Boolean).join(' · ') || '-' }}</span>
                                </td>
                                <td class="hidden px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">{{ cat.category }}</td>
                                <td class="hidden px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">{{ cat.brand || '-' }}</td>
                                <td v-if="canSeeMoney" class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums">{{ formatMoney(cat.purchase_price) }}</td>
                                <!-- Units is the figure that means something; a lot row can hold 100 dossards. -->
                                <td class="whitespace-nowrap px-3 py-3 text-end text-sm">
                                    <span class="font-semibold tabular-nums">{{ cat.units_total ?? 0 }}</span>
                                    <span class="ms-1 text-xs text-slate-400">{{ t('equipment.units') }}</span>
                                    <span v-if="(cat.items_count ?? 0) > 1" class="block text-xs text-slate-400">
                                        {{ cat.items_count }} {{ t('equipment.lots') }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-end">
                                    <div class="flex items-center justify-end gap-0.5">
                                        <IconButton :href="route('equipment.catalogs.show', cat.id)" icon="eye" :label="t('details')" variant="primary" plain size="sm" icon-only />
                                        <IconButton v-if="can('equipment', 'edit')" :href="route('equipment.catalogs.edit', cat.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                                        <IconButton v-if="can('equipment', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = cat.id" />
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!catalogs.data?.length">
                                <td :colspan="canSeeMoney ? 7 : 6" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-4"><Pagination :links="catalogs" /></div>
            </div>
        </div>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
        <ConfirmModal
            :show="bulkDeletePending"
            :message="t('confirm_bulk_material_delete', { count: selected.length })"
            :confirm-label="t('delete_selected')"
            @confirm="bulkDestroy"
            @cancel="bulkDeletePending = false"
        />

        <!-- Import equipments modal -->
        <Teleport to="body">
            <div v-if="showImport" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showImport = false">
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('import') }} — {{ t('equipments') }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ t('import_equipments_hint') }}</p>
                    <form @submit.prevent="submitImport" class="mt-4 space-y-4">
                        <input
                            type="file"
                            accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                            @change="onImportFile"
                            required
                            data-help="eq-import-file"
                            class="w-full text-sm text-slate-600 dark:text-slate-300 file:me-4 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-primary-700 hover:file:bg-primary-100 dark:file:bg-primary-500/10 dark:file:text-primary-300 dark:hover:file:bg-primary-500/15"
                        />
                        <p v-if="importForm.errors.file" class="text-sm text-rose-600 dark:text-rose-400">{{ importForm.errors.file }}</p>
                        <div class="flex items-center justify-between gap-3 pt-2">
                            <ExportMenu :href="route('equipment.catalogs.import.template')" :label="t('download_template')" align="left" data-help="eq-import-template" />
                            <div class="flex gap-2">
                                <button type="button" @click="showImport = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                                <button type="submit" data-help="eq-import-submit" :disabled="importForm.processing || !importForm.file" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">{{ t('import') }}</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>
