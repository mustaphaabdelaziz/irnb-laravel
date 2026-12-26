<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import TripModal from './Partials/TripModal.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useFormatDate } from '@/Composables/useFormatDate';
import { asList } from '@/Composables/useListFilters';
import { tagText } from '@/lib/serviceTags';

const props = defineProps({
    service: { type: Object, required: true },
    trips: { type: Array, default: () => [] },
    totals: { type: Object, default: () => ({ count: 0 }) },
    range: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});

const { t } = useI18n();
const { can } = useCan();
const { formatMoney } = useFormatMoney();
const { formatDate } = useFormatDate();
const isPhone = useIsPhone();
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const field = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const lookups = computed(() => ({ branches: props.branches, categories: props.categories, groups: props.groups }));

// Filters live in the URL; every change reloads the trips.
const filters = reactive({
    from: props.range.from,
    to: props.range.to,
    link_type: asList(props.filters?.link_type),
    category_id: asList(props.filters?.category_id),
    branch_id: asList(props.filters?.branch_id),
});
// A cleared date input sends '' and the server falls back to the season: show what it used.
watch(() => props.range, (range) => {
    if (filters.from !== range.from) filters.from = range.from;
    if (filters.to !== range.to) filters.to = range.to;
});
watch(filters, () => {
    router.get(route('services.show', props.service.id), { ...filters }, {
        preserveState: true, preserveScroll: true, replace: true, only: ['trips', 'totals', 'range', 'filters'],
    });
}, { deep: true });

const linkTypeOptions = computed(() => ['training_session', 'game', 'activity', 'none'].map((value) => ({ value, label: t(`svc.link_type.${value}`) })));
const categoryOptions = computed(() => props.categories.map((c) => ({ value: c.id, label: c.name })));
const branchOptions = computed(() => props.branches.map((b) => ({ value: b.id, label: b.name })));

const tripOpen = ref(false);
const editingTrip = ref(null);
const deleteTripId = ref(null);
function openTrip(trip = null) {
    editingTrip.value = trip;
    tripOpen.value = true;
}
function destroyTrip() {
    router.delete(route('services.trips.destroy', [props.service.id, deleteTripId.value]), {
        preserveScroll: true, onFinish: () => { deleteTripId.value = null; },
    });
}

const stateBadge = {
    cancelled: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    removed: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
};
const linkText = (trip) => (trip.linked_type ? (trip.link_label ?? t(`svc.link_type.${trip.linked_type}`)) : '');
</script>

