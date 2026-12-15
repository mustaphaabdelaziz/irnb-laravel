<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Badge from '@/Components/Badge.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import RentalTypeBadge from '@/Components/RentalTypeBadge.vue';
import ReturnRentalModal from '@/Components/ReturnRentalModal.vue';
import ExportMenu from '@/Components/ExportMenu.vue';
import IconButton from '@/Components/IconButton.vue';
import PageActions from '@/Components/PageActions.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useBulkSelection } from '@/Composables/useBulkSelection';
import { useCan } from '@/Composables/useCan';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';
import { ref, watch, computed } from 'vue';
import { localDateKey, localToday } from '@/lib/localDate';
import { stateLabel as stateLabelOf } from '@/lib/stateLabel';

const { t } = useI18n();
const isPhone = useIsPhone();
const { can } = useCan();
const { formatMoney } = useFormatMoney();

const { accountLabel } = useFinanceAccountLabel();

const props = defineProps({
    catalog: Object,
    availableCount: Number,
    totalQuantity: Number,
    // Units out with someone / units of lots under repair (the condition strip).
    rentedCount: { type: Number, default: 0 },
    underRepairCount: { type: Number, default: 0 },
    storageLocations: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    // Finance → view (D4): without it the server sends no price, no register
    // and refuses the expense, so the price and expense fields are hidden.
    canSeeMoney: { type: Boolean, default: false },
    players: { type: Array, default: () => [] },
});

// Count-tracked catalogs (dossards, balls) get the quantity-first workflow;
// serialized ones keep the original one-row-per-unit screens.
const isSerialized = computed(() => !!props.catalog.requires_serial);
// Mirrors ReceiveStockRequest::MAX_NUMBERED_UNITS.
const MAX_NUMBERED_UNITS = 200;

// Rent dropdown: show full name + membership id (and birthdate) instead of a raw id.
const playerOptions = computed(() => props.players.map((p) => ({
    value: p.id,
    label: `${p.fullname || ''} — ${p.membership_id || ''}${p.birthdate ? ' (' + p.birthdate + ')' : ''}`.trim(),
})));


// How many units sit in each condition, so a count-tracked catalog can show
// "Good 15 / Fair 2 / Damaged 3" without inventing per-unit identities.
const conditionBreakdown = computed(() => {
    const totals = {};
    for (const item of props.catalog.items ?? []) {
        const key = item.condition || 'Good';
        totals[key] = (totals[key] ?? 0) + (item.quantity ?? 1);
    }
    return Object.entries(totals).map(([condition, count]) => ({ condition, count }));
});

const isDeletable = (item) => item.status !== 'Rented' && !item.open_rentals?.length;
const deletableItems = computed(() => (props.catalog.items ?? []).filter(isDeletable));
const {
    selected: selectedItems,
    allSelected: allItemsSelected,
    toggleAll: toggleAllItems,
    toggleOne: toggleItem,
    clear: clearItemSelection,
} = useBulkSelection(deletableItems);

const showRentModal = ref(false);
const selectedItem = ref(null);
const lostItemId = ref(null);
const foundItemId = ref(null);
const repairItemId = ref(null);
const fixedItemId = ref(null);
// What the unit is like coming back from the repairer; «جيد» unless changed.
const fixedCondition = ref('Good');
const bulkDeleteItemsPending = ref(false);

// The serial the first received unit will get (serial catalogs only).
const serialPreview = ref('');

async function fetchSerialPreview() {
    serialPreview.value = '…';
    try {
        const params = new URLSearchParams({
            catalog_id: props.catalog.id,
            purchase_date: receiveForm.purchase_date,
        });
        const res = await fetch(`/equipment/items/preview-serial?${params.toString()}`, {
            headers: { Accept: 'application/json' },
        });
        serialPreview.value = res.ok ? (await res.json()).serial : '';
    } catch {
        serialPreview.value = '';
    }
}

const rentForm = useForm({
    equipment_item_id: '',
    // Player (from the team) or External (free-text person from outside).
    rentable_type: 'Player',
    rentable_id: '',
    external_name: '',
    external_phone: '',
    // 'rental' is a temporary loan with a due date; 'assignment' is equipment
    // given to someone to work with, open-ended.
    type: 'rental',
    quantity: 1,
    checkout_date: localToday(),
    // How many days it is expected to be out; drives the overdue flag.
    expected_days: '',
    notes: '',
});

// The expected return date, shown read-only so the user sees when it is due.
const expectedReturnDate = computed(() => {
    if (!rentForm.checkout_date || !rentForm.expected_days) return null;
    const d = new Date(`${rentForm.checkout_date}T00:00:00`);
    d.setDate(d.getDate() + Number(rentForm.expected_days));
    return localDateKey(d);
});

const showReceiveModal = ref(false);

function openReceive() {
    showReceiveModal.value = true;
    if (isSerialized.value) fetchSerialPreview();
}

const receiveForm = useForm({
    catalog_id: props.catalog.id,
    // Serial catalogs: several units are named "{designation} N".
    designation: '',
    quantity: 1,
    unit_price: props.catalog.purchase_price || '',
    purchase_date: localToday(),
    condition: 'New',
    location: '',
    branch_ids: [],
    // Recording an expense is an explicit choice when receiving material.
    record_expense: false,
    finance_account_id: props.financeAccounts[0]?.id || '',
    received_via: '',
    notes: '',
});

function doReceive() {
    receiveForm
        .transform((data) => ({
            ...data,
            received_via: data.record_expense ? 'purchase' : data.received_via,
        }))
        .post(route('equipment.stock.receive'), {
            onSuccess: () => {
                showReceiveModal.value = false;
                receiveForm.reset('notes', 'quantity', 'designation');
            },
        });
}

const showSplitModal = ref(false);

