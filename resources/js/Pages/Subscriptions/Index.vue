<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import StatStrip from '@/Components/Dashboard/StatStrip.vue';
import SubscriptionTabs from '@/Components/SubscriptionTabs.vue';
import Pagination from '@/Components/Pagination.vue';
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import Icon from '@/Components/Icon.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { computed, nextTick, ref, watch } from 'vue';
import { asList, useListFilters } from '@/Composables/useListFilters';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const isPhone = useIsPhone();
const { formatMoney } = useFormatMoney();

const props = defineProps({
    strip: { type: Array, default: () => [] },
    subscriptions: Object,
    branches: { type: Array, default: () => [] },
    branchStats: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    seasons: { type: Array, default: () => [] },
});

// Multi-select filters: a subscription matching any checked value is listed.
const branchFilter = ref(asList(props.filters?.branch_id));
// Numbers, so the season option from the URL shows as selected.
const yearFilter = ref(asList(props.filters?.year));
const kindFilter = ref(asList(props.filters?.kind));
// A one-off charge has no season, so a season filter would hide them all:
// with only "exceptional" checked the season picker goes away.
const onlyExceptional = computed(() => kindFilter.value.length === 1 && kindFilter.value[0] === 'exceptional');
watch(onlyExceptional, (only) => { if (only) yearFilter.value = []; }, { immediate: true });
const branchOptions = computed(() => props.branches.map((b) => ({ value: b.id, label: b.localized_name || b.name })));
const kindOptions = computed(() => [
    { value: 'annual', label: t('subscription_kind_annual') },
    { value: 'exceptional', label: t('subscription_kind_exceptional') },
]);
const seasonOptions = computed(() => props.seasons.map((s) => ({ value: s.value, label: s.label })));

const { loading: filtering } = useListFilters('subscriptions.index', () => ({
    branch_id: branchFilter.value,
    year: yearFilter.value,
    kind: kindFilter.value,
}), { only: ['subscriptions', 'filters'] });

const branchName = (row) => row.branch_id === null ? t('no_branch') : row.name;

