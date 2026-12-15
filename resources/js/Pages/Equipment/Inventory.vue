<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import StatTile from '@/Components/Dashboard/StatTile.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useIsPhone } from '@/Composables/useIsPhone';
import { stateLabel as stateLabelOf } from '@/lib/stateLabel';

const { t } = useI18n();
const stateLabel = (v) => stateLabelOf(t, v);
const { formatMoney } = useFormatMoney();
const isPhone = useIsPhone();

const props = defineProps({
    summary: Object,
    totalValue: { type: Number, default: 0 },
    valueByBranch: { type: Array, default: () => [] },
    clubWideValue: { type: Object, default: () => ({ units: 0, value: 0 }) },
    conditionBreakdown: Array,
    categoryBreakdown: Array,
    overdueRentals: Array,
    // Finance → view: the server sends no asset value without it.
    canSeeMoney: { type: Boolean, default: false },
});

// Club-wide stock belongs to no branch, so it is shown as its own row rather
// than being dropped by the branch join or folded into an arbitrary branch.
const hasBranchValues = computed(
    () => props.valueByBranch.length > 0 || (props.clubWideValue?.units ?? 0) > 0);

// Phone cards: the branch rows, then the club-wide row (same order as the table).
const valueRows = computed(() => [
    ...props.valueByBranch.map((row) => ({ key: 'b-' + row.branch, label: row.branch, units: row.units, value: row.value })),
    ...((props.clubWideValue?.units ?? 0) > 0
        ? [{ key: 'club', label: t('equipment.all_branches'), units: props.clubWideValue.units, value: props.clubWideValue.value, clubWide: true }]
        : []),
]);
</script>