const splitForm = useForm({
    quantity: 1,
    condition: 'Damaged',
    notes: '',
});

function openSplit(item) {
    selectedItem.value = item;
    splitForm.quantity = 1;
    splitForm.condition = 'Damaged';
    splitForm.notes = '';
    splitForm.clearErrors();
    showSplitModal.value = true;
}

function doSplit() {
    splitForm.post(route('equipment.stock.split', selectedItem.value.id), {
        onSuccess: () => { showSplitModal.value = false; },
    });
}

/**
 * Soft warning only. Clubs lend across branches constantly, so this never
 * blocks — a hard block would just train people to untag equipment.
 */
const crossBranchWarning = computed(() => {
    if (rentForm.rentable_type !== 'Player' || !rentForm.rentable_id) return null;

    const lotBranches = (selectedItem.value?.branches ?? []).map((b) => b.id);
    if (lotBranches.length === 0) return null; // club-wide gear suits everyone

    const player = props.players.find((p) => p.id === rentForm.rentable_id);
    const playerBranches = player?.branch_ids ?? [];
    if (playerBranches.length === 0) return null;

    const shares = playerBranches.some((id) => lotBranches.includes(id));
    return shares ? null : t('equipment.cross_branch_warning');
});

const showEditModal = ref(false);
const deleteItemId = ref(null);

const editItemForm = useForm({
    designation: '',
    purchase_date: '',
    condition: 'Good',
    location: '',
    notes: '',
});

const editLocationOptions = computed(() => {
    const opts = [...props.storageLocations];
    const current = editItemForm.location;
    if (current && !opts.includes(current)) opts.unshift(current);
    return opts;
});

function openEdit(item) {
    selectedItem.value = item;
    editItemForm.designation = item.designation || '';
    editItemForm.purchase_date = item.purchase_date ? String(item.purchase_date).slice(0, 10) : '';
    editItemForm.condition = item.condition || 'Good';
    editItemForm.location = item.location || '';
    editItemForm.notes = item.notes || '';
    editItemForm.clearErrors();
    showEditModal.value = true;
}

function submitEdit() {
    editItemForm.put(route('equipment.items.update', selectedItem.value.id), {
        onSuccess: () => { showEditModal.value = false; },
    });
}

function deleteItem() {
    const id = deleteItemId.value;
    deleteItemId.value = null;
    router.delete(route('equipment.items.destroy', id), { preserveState: false });
}

function bulkDeleteItems() {
    router.post(route('equipment.items.bulk-destroy'), { ids: selectedItems.value }, {
        preserveState: false,
        onSuccess: () => {
            bulkDeleteItemsPending.value = false;
            clearItemSelection();
        },
    });
}

function openRent(item) {
    selectedItem.value = item;
    rentForm.equipment_item_id = item.id;
    rentForm.quantity = 1;
    rentForm.clearErrors();
    showRentModal.value = true;
}

function doRent() {
    rentForm.post(route('equipment.items.rent'), {
        onSuccess: () => {
            showRentModal.value = false;
            rentForm.reset('rentable_id', 'external_name', 'external_phone', 'expected_days', 'notes', 'quantity');
        },
    });
}

// One lot can be out with several people; Return acts on the chosen rental.
const returningRental = ref(null);
function openReturn(item, rental) {
    selectedItem.value = item;
    returningRental.value = rental;
}
const returningLabel = computed(() => selectedItem.value?.unique_identifier || selectedItem.value?.designation || props.catalog.name);

function sendToRepair(itemId) {
    repairItemId.value = null;
    router.post(route('equipment.items.repair', itemId), {}, {
        preserveState: false,
    });
}

function completeRepair(itemId) {
    fixedItemId.value = null;
    router.post(route('equipment.items.complete-repair', itemId), { condition: fixedCondition.value }, {
        preserveState: false,
    });
}

function markAsLost(itemId) {
    lostItemId.value = null;
    router.post(route('equipment.items.mark-lost', itemId), {}, {
        preserveState: false,
    });
}

function markAsFound(itemId) {
    foundItemId.value = null;
    router.post(route('equipment.items.mark-found', itemId), {}, {
        preserveState: false,
    });
}

// The serial's year follows the purchase date.
watch(() => receiveForm.purchase_date, () => {
    if (showReceiveModal.value && isSerialized.value) fetchSerialPreview();
});

// Work equipment is only ever assigned to a player; the server enforces the
// same rule, this just keeps the form from offering the invalid combination.
watch(() => rentForm.type, (type) => {
    if (type === 'assignment') rentForm.rentable_type = 'Player';
});

// Switching between a player and an external person invalidates the chosen id.
watch(() => rentForm.rentable_type, () => {
    rentForm.rentable_id = '';
    rentForm.external_name = '';
    rentForm.external_phone = '';
});

const statusColor = (s) => {
    const map = { Available: 'emerald', Rented: 'amber', 'Under Repair': 'slate', Lost: 'rose', Retired: 'slate' };
    return map[s] || 'slate';
};

const stateLabel = (v) => stateLabelOf(t, v);

// --- Item import (.xlsx or .csv, read on the server) ---
const showImport = ref(false);
const importForm = useForm({ file: null, record_expense: false, finance_account_id: props.financeAccounts[0]?.id || '' });

function onImportFile(e) {
    importForm.clearErrors();
    importForm.file = e.target.files?.[0] ?? null;
}

function submitImport() {
    importForm.post(route('equipment.items.import', props.catalog.id), {
        forceFormData: true,
        onSuccess: () => { showImport.value = false; importForm.reset(); },
    });
}
</script>