// A branch row narrows the list below to that branch and brings it into view.
const list = ref(null);
function showBranch(branchId) {
    branchFilter.value = [String(branchId)];
    nextTick(() => list.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}

const deleteId = ref(null);

function confirmDelete(id) {
    deleteId.value = id;
}

function destroy() {
    router.delete(route('subscriptions.destroy', deleteId.value), {
        onSuccess: () => { deleteId.value = null; },
    });
}
</script>

<template>
    <Head :title="t('subscriptions')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('subscriptions') }}</h1>
                <IconButton :href="route('subscriptions.create')" icon="plus" :label="t('add_subscription')" variant="primary" data-help="subscriptions-new" />
            </div>
        </template>

        <SubscriptionTabs current="subscriptions" />

        <StatStrip :tiles="strip || []" class="mb-4" />

        <div class="space-y-6">
            <!-- Per-branch financial breakdown -->
            <div v-if="branchStats.length" class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="border-b border-slate-100 dark:border-slate-800 px-5 py-4">
                    <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('branch_financial_state') }}</h3>
                    <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400">{{ t('branches_overlap_note') }}</p>
                </div>
                <!-- Phones: one card per branch (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare :items="branchStats" :item-key="(row) => row.branch_id ?? 'none'">
                    <template #title="{ item: row }">
                        <Link v-if="row.branch_id === null" :href="route('subscriptions.manual-debts')" :title="t('manual_debts')" class="inline-flex items-center gap-1 italic text-primary-600 hover:text-primary-800 hover:underline dark:text-primary-300 dark:hover:text-primary-200">
                            {{ branchName(row) }}
                            <Icon name="arrow" class="h-4 w-4 rtl:rotate-180" aria-hidden="true" />
                        </Link>
                        <button v-else type="button" :title="t('show_branch_subscriptions')" class="text-start text-slate-900 underline decoration-dotted decoration-slate-400 underline-offset-4 hover:text-primary-600 hover:decoration-solid dark:text-slate-100 dark:decoration-slate-500 dark:hover:text-primary-300" @click="showBranch(row.branch_id)">{{ branchName(row) }}</button>
                    </template>
                    <template #meta="{ item: row }">
                        <span>{{ t('owed') }}: <span class="tabular-nums">{{ formatMoney(row.owed) }}</span></span>
                        <span>{{ t('collected') }}: <span class="tabular-nums text-emerald-700 dark:text-emerald-400">{{ formatMoney(row.collected) }}</span></span>
                        <span>{{ t('players') }}: {{ row.players }}</span>
                        <span>{{ t('paid_rate') }}: {{ row.paid_rate }}%</span>
                    </template>
                    <template #aside="{ item: row }">
                        <span :title="t('outstanding_debt')" :class="row.outstanding > 0 ? 'text-rose-700 dark:text-rose-400' : 'font-normal text-slate-500 dark:text-slate-400'">{{ formatMoney(row.outstanding) }}</span>
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('branch') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('owed') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('collected') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('outstanding_debt') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('players') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('paid_rate') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="row in branchStats" :key="row.branch_id ?? 'none'" class="hover:bg-slate-50 dark:hover:bg-slate-800">
                                <td class="px-4 py-3 text-sm font-medium">
                                    <Link v-if="row.branch_id === null" :href="route('subscriptions.manual-debts')" :title="t('manual_debts')" class="inline-flex items-center gap-1 italic text-primary-600 hover:text-primary-800 hover:underline dark:text-primary-300 dark:hover:text-primary-200">
                                        {{ branchName(row) }}
                                        <Icon name="arrow" class="h-4 w-4 rtl:rotate-180" aria-hidden="true" />
                                    </Link>
                                    <button v-else type="button" :title="t('show_branch_subscriptions')" class="text-start text-slate-900 underline decoration-dotted decoration-slate-400 underline-offset-4 hover:text-primary-600 hover:decoration-solid dark:text-slate-100 dark:decoration-slate-500 dark:hover:text-primary-300" @click="showBranch(row.branch_id)">{{ branchName(row) }}</button>
                                </td>
                                <td class="px-4 py-3 text-end text-sm">{{ formatMoney(row.owed) }}</td>
                                <td class="px-4 py-3 text-end text-sm text-emerald-700 dark:text-emerald-400">{{ formatMoney(row.collected) }}</td>
                                <td class="px-4 py-3 text-end text-sm" :class="row.outstanding > 0 ? 'text-rose-700 dark:text-rose-400 font-semibold' : 'text-slate-500 dark:text-slate-400'">{{ formatMoney(row.outstanding) }}</td>
                                <td class="px-4 py-3 text-end text-sm text-slate-600 dark:text-slate-300">{{ row.players }}</td>
                                <td class="px-4 py-3 text-end text-sm text-slate-600 dark:text-slate-300">{{ row.paid_rate }}%</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Filters -->
            <div ref="list" class="flex scroll-mt-24 flex-wrap items-end gap-3">
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">{{ t('branch') }}</label>
                    <MultiSelectFilter v-model="branchFilter" :options="branchOptions" :placeholder="t('all_branches')" class="mt-1 w-48" />
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">{{ t('subscription_kind') }}</label>
                    <MultiSelectFilter v-model="kindFilter" collapse-all :options="kindOptions" :placeholder="t('all')" class="mt-1 w-44" />
                </div>
                <div v-if="!onlyExceptional">
                    <label class="block text-xs font-medium text-slate-500 dark:text-slate-400">{{ t('season') }}</label>
                    <MultiSelectFilter v-model="yearFilter" :options="seasonOptions" :placeholder="t('all')" class="mt-1 w-44" />
                </div>
            </div>

            <div :class="{ 'opacity-60': filtering }" :aria-busy="filtering" class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 transition-opacity dark:ring-slate-800">
                <!-- Phones: one card per subscription (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare :items="subscriptions.data || []" :href="(sub) => route('subscriptions.show', sub.id)">
                    <template #title="{ item: sub }">{{ sub.name }}</template>
                    <template #meta="{ item: sub }">
                        <Badge v-if="sub.kind === 'exceptional'" :label="t('subscription_kind_exceptional')" color="amber" />
                        <span v-else>{{ sub.year_label }}</span>
                        <span>{{ t('student_pricing') }}: <span class="tabular-nums">{{ formatMoney(sub.amount_student) }}</span></span>
                        <span>{{ t('worker_pricing') }}: <span class="tabular-nums">{{ formatMoney(sub.amount_worker) }}</span></span>
                    </template>
                    <template #below="{ item: sub }">
                        <div class="flex flex-wrap gap-1">
                            <Badge v-for="cat in sub.categories" :key="cat.id" :label="cat.localized_name || cat.name" color="primary" />
                            <span v-if="!sub.categories?.length" class="text-xs text-slate-400 dark:text-slate-400">{{ t('categories') }}: {{ t('all') }}</span>
                            <Badge v-for="b in sub.branches" :key="'b' + b.id" :label="b.localized_name || b.name" color="emerald" />
                            <span v-if="!sub.branches?.length" class="text-xs text-slate-400 dark:text-slate-400">{{ t('no_branch') }}</span>
                        </div>
                    </template>
                    <template #actions="{ item: sub }">
                        <IconButton :href="route('subscriptions.edit', sub.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                        <IconButton icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="confirmDelete(sub.id)" />
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('season') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('student_pricing') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('worker_pricing') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('categories') }}</th>
                                <th class="px-3 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('branches') }}</th>
                                <th class="px-3 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(sub, i) in subscriptions.data" :key="sub.id" class="hover:bg-slate-50 dark:hover:bg-slate-800">
                                <td class="px-3 py-3 text-sm font-medium text-slate-900 dark:text-slate-100">{{ sub.name }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-sm text-slate-600 dark:text-slate-300">
                                    <Badge v-if="sub.kind === 'exceptional'" :label="t('subscription_kind_exceptional')" color="amber" />
                                    <template v-else>{{ sub.year_label }}</template>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums">{{ formatMoney(sub.amount_student) }}</td>
                                <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums">{{ formatMoney(sub.amount_worker) }}</td>
                                <td class="px-3 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        <Badge v-for="cat in sub.categories" :key="cat.id" :label="cat.localized_name || cat.name" color="primary" />
                                        <span v-if="!sub.categories?.length" class="text-xs text-slate-400 dark:text-slate-400">{{ t('all') }}</span>
                                    </div>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        <Badge v-for="b in sub.branches" :key="b.id" :label="b.localized_name || b.name" color="emerald" />
                                        <span v-if="!sub.branches?.length" class="text-xs text-slate-400 dark:text-slate-400">{{ t('no_branch') }}</span>
                                    </div>
                                </td>
                                <!-- icon-only: a name sliding open would widen the column and shift the whole table -->
                                <td class="whitespace-nowrap px-3 py-3 text-end">
                                    <div class="flex items-center justify-end gap-0.5">
                                        <IconButton :href="route('subscriptions.show', sub.id)" icon="eye" :label="t('details')" variant="primary" plain size="sm" icon-only :data-help="i === 0 ? 'sub-open' : null" />
                                        <IconButton :href="route('subscriptions.edit', sub.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                                        <IconButton icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="confirmDelete(sub.id)" />
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!subscriptions.data?.length">
                                <td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-4">
                    <Pagination :links="subscriptions" />
                </div>
            </div>
        </div>

        <ConfirmModal
            :show="!!deleteId"
            :message="t('are_you_sure')"
            @confirm="destroy"
            @cancel="deleteId = null"
        />
    </AuthenticatedLayout>
</template>