<template>
    <Head :title="service.name" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <Link :href="route('services.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('svc.back') }}</Link>
                    <h1 class="truncate text-xl font-bold text-slate-900 dark:text-slate-100">{{ service.name }}</h1>
                </div>
                <div v-if="can('services', 'add') && service.is_active" class="flex flex-wrap items-center gap-2">
                    <IconButton :href="route('services.bulk.create', service.id)" icon="calendar" :label="t('svc.bulk_add')" data-help="svc-bulk-add" />
                    <PrimaryButton data-help="svc-add-trip" @click="openTrip()">{{ t('svc.add_trip') }}</PrimaryButton>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section :class="card" class="flex flex-wrap gap-x-8 gap-y-2 text-sm">
                <div><span class="text-slate-500 dark:text-slate-400">{{ t('svc.supplier') }}:</span> <span class="font-medium">{{ service.supplier_name }}</span></div>
                <div v-if="canSeeMoney"><span class="text-slate-500 dark:text-slate-400">{{ t('svc.default_price') }}:</span> <span class="font-medium tabular-nums">{{ formatMoney(service.default_price) }}</span></div>
                <div v-if="tagText(service, lookups)"><span class="text-slate-500 dark:text-slate-400">{{ t('svc.default_tags') }}:</span> <span class="font-medium">{{ tagText(service, lookups) }}</span></div>
                <div v-if="!service.is_active" class="font-medium text-slate-500">{{ t('svc.inactive') }}</div>
            </section>

            <div class="grid grid-cols-1 gap-2 sm:flex sm:flex-wrap sm:items-center sm:gap-3">
                <label class="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                    <span>{{ t('svc.from') }}</span>
                    <input v-model="filters.from" type="date" :max="filters.to || undefined" :class="field" />
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400">
                    <span>{{ t('svc.to') }}</span>
                    <input v-model="filters.to" type="date" :min="filters.from || undefined" :class="field" />
                </label>
                <MultiSelectFilter v-model="filters.link_type" :options="linkTypeOptions" :label="t('svc.link_kind')" :placeholder="t('svc.all_link_types')" class="w-full min-w-0 sm:w-52 sm:flex-none" />
                <MultiSelectFilter v-if="branches.length > 1" v-model="filters.branch_id" :options="branchOptions" :label="t('svc.branch')" :placeholder="t('svc.all_branches')" class="w-full min-w-0 sm:w-48 sm:flex-none" />
                <MultiSelectFilter v-model="filters.category_id" :options="categoryOptions" :label="t('svc.category')" :placeholder="t('svc.all_categories')" class="w-full min-w-0 sm:w-52 sm:flex-none" />
            </div>

            <div class="flex flex-wrap gap-3 text-sm">
                <span class="rounded-full bg-slate-100 px-3 py-1 dark:bg-slate-800">{{ t('svc.trip_count') }}: <b class="tabular-nums">{{ totals.count }}</b></span>
                <span v-if="canSeeMoney" class="rounded-full bg-slate-100 px-3 py-1 dark:bg-slate-800">{{ t('svc.trip_total') }}: <b class="tabular-nums">{{ formatMoney(totals.sum) }}</b></span>
            </div>

            <p v-if="!trips.length" :class="card" class="text-center text-sm text-slate-500 dark:text-slate-400">{{ t('svc.no_trips') }}</p>

            <PhoneCardList v-else-if="isPhone" :items="trips">
                <template #title="{ item }">{{ formatDate(item.date) }}</template>
                <template #meta="{ item }">
                    <span v-if="linkText(item)">{{ linkText(item) }}</span>
                    <span v-if="item.link_state && stateBadge[item.link_state]" :class="stateBadge[item.link_state]" class="rounded-full px-2 py-0.5 text-xs font-semibold">{{ t(`svc.link_${item.link_state}`) }}</span>
                    <span v-if="tagText(item, lookups)">{{ tagText(item, lookups) }}</span>
                </template>
                <template #below="{ item }">{{ item.note }}</template>
                <template v-if="canSeeMoney" #aside="{ item }">{{ formatMoney(item.price) }}</template>
                <template #actions="{ item }">
                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="openTrip(item)" />
                    <IconButton v-if="can('services', 'delete')" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteTripId = item.id" />
                </template>
            </PhoneCardList>

            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ t('svc.trip_date') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.linked_to') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.default_tags') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.trip_note') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.price') }}</th>
                            <th class="px-4 py-3"><span class="sr-only">{{ t('actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="trip in trips" :key="trip.id">
                            <td class="whitespace-nowrap px-4 py-3">{{ formatDate(trip.date) }}</td>
                            <td class="px-4 py-3">
                                <span>{{ linkText(trip) }}</span>
                                <span v-if="trip.link_state && stateBadge[trip.link_state]" :class="stateBadge[trip.link_state]" class="ms-2 rounded-full px-2 py-0.5 text-xs font-semibold">{{ t(`svc.link_${trip.link_state}`) }}</span>
                            </td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ tagText(trip, lookups) }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ trip.note }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(trip.price) }}</td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-1">
                                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="openTrip(trip)" />
                                    <IconButton v-if="can('services', 'delete')" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteTripId = trip.id" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <TripModal :show="tripOpen" :service="service" :trip="editingTrip" :branches="branches" :categories="categories" :groups="groups"
            :can-see-money="canSeeMoney" @close="tripOpen = false" />
        <ConfirmModal :show="!!deleteTripId" :message="t('svc.delete_trip_confirm')" @confirm="destroyTrip" @cancel="deleteTripId = null" />
    </AuthenticatedLayout>
</template>