<template>
    <Head :title="t('inventory_report')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <Link :href="route('equipment.catalogs.index')" class="text-lg text-slate-400 dark:text-slate-400 transition-colors hover:text-slate-600 dark:hover:text-slate-300 print:hidden">
                        <Icon name="back" class="rtl:rotate-180" />
                    </Link>
                    <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('inventory_report') }}</h1>
                </div>
                <IconButton icon="print" :label="t('print')" onclick="window.print()" class="print:hidden" data-help="eq-inv-print" />
            </div>
        </template>

        <div class="space-y-6">
            <!-- Stats -->
            <div class="grid gap-4 sm:grid-cols-3 xl:grid-cols-6" data-help="eq-inv-tiles">
                <StatTile :label="t('total')" :value="summary?.total || 0" icon="box" />
                <StatTile :label="t('available')" :value="summary?.available || 0" icon="check" tone="positive" />
                <StatTile :label="t('rented')" :value="summary?.rented || 0" icon="refresh" tone="warning" />
                <StatTile :label="t('under_repair')" :value="summary?.under_repair || 0" icon="wrench" tone="neutral" />
                <StatTile :label="t('lost')" :value="summary?.lost || 0" icon="xcircle" tone="negative" />
                <StatTile :label="t('damaged')" :value="summary?.damaged || 0" icon="alert" tone="neutral" />
            </div>

            <!-- Asset value: the roll-up the lot model and branch pivot make possible. -->
            <div v-if="canSeeMoney && (hasBranchValues || totalValue > 0)" data-help="eq-inv-value" class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('equipment.asset_value') }}</h3>
                    <p class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ formatMoney(totalValue) }}</p>
                </div>

                <div v-if="hasBranchValues" class="mt-4" :class="{ 'overflow-x-auto': !isPhone }">
                    <!-- Phones: one card per branch (PhoneCardList), same pattern as the players list -->
                    <PhoneCardList v-if="isPhone" :items="valueRows" item-key="key" bare class="-mx-4">
                        <template #title="{ item }"><span :class="{ 'font-normal italic text-slate-500 dark:text-slate-400': item.clubWide }">{{ item.label }}</span></template>
                        <template #meta="{ item }"><span>{{ t('equipment.units') }}: <span class="tabular-nums">{{ item.units }}</span></span></template>
                        <template #aside="{ item }">{{ formatMoney(item.value) }}</template>
                    </PhoneCardList>
                    <table v-else class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead>
                            <tr>
                                <th class="px-3 py-2 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('branch') }}</th>
                                <th class="px-3 py-2 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('equipment.units') }}</th>
                                <th class="px-3 py-2 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('value') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="row in valueByBranch" :key="row.branch">
                                <td class="px-3 py-2 text-sm text-slate-700 dark:text-slate-200">{{ row.branch }}</td>
                                <td class="px-3 py-2 text-end text-sm text-slate-600 dark:text-slate-300">{{ row.units }}</td>
                                <td class="px-3 py-2 text-end text-sm font-medium text-slate-900 dark:text-slate-100">{{ formatMoney(row.value) }}</td>
                            </tr>
                            <tr v-if="(clubWideValue?.units ?? 0) > 0" class="bg-slate-50 dark:bg-slate-950/50">
                                <td class="px-3 py-2 text-sm italic text-slate-500 dark:text-slate-400">{{ t('equipment.all_branches') }}</td>
                                <td class="px-3 py-2 text-end text-sm text-slate-600 dark:text-slate-300">{{ clubWideValue.units }}</td>
                                <td class="px-3 py-2 text-end text-sm font-medium text-slate-900 dark:text-slate-100">{{ formatMoney(clubWideValue.value) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="mt-2 text-xs text-slate-400">{{ t('equipment.asset_value_hint') }}</p>
                </div>
            </div>

            <!-- Overdue rentals warning -->
            <div v-if="overdueRentals?.length" data-help="eq-inv-overdue" class="rounded-2xl border border-rose-200 bg-rose-50 p-5 dark:border-rose-500/30 dark:bg-rose-500/10">
                <h3 class="flex items-center gap-2 text-base font-semibold text-rose-900 dark:text-rose-200"><Icon name="alert" class="text-lg text-rose-500 dark:text-rose-400" /> {{ t('overdue') }} ({{ overdueRentals.length }})</h3>
                <!-- Phones: one card per overdue loan (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" :items="overdueRentals" bare class="-mx-4 mt-3">
                    <template #title="{ item: r }">
                        {{ r.catalog?.name }}
                        <span v-if="r.unique_identifier" class="font-normal">({{ r.unique_identifier }})</span>
                        <span v-else-if="r.quantity > 1" class="font-normal text-rose-700 dark:text-rose-300">× {{ r.quantity }}</span>
                    </template>
                    <template #meta="{ item: r }">
                        <span v-if="r.rented_to?.name">{{ t('rented_to') }}: {{ r.rented_to.name }}</span>
                        <span class="font-medium text-rose-700 dark:text-rose-300">{{ t('due_date') }}: <span class="tabular-nums">{{ r.due_date }}</span></span>
                    </template>
                </PhoneCardList>
                <div v-else class="mt-3 overflow-x-auto">
                    <table class="min-w-full divide-y divide-rose-200 dark:divide-rose-500/20">
                        <thead>
                            <tr>
                                <th class="px-3 py-2 text-start text-xs font-semibold uppercase text-rose-600 dark:text-rose-300">{{ t('equipment') }}</th>
                                <th class="px-3 py-2 text-start text-xs font-semibold uppercase text-rose-600 dark:text-rose-300">{{ t('rented_to') }}</th>
                                <th class="px-3 py-2 text-start text-xs font-semibold uppercase text-rose-600 dark:text-rose-300">{{ t('due_date') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rose-100 dark:divide-rose-500/10">
                            <tr v-for="r in overdueRentals" :key="r.id">
                                <td class="px-3 py-2 text-sm text-rose-900 dark:text-rose-100">
                                    {{ r.catalog?.name }}
                                    <span v-if="r.unique_identifier">({{ r.unique_identifier }})</span>
                                    <span v-else-if="r.quantity > 1" class="text-rose-700 dark:text-rose-300">× {{ r.quantity }}</span>
                                </td>
                                <td class="px-3 py-2 text-sm text-rose-800 dark:text-rose-200">{{ r.rented_to?.name }}</td>
                                <td class="px-3 py-2 text-sm font-medium text-rose-700 dark:text-rose-300">{{ r.due_date }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Condition breakdown -->
            <div data-help="eq-inv-conditions" class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <h3 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('condition') }}</h3>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('condition') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('count') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="c in conditionBreakdown" :key="c.condition">
                                <td class="px-4 py-3 text-sm text-slate-900 dark:text-slate-100">{{ stateLabel(c.condition) }}</td>
                                <td class="px-4 py-3 text-end text-sm font-semibold text-slate-900 dark:text-slate-100">{{ c.count }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Category breakdown -->
            <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <h3 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('categories') }}</h3>
                <!-- Phones: one card per category (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" :items="categoryBreakdown || []" item-key="category" bare class="-mx-4">
                    <template #title="{ item: c }">{{ c.category }}</template>
                    <template #meta="{ item: c }">
                        <span class="text-emerald-700 dark:text-emerald-300">{{ t('available') }}: <span class="tabular-nums">{{ c.available }}</span></span>
                        <span class="text-amber-700 dark:text-amber-300">{{ t('rented') }}: <span class="tabular-nums">{{ c.rented }}</span></span>
                    </template>
                    <template #aside="{ item: c }">{{ c.total }}</template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('category') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('total') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('available') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('rented') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="c in categoryBreakdown" :key="c.category">
                                <td class="px-4 py-3 text-sm text-slate-900 dark:text-slate-100">{{ c.category }}</td>
                                <td class="px-4 py-3 text-end text-sm font-semibold">{{ c.total }}</td>
                                <td class="px-4 py-3 text-end text-sm text-emerald-700 dark:text-emerald-300">{{ c.available }}</td>
                                <td class="px-4 py-3 text-end text-sm text-amber-700 dark:text-amber-300">{{ c.rented }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