<template>
    <Head :title="catalog.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <Link :href="route('equipment.catalogs.index')" class="text-slate-400 dark:text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">
                        <svg class="h-5 w-5 rtl:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                    </Link>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ catalog.name }}</h1>
                </div>
                <PageActions primary-first>
                    <!-- One way in for every catalog: on a serial catalog it numbers each unit. -->
                    <IconButton v-if="can('equipment', 'edit')" icon="upload" :label="t('import')" data-help="eq-units-import" @click="showImport = true" />
                    <ExportMenu :href="route('equipment.items.export', catalog.id)" :label="t('export')" data-help="eq-units-export" />
                    <IconButton v-if="can('equipment', 'edit')" :href="route('equipment.catalogs.edit', catalog.id)" icon="pencil" :label="t('edit')" />
                    <template #primary>
                        <IconButton v-if="can('equipment', 'edit')" icon="plus" :label="t('equipment.receive_stock')" variant="primary" data-help="eq-receive" @click="openReceive" />
                    </template>
                </PageActions>
            </div>
        </template>

        <div class="space-y-6">
            <!-- Catalog info -->
            <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-xs font-medium uppercase text-slate-500 dark:text-slate-400">{{ t('category') }}</p>
                        <p class="mt-1 text-sm font-medium text-slate-900 dark:text-slate-100">{{ catalog.category }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-slate-500 dark:text-slate-400">{{ t('brand') }}</p>
                        <p class="mt-1 text-sm text-slate-900 dark:text-slate-100">{{ catalog.brand || '-' }}</p>
                    </div>
                    <div v-if="canSeeMoney">
                        <p class="text-xs font-medium uppercase text-slate-500 dark:text-slate-400">{{ t('price') }}</p>
                        <p class="mt-1 text-sm text-slate-900 dark:text-slate-100">{{ formatMoney(catalog.purchase_price) }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase text-slate-500 dark:text-slate-400">{{ t('available') }} / {{ t('total') }}</p>
                        <!-- Units, not rows: one lot can hold 100 dossards. -->
                        <p class="mt-1 text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                            {{ availableCount }} / {{ totalQuantity }}
                            <span class="font-normal text-slate-400">{{ t('equipment.units') }}</span>
                        </p>
                    </div>
                </div>

                <!-- Condition strip: the operational truth for counted stock. -->
                <div v-if="conditionBreakdown.length" class="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 dark:border-slate-800 pt-4">
                    <span v-for="row in conditionBreakdown" :key="row.condition"
                        class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 dark:bg-slate-800 px-3 py-1 text-xs">
                        <span class="text-slate-500 dark:text-slate-400">{{ stateLabel(row.condition) }}</span>
                        <span class="font-semibold text-slate-900 dark:text-slate-100">{{ row.count }}</span>
                    </span>
                    <span v-if="rentedCount > 0" class="inline-flex items-center gap-1.5 rounded-full bg-amber-100 dark:bg-amber-500/20 px-3 py-1 text-xs">
                        <span class="text-amber-700 dark:text-amber-300">{{ t('rented') }}</span>
                        <span class="font-semibold text-amber-900 dark:text-amber-200">{{ rentedCount }}</span>
                    </span>
                    <!-- In the club but not lendable: never counted as rented. -->
                    <span v-if="underRepairCount > 0" class="inline-flex items-center gap-1.5 rounded-full bg-slate-200 dark:bg-slate-700 px-3 py-1 text-xs">
                        <span class="text-slate-600 dark:text-slate-300">{{ stateLabel('Under Repair') }}</span>
                        <span class="font-semibold text-slate-900 dark:text-slate-100">{{ underRepairCount }}</span>
                    </span>
                </div>

                <p v-if="catalog.description" class="mt-4 text-sm text-slate-600 dark:text-slate-300">{{ catalog.description }}</p>
            </div>

            <!-- Items table -->
            <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4 dark:border-slate-800">
                    <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('items') }}</h3>
                    <div v-if="selectedItems.length" class="flex items-center gap-3">
                        <span class="text-sm font-medium text-primary-700 dark:text-primary-300">
                            {{ t('selected_count', { count: selectedItems.length }) }}
                        </span>
                        <IconButton v-if="can('equipment', 'delete')" icon="trash" :label="t('delete_selected')" variant="danger" @click="bulkDeleteItemsPending = true" />
                    </div>
                </div>
                <div v-if="!catalog.items?.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</div>
                <!-- Phones: one card per unit / lot (same pattern as the players list) -->
                <ul v-else-if="isPhone" class="divide-y divide-slate-100 dark:divide-slate-800">
                    <li v-for="item in catalog.items" :key="item.id" class="flex gap-3 px-4 py-3"
                        :class="selectedItems.includes(item.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''">
                        <input
                            type="checkbox"
                            :checked="selectedItems.includes(item.id)"
                            :disabled="!isDeletable(item)"
                            :aria-label="t('select_item', { name: item.unique_identifier || item.designation || catalog.name })"
                            class="mt-1 h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 disabled:cursor-not-allowed disabled:opacity-40 dark:border-slate-600 dark:bg-slate-800"
                            @change="toggleItem(item.id)"
                        />
                        <div class="min-w-0 flex-1 space-y-1.5">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p v-if="isSerialized" class="break-all font-mono text-xs text-slate-500 dark:text-slate-400" dir="ltr">{{ item.unique_identifier }}</p>
                                    <p class="break-words text-sm font-semibold text-slate-900 dark:text-slate-100">{{ item.designation || catalog.name }}</p>
                                </div>
                                <span class="shrink-0 whitespace-nowrap text-sm tabular-nums">
                                    <span class="font-semibold text-slate-900 dark:text-slate-100">{{ item.available_quantity ?? 0 }}</span>
                                    <span class="text-slate-400"> / {{ item.quantity ?? 1 }}</span>
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500 dark:text-slate-400">
                                <Badge :label="stateLabel(item.status)" :color="statusColor(item.status)" />
                                <span>{{ stateLabel(item.condition) }}</span>
                                <span v-if="!item.branches?.length">· {{ t('equipment.all_branches') }}</span>
                                <template v-else>
                                    <span v-for="b in item.branches" :key="b.id">· {{ b.localized_name || b.name }}</span>
                                </template>
                            </div>
                            <ul v-if="item.open_rentals?.length" class="space-y-1 text-sm text-slate-600 dark:text-slate-300">
                                <li v-for="r in item.open_rentals" :key="r.id" class="flex flex-wrap items-center gap-1.5">
                                    <RentalTypeBadge :type="r.type" />
                                    <span class="min-w-0 break-words">{{ r.recipient_name || '—' }}</span>
                                    <span v-if="(r.quantity ?? 1) > 1" class="text-xs text-slate-400">({{ r.quantity - (r.returned_quantity ?? 0) }})</span>
                                    <IconButton v-if="can('equipment', 'edit')" icon="back" :label="t('return')" variant="success" plain size="sm" icon-only @click="openReturn(item, r)" />
                                </li>
                            </ul>
                            <div class="-ms-1.5 flex flex-wrap items-center gap-0.5">
                                <!-- Driven by available units, not status: a lot of 20 with 10 out is still lendable. -->
                                <IconButton v-if="(item.available_quantity ?? 0) > 0 && can('equipment', 'edit')" icon="send" :label="t('rent')" variant="primary" plain size="sm" icon-only @click="openRent(item)" />
                                <IconButton v-if="(item.quantity ?? 1) > 1 && (item.available_quantity ?? 0) > 0 && can('equipment', 'edit')" icon="alert" :label="t('equipment.mark_damaged')" plain size="sm" icon-only @click="openSplit(item)" />
                                <IconButton v-if="item.status === 'Available' && !item.open_rentals?.length && can('equipment', 'edit')" icon="wrench" :label="t('send_to_repair')" plain size="sm" icon-only @click="repairItemId = item.id" />
                                <IconButton v-if="item.status === 'Under Repair' && can('equipment', 'edit')" icon="check" :label="t('mark_fixed')" variant="success" plain size="sm" icon-only @click="fixedCondition = 'Good'; fixedItemId = item.id" />
                                <IconButton v-if="['Available','Rented'].includes(item.status) && can('equipment', 'edit')" icon="xcircle" :label="t('lost')" variant="danger" plain size="sm" icon-only @click="lostItemId = item.id" />
                                <IconButton v-if="item.status === 'Lost' && can('equipment', 'edit')" icon="restore" :label="t('restore')" variant="success" plain size="sm" icon-only @click="foundItemId = item.id" />
                                <IconButton :href="route('equipment.items.history', item.id)" icon="calendar" :label="t('history')" plain size="sm" icon-only />
                                <IconButton v-if="can('equipment', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(item)" />
                                <IconButton v-if="!item.open_rentals?.length && can('equipment', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteItemId = item.id" />
                            </div>
                        </div>
                    </li>
                </ul>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <!-- Column priority: below xl (the sidebar opens at lg, so lg is narrower than md)
                                     condition + branches move under the designation so the table fits;
                                     overflow-x stays as a safety net. -->
                                <th class="w-10 px-3 py-3 text-start">
                                    <input
                                        type="checkbox"
                                        :checked="allItemsSelected"
                                        :disabled="!deletableItems.length"
                                        :aria-label="t('select_all')"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 disabled:cursor-not-allowed disabled:opacity-40 dark:border-slate-600 dark:bg-slate-800"
                                        @change="toggleAllItems"
                                    />
                                </th>
                                <th v-if="isSerialized" class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('identifier') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('designation') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('equipment.quantity') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('status') }}</th>
                                <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('condition') }}</th>
                                <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('branches') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('equipment.holder') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr
                                v-for="item in catalog.items"
                                :key="item.id"
                                :class="selectedItems.includes(item.id) ? 'bg-primary-50/50 dark:bg-primary-900/10' : ''"
                            >
                                <td class="w-10 px-3 py-3">
                                    <input
                                        type="checkbox"
                                        :checked="selectedItems.includes(item.id)"
                                        :disabled="!isDeletable(item)"
                                        :aria-label="t('select_item', { name: item.unique_identifier || item.designation || catalog.name })"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 disabled:cursor-not-allowed disabled:opacity-40 dark:border-slate-600 dark:bg-slate-800"
                                        @change="toggleItem(item.id)"
                                    />
                                </td>
                                <td v-if="isSerialized" class="px-3 py-3 font-mono text-sm text-slate-700 dark:text-slate-200">{{ item.unique_identifier }}</td>
                                <td class="min-w-[8rem] px-3 py-3 text-sm text-slate-700 dark:text-slate-200">
                                    {{ item.designation || '—' }}
                                    <!-- Below xl the condition and branch columns are hidden: their info sits here. -->
                                    <span class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500 dark:text-slate-400 xl:hidden">
                                        <span>{{ stateLabel(item.condition) }}</span>
                                        <span v-if="!item.branches?.length">· {{ t('equipment.all_branches') }}</span>
                                        <template v-else>
                                            <span v-for="b in item.branches" :key="b.id">· {{ b.localized_name || b.name }}</span>
                                        </template>
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums">
                                    <span class="font-semibold text-slate-900 dark:text-slate-100">{{ item.available_quantity ?? 0 }}</span>
                                    <span class="text-slate-400"> / {{ item.quantity ?? 1 }}</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3"><Badge :label="stateLabel(item.status)" :color="statusColor(item.status)" /></td>
                                <td class="hidden px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">{{ stateLabel(item.condition) }}</td>
                                <td class="hidden px-3 py-3 text-sm xl:table-cell">
                                    <!-- No tags means club-wide, not missing data. -->
                                    <span v-if="!item.branches?.length" class="text-xs text-slate-400">{{ t('equipment.all_branches') }}</span>
                                    <span v-else class="flex flex-wrap gap-1">
                                        <span v-for="b in item.branches" :key="b.id"
                                            class="rounded bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 text-xs text-slate-600 dark:text-slate-300">
                                            {{ b.localized_name || b.name }}
                                        </span>
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-sm text-slate-600 dark:text-slate-300">
                                    <!-- Every open rental of the lot, each with its own Return. -->
                                    <ul v-if="item.open_rentals?.length" class="space-y-1">
                                        <li v-for="r in item.open_rentals" :key="r.id" class="flex flex-wrap items-center gap-1.5">
                                            <RentalTypeBadge :type="r.type" />
                                            <span>{{ r.recipient_name || '—' }}</span>
                                            <span v-if="(r.quantity ?? 1) > 1" class="text-xs text-slate-400">({{ r.quantity - (r.returned_quantity ?? 0) }})</span>
                                            <IconButton v-if="can('equipment', 'edit')" icon="back" :label="t('return')" variant="success" plain size="sm" icon-only :data-help="'eq-holder-return-' + r.id" @click="openReturn(item, r)" />
                                        </li>
                                    </ul>
                                    <span v-else>-</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end">
                                    <!-- icon-only: a name sliding open would widen the column and shift the whole table.
                                         Up to 9 actions: below xl they wrap into rows of four instead of widening the table. -->
                                    <div class="ms-auto flex max-w-[7.5rem] flex-wrap items-center justify-end gap-0.5 xl:max-w-none">
                                        <!-- Driven by available units, not status: a lot of 20 with 10 out is still lendable. -->
                                        <IconButton v-if="(item.available_quantity ?? 0) > 0 && can('equipment', 'edit')" icon="send" :label="t('rent')" variant="primary" plain size="sm" icon-only :data-help="'eq-rent-' + item.id" @click="openRent(item)" />
                                        <IconButton v-if="(item.quantity ?? 1) > 1 && (item.available_quantity ?? 0) > 0 && can('equipment', 'edit')" icon="alert" :label="t('equipment.mark_damaged')" plain size="sm" icon-only :data-help="'eq-split-' + item.id" @click="openSplit(item)" />
                                        <IconButton v-if="item.status === 'Available' && !item.open_rentals?.length && can('equipment', 'edit')" icon="wrench" :label="t('send_to_repair')" plain size="sm" icon-only :data-help="'eq-repair-' + item.id" @click="repairItemId = item.id" />
                                        <IconButton v-if="item.status === 'Under Repair' && can('equipment', 'edit')" icon="check" :label="t('mark_fixed')" variant="success" plain size="sm" icon-only :data-help="'eq-fixed-' + item.id" @click="fixedCondition = 'Good'; fixedItemId = item.id" />
                                        <IconButton v-if="['Available','Rented'].includes(item.status) && can('equipment', 'edit')" icon="xcircle" :label="t('lost')" variant="danger" plain size="sm" icon-only :data-help="'eq-lost-' + item.id" @click="lostItemId = item.id" />
                                        <IconButton v-if="item.status === 'Lost' && can('equipment', 'edit')" icon="restore" :label="t('restore')" variant="success" plain size="sm" icon-only :data-help="'eq-restore-' + item.id" @click="foundItemId = item.id" />
                                        <IconButton :href="route('equipment.items.history', item.id)" icon="calendar" :label="t('history')" plain size="sm" icon-only :data-help="'eq-history-' + item.id" />
                                        <IconButton v-if="can('equipment', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(item)" />
                                        <IconButton v-if="!item.open_rentals?.length && can('equipment', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteItemId = item.id" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <Teleport to="body">

            <!-- Edit Item Modal -->
            <div v-if="showEditModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showEditModal = false">
                <div class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('edit') }} — {{ selectedItem?.unique_identifier }}</h3>
                    <form @submit.prevent="submitEdit" class="mt-4 space-y-3">
                        <div>
                            <InputLabel :value="t('designation')" />
                            <TextInput v-model="editItemForm.designation" class="mt-1 w-full" />
                            <InputError :message="editItemForm.errors.designation" class="mt-1" />
                        </div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <InputLabel :value="t('purchase_date')" />
                                <TextInput v-model="editItemForm.purchase_date" type="date" class="mt-1 w-full" />
                                <InputError :message="editItemForm.errors.purchase_date" class="mt-1" />
                            </div>
                            <div>
                                <InputLabel :value="t('condition')" />
                                <select v-model="editItemForm.condition" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                    <option v-for="c in ['New','Good','Fair','Poor','Damaged']" :key="c" :value="c">{{ stateLabel(c) }}</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <InputLabel :value="t('location')" />
                            <select v-model="editItemForm.location" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="">—</option>
                                <option v-for="loc in editLocationOptions" :key="loc" :value="loc">{{ loc }}</option>
                            </select>
                        </div>
                        <div>
                            <InputLabel :value="t('notes')" />
                            <textarea v-model="editItemForm.notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                        </div>
                        <div class="flex justify-end gap-3 pt-2">
                            <button type="button" @click="showEditModal = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                            <PrimaryButton :disabled="editItemForm.processing">{{ t('save') }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Rent Modal -->
            <div v-if="showRentModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showRentModal = false">
                <div class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                        {{ t('rent') }} — {{ selectedItem?.unique_identifier || selectedItem?.designation || catalog.name }}
                    </h3>
                    <form @submit.prevent="doRent" class="mt-4 space-y-3">
                        <!-- A rental comes back by a date; an assignment is open-ended. -->
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" data-help="eq-rent-rental" @click="rentForm.type = 'rental'"
                                :class="rentForm.type === 'rental' ? 'bg-primary-100 dark:bg-primary-500/25 border-primary-500 text-primary-800 dark:text-primary-100' : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800 text-slate-600 dark:text-slate-300'"
                                class="rounded-lg border px-3 py-2 text-sm font-medium transition-colors">{{ t('equipment.rental') }}</button>
                            <button type="button" data-help="eq-rent-assignment" @click="rentForm.type = 'assignment'"
                                :class="rentForm.type === 'assignment' ? 'bg-primary-100 dark:bg-primary-500/25 border-primary-500 text-primary-800 dark:text-primary-100' : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800 text-slate-600 dark:text-slate-300'"
                                class="rounded-lg border px-3 py-2 text-sm font-medium transition-colors">{{ t('equipment.assignment') }}</button>
                        </div>
                        <p v-if="rentForm.type === 'assignment'" class="text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.assignment_hint') }}</p>

                        <!-- Recipient: a team player, or a free-text person from outside the club. -->
                        <div class="grid gap-2" :class="rentForm.type === 'rental' ? 'grid-cols-2' : 'grid-cols-1'">
                            <button type="button" data-help="eq-rent-player-btn" @click="rentForm.rentable_type = 'Player'"
                                :class="rentForm.rentable_type === 'Player' ? 'bg-slate-100 dark:bg-slate-800 border-slate-400' : 'border-slate-200 dark:border-slate-800'"
                                class="rounded-lg border px-3 py-2 text-sm text-slate-700 dark:text-slate-200">{{ t('player') }}</button>
                            <button v-if="rentForm.type === 'rental'" type="button" data-help="eq-rent-external-btn" @click="rentForm.rentable_type = 'External'"
                                :class="rentForm.rentable_type === 'External' ? 'bg-slate-100 dark:bg-slate-800 border-slate-400' : 'border-slate-200 dark:border-slate-800'"
                                class="rounded-lg border px-3 py-2 text-sm text-slate-700 dark:text-slate-200">{{ t('external_person') }}</button>
                        </div>
                        <p v-if="rentForm.type === 'assignment'" class="text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.assignment_player_only') }}</p>
                        <InputError :message="rentForm.errors.rentable_type" class="mt-1" />

                        <div v-if="rentForm.rentable_type === 'Player'" data-help="eq-rent-player">
                            <InputLabel :value="t('player')" />
                            <SearchableSelect v-model="rentForm.rentable_id" :options="playerOptions" :placeholder="t('select_player')" />
                            <InputError :message="rentForm.errors.rentable_id" class="mt-1" />
                        </div>

                        <template v-else>
                            <div data-help="eq-rent-name">
                                <InputLabel :value="t('full_name')" />
                                <TextInput v-model="rentForm.external_name" class="mt-1 w-full" :placeholder="t('full_name')" required />
                                <InputError :message="rentForm.errors.external_name" class="mt-1" />
                            </div>
                            <div data-help="eq-rent-phone">
                                <InputLabel :value="t('phone')" />
                                <TextInput v-model="rentForm.external_phone" type="tel" class="mt-1 w-full" />
                                <InputError :message="rentForm.errors.external_phone" class="mt-1" />
                            </div>
                        </template>

                        <!-- Soft warning: never blocks. Clubs lend across branches constantly. -->
                        <p v-if="crossBranchWarning" class="rounded-lg bg-amber-50 dark:bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                            ⚠ {{ crossBranchWarning }}
                        </p>

                        <div v-if="(selectedItem?.quantity ?? 1) > 1" data-help="eq-rent-quantity">
                            <InputLabel :value="t('equipment.quantity')" />
                            <TextInput v-model="rentForm.quantity" type="number" min="1" :max="selectedItem?.available_quantity" class="mt-1 w-full" required />
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                {{ selectedItem?.available_quantity }} {{ t('equipment.available_of_total') }}
                            </p>
                            <InputError :message="rentForm.errors.quantity" class="mt-1" />
                        </div>

                        <div class="grid gap-3" :class="rentForm.type === 'rental' ? 'sm:grid-cols-2' : ''">
                            <div data-help="eq-rent-date">
                                <InputLabel :value="t('rental_date')" />
                                <TextInput v-model="rentForm.checkout_date" type="date" class="mt-1 w-full" />
                            </div>
                            <div v-if="rentForm.type === 'rental'" data-help="eq-rent-days">
                                <InputLabel :value="t('expected_rent_period')" />
                                <TextInput v-model="rentForm.expected_days" type="number" min="1" class="mt-1 w-full" :placeholder="t('days')" />
                                <p v-if="expectedReturnDate" class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                    {{ t('return_date') }}: {{ expectedReturnDate }}
                                </p>
                                <InputError :message="rentForm.errors.expected_days" class="mt-1" />
                            </div>
                        </div>
                        <div>
                            <InputLabel :value="t('notes')" />
                            <textarea v-model="rentForm.notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                        </div>
                        <div class="flex justify-end gap-3 pt-2">
                            <button type="button" @click="showRentModal = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                            <PrimaryButton data-help="eq-rent-save" :disabled="rentForm.processing">{{ t('rent') }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Return Modal -->
            <ReturnRentalModal :rental="returningRental" :title="returningLabel" :condition="selectedItem?.condition" @close="returningRental = null" />
        </Teleport>

        <!-- Import items modal -->
        <Teleport to="body">
            <div v-if="showImport" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showImport = false">
                <!-- No overflow-y-auto: it would clip the template format menu; the form is short. -->
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('import') }} — {{ catalog.name }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ t('import_items_hint') }}</p>
                    <form @submit.prevent="submitImport" class="mt-4 space-y-4">
                        <input
                            type="file"
                            accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                            @change="onImportFile"
                            required
                            data-help="eq-units-import-file"
                            class="w-full text-sm text-slate-600 dark:text-slate-300 file:me-4 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-primary-700 hover:file:bg-primary-100 dark:file:bg-primary-500/10 dark:file:text-primary-300 dark:hover:file:bg-primary-500/15"
                        />
                        <p v-if="importForm.errors.file" class="text-sm text-rose-600 dark:text-rose-400">{{ importForm.errors.file }}</p>

                        <label v-if="canSeeMoney" data-help="eq-units-import-expense" class="flex items-start gap-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 p-3">
                            <input type="checkbox" v-model="importForm.record_expense"
                                class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-primary-600 focus:ring-primary-500" />
                            <span>
                                <span class="block text-sm font-medium text-slate-900 dark:text-slate-100">{{ t('equipment.record_as_expense') }}</span>
                                <span class="block text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.import_expense_hint') }}</span>
                            </span>
                        </label>

                        <div v-if="canSeeMoney && importForm.record_expense" data-help="eq-units-import-caisse">
                            <InputLabel :value="t('source_register')" />
                            <select v-model="importForm.finance_account_id" required class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="" disabled>{{ t('select_cash_register') }}</option>
                                <option v-for="account in financeAccounts" :key="account.id" :value="account.id">
                                    {{ accountLabel(account) }}
                                </option>
                            </select>
                            <InputError :message="importForm.errors.finance_account_id" class="mt-1" />
                        </div>
                        <div class="flex items-center justify-between gap-3 pt-2">
                            <ExportMenu :href="route('equipment.items.import.template')" :label="t('download_template')" align="left" />
                            <div class="flex gap-2">
                                <button type="button" @click="showImport = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                                <button type="submit" :disabled="importForm.processing || !importForm.file" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">{{ t('import') }}</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <ConfirmModal :show="!!repairItemId" variant="primary" :confirm-label="t('confirm')" :message="t('send_to_repair_confirm')" @confirm="sendToRepair(repairItemId)" @cancel="repairItemId = null" />
        <ConfirmModal :show="!!fixedItemId" variant="primary" :confirm-label="t('confirm')" :message="t('mark_fixed_confirm')" @confirm="completeRepair(fixedItemId)" @cancel="fixedItemId = null">
            <div class="mt-4" data-help="eq-fixed-condition">
                <InputLabel :value="t('condition')" />
                <select v-model="fixedCondition" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                    <option v-for="c in ['New','Good','Fair','Poor','Damaged']" :key="c" :value="c">{{ stateLabel(c) }}</option>
                </select>
            </div>
        </ConfirmModal>
        <!-- Receive stock: the only path that can spend money, and only if asked to. -->
        <Teleport to="body">
            <div v-if="showReceiveModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showReceiveModal = false">
                <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('equipment.receive_stock') }} — {{ catalog.name }}</h3>
                    <form @submit.prevent="doReceive" class="mt-4 space-y-3">
                        <template v-if="isSerialized">
                            <div data-help="eq-rcv-serial">
                                <InputLabel :value="t('id_serial')" />
                                <div class="mt-1 flex items-center rounded-lg border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950 px-3 py-2 font-mono text-sm text-slate-700 dark:text-slate-200">
                                    {{ serialPreview || '—' }}
                                </div>
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('assigned_on_save') }}</p>
                            </div>
                            <div data-help="eq-rcv-designation">
                                <InputLabel :value="t('designation')" />
                                <TextInput v-model="receiveForm.designation" class="mt-1 w-full" :placeholder="t('designation_example')" />
                                <p v-if="Number(receiveForm.quantity) > 1" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.receive_designation_hint') }}</p>
                                <InputError :message="receiveForm.errors.designation" class="mt-1" />
                            </div>
                        </template>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div data-help="eq-rcv-quantity">
                                <InputLabel :value="t('equipment.quantity')" />
                                <TextInput v-model="receiveForm.quantity" type="number" min="1" :max="isSerialized ? MAX_NUMBERED_UNITS : undefined" class="mt-1 w-full" required />
                                <!-- A serial catalog gets one numbered row per unit, not one lot. -->
                                <p v-if="isSerialized" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.receive_numbered_hint', { max: MAX_NUMBERED_UNITS }) }}</p>
                                <InputError :message="receiveForm.errors.quantity" class="mt-1" />
                            </div>
                            <div v-if="canSeeMoney" data-help="eq-rcv-price">
                                <InputLabel :value="t('equipment.unit_price')" />
                                <TextInput v-model="receiveForm.unit_price" type="number" step="0.01" min="0" class="mt-1 w-full" />
                                <InputError :message="receiveForm.errors.unit_price" class="mt-1" />
                            </div>
                        </div>

                        <div class="grid gap-3 sm:grid-cols-2">
                            <div data-help="eq-rcv-date">
                                <InputLabel :value="t('date')" />
                                <TextInput v-model="receiveForm.purchase_date" type="date" class="mt-1 w-full" required />
                            </div>
                            <div data-help="eq-rcv-condition">
                                <InputLabel :value="t('condition')" />
                                <select v-model="receiveForm.condition" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                    <option v-for="c in ['New','Good','Fair','Poor','Damaged']" :key="c" :value="c">{{ stateLabel(c) }}</option>
                                </select>
                            </div>
                        </div>

                        <div data-help="eq-rcv-location">
                            <InputLabel :value="t('location')" />
                            <select v-model="receiveForm.location" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="">—</option>
                                <option v-for="loc in storageLocations" :key="loc" :value="loc">{{ loc }}</option>
                            </select>
                        </div>

                        <div v-if="branches.length" data-help="eq-rcv-branches">
                            <InputLabel :value="t('branches')" />
                            <div class="mt-2 flex flex-wrap gap-2">
                                <label v-for="b in branches" :key="b.id"
                                    class="relative inline-flex cursor-pointer items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm"
                                    :class="receiveForm.branch_ids.includes(b.id) ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/20 text-primary-800 dark:text-primary-100' : 'border-slate-200 dark:border-slate-800 text-slate-600 dark:text-slate-300'">
                                    <input type="checkbox" :value="b.id" v-model="receiveForm.branch_ids" class="peer sr-only" />
                                    <!-- Keyboard focus ring; a :has() selector here slowed style work on every page. -->
                                    <span class="pointer-events-none absolute -inset-px rounded-lg ring-primary-500 peer-focus-visible:ring-2" aria-hidden="true" />
                                    {{ b.name }}
                                </label>
                            </div>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.branch_hint') }}</p>
                        </div>

                        <label v-if="canSeeMoney" data-help="eq-rcv-expense" class="flex items-start gap-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 p-3">
                            <input type="checkbox" v-model="receiveForm.record_expense"
                                class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-primary-600 focus:ring-primary-500" />
                            <span>
                                <span class="block text-sm font-medium text-slate-900 dark:text-slate-100">{{ t('equipment.record_as_expense') }}</span>
                                <span class="block text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.record_as_expense_hint') }}</span>
                            </span>
                        </label>

                        <div v-if="canSeeMoney && receiveForm.record_expense" data-help="eq-rcv-caisse">
                            <InputLabel :value="t('source_register')" />
                            <select v-model="receiveForm.finance_account_id" required class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="" disabled>{{ t('select_cash_register') }}</option>
                                <option v-for="account in financeAccounts" :key="account.id" :value="account.id">
                                    {{ accountLabel(account) }}
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('expense_register_hint') }}</p>
                            <InputError :message="receiveForm.errors.finance_account_id" class="mt-1" />
                        </div>

                        <!-- Only asked when no money changed hands, so the reason is captured. -->
                        <div v-if="!receiveForm.record_expense" data-help="eq-rcv-source">
                            <InputLabel :value="t('equipment.received_via')" />
                            <select v-model="receiveForm.received_via" required class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="" disabled>{{ t('equipment.choose_source') }}</option>
                                <!-- With Finance → view a purchase is the "record as expense" box; without it, a plain source. -->
                                <option v-if="!canSeeMoney" value="purchase">{{ t('purchase') }}</option>
                                <option value="donation">{{ t('donation') }}</option>
                                <option value="opening_balance">{{ t('opening_balance') }}</option>
                                <option value="adjustment">{{ t('adjustment') }}</option>
                            </select>
                            <InputError :message="receiveForm.errors.received_via" class="mt-1" />
                        </div>

                        <div>
                            <InputLabel :value="t('notes')" />
                            <textarea v-model="receiveForm.notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                        </div>

                        <div class="flex justify-end gap-3 pt-2">
                            <button type="button" @click="showReceiveModal = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                            <PrimaryButton data-help="eq-rcv-save" :disabled="receiveForm.processing">{{ t('save') }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Split: reclassify part of a lot without touching the rest. -->
            <div v-if="showSplitModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="showSplitModal = false">
                <div class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('equipment.mark_damaged') }}</h3>
                    <form @submit.prevent="doSplit" class="mt-4 space-y-3">
                        <div data-help="eq-split-quantity">
                            <InputLabel :value="t('equipment.quantity')" />
                            <TextInput v-model="splitForm.quantity" type="number" min="1" :max="selectedItem?.available_quantity" class="mt-1 w-full" required />
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                {{ selectedItem?.available_quantity }} {{ t('equipment.available_of_total') }}
                            </p>
                            <InputError :message="splitForm.errors.quantity" class="mt-1" />
                        </div>
                        <div data-help="eq-split-condition">
                            <InputLabel :value="t('condition')" />
                            <div class="mt-2 grid grid-cols-5 gap-2">
                                <button v-for="c in ['New','Good','Fair','Poor','Damaged']" :key="c" type="button"
                                    @click="splitForm.condition = c"
                                    :class="splitForm.condition === c ? 'bg-primary-100 dark:bg-primary-500/25 border-primary-500 text-primary-800 dark:text-primary-100' : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800 text-slate-600 dark:text-slate-300'"
                                    class="rounded-lg border px-2 py-2 text-xs font-medium text-center transition-colors">{{ stateLabel(c) }}</button>
                            </div>
                        </div>
                        <div>
                            <InputLabel :value="t('notes')" />
                            <textarea v-model="splitForm.notes" data-help="eq-split-notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                        </div>
                        <div class="flex justify-end gap-3 pt-2">
                            <button type="button" @click="showSplitModal = false" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                            <PrimaryButton data-help="eq-split-save" :disabled="splitForm.processing">{{ t('save') }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>

        <ConfirmModal :show="!!lostItemId" variant="primary" :confirm-label="t('confirm')" :message="t('mark_lost_confirm')" @confirm="markAsLost(lostItemId)" @cancel="lostItemId = null" />
        <ConfirmModal :show="!!foundItemId" variant="primary" :confirm-label="t('confirm')" :message="t('restore_confirm')" @confirm="markAsFound(foundItemId)" @cancel="foundItemId = null" />
        <ConfirmModal :show="!!deleteItemId" :message="t('are_you_sure')" @confirm="deleteItem" @cancel="deleteItemId = null" />
        <ConfirmModal
            :show="bulkDeleteItemsPending"
            :message="t('confirm_bulk_item_delete', { count: selectedItems.length })"
            :confirm-label="t('delete_selected')"
            @confirm="bulkDeleteItems"
            @cancel="bulkDeleteItemsPending = false"
        />
    </AuthenticatedLayout>
</template>
