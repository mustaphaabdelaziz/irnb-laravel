<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SubscriptionTabs from '@/Components/SubscriptionTabs.vue';
import Pagination from '@/Components/Pagination.vue';
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ref } from 'vue';
import { useListFilters } from '@/Composables/useListFilters';
import { useCan } from '@/Composables/useCan';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({
    handouts: Object,
    filters: { type: Object, default: () => ({}) },
});

const search = ref(props.filters?.search ?? '');
const active = ref(props.filters?.active ?? '');
const { loading } = useListFilters('handouts.index', () => ({ search: search.value, active: active.value }), {
    only: ['handouts', 'filters'],
});

const deleteId = ref(null);
function destroy() {
    router.delete(route('handouts.destroy', deleteId.value), { onFinish: () => { deleteId.value = null; } });
}
</script>

<template>
    <Head :title="t('handouts')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('handouts') }}</h1>
                <IconButton v-if="can('handouts', 'add')" :href="route('handouts.create')" icon="plus" :label="t('handout.add')" variant="primary" data-help="handouts-new" />
            </div>
        </template>

        <SubscriptionTabs current="handouts" />

        <div class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800" :class="{ 'opacity-60': loading }">
            <div class="flex flex-wrap items-center gap-2 border-b border-slate-100 px-4 py-3 dark:border-slate-800">
                <input :value="search" @input="search = $event.target.value" type="search" :placeholder="t('handout.search')" :aria-label="t('search')"
                    class="w-56 rounded-lg border border-slate-300 px-3 py-1.5 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900" />
                <select v-model="active" class="rounded-lg border-slate-300 py-1.5 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900">
                    <option value="">{{ t('handout.all_active') }}</option>
                    <option value="active">{{ t('handout.active') }}</option>
                    <option value="inactive">{{ t('handout.inactive') }}</option>
                </select>
            </div>

            <p v-if="!handouts.data.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('handout.empty') }}</p>

            <PhoneCardList v-else-if="isPhone" bare :items="handouts.data" :href="(h) => route('handouts.show', h.id)">
                <template #title="{ item: h }">{{ h.name }}</template>
                <template #meta="{ item: h }">
                    <span>{{ t('handout.pieces') }}: {{ h.pieces_count }}</span>
                    <span>{{ t('handout.state.taken') }}: {{ h.counts.taken }}</span>
                    <span>{{ t('handout.state.partial') }}: {{ h.counts.partial }}</span>
                    <span>{{ t('handout.state.not_taken') }}: {{ h.counts.not_taken }}</span>
                </template>
            </PhoneCardList>

            <div v-else class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.name') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.pieces') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.state.taken') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.state.partial') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('handout.state.not_taken') }}</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="h in handouts.data" :key="h.id" class="hover:bg-slate-50 dark:hover:bg-slate-800">
                            <td class="px-4 py-3 text-sm font-medium">
                                <Link :href="route('handouts.show', h.id)" class="text-primary-600 hover:underline dark:text-primary-300">{{ h.name }}</Link>
                                <Badge v-if="!h.is_active" :label="t('handout.inactive')" color="slate" class="ms-2" />
                                <span v-if="h.branches?.length" class="ms-2 text-xs text-slate-500 dark:text-slate-400">{{ h.branches.map((b) => b.localized_name || b.name).join(' · ') }}</span>
                            </td>
                            <td class="px-4 py-3 text-end text-sm tabular-nums">{{ h.pieces_count }}</td>
                            <td class="px-4 py-3 text-end text-sm tabular-nums text-emerald-700 dark:text-emerald-400">{{ h.counts.taken }}</td>
                            <td class="px-4 py-3 text-end text-sm tabular-nums text-amber-700 dark:text-amber-400">{{ h.counts.partial }}</td>
                            <td class="px-4 py-3 text-end text-sm tabular-nums text-slate-600 dark:text-slate-300">{{ h.counts.not_taken }}</td>
                            <td class="px-4 py-3 text-end">
                                <div class="inline-flex items-center gap-1">
                                    <IconButton :href="route('handouts.show', h.id)" icon="eye" :label="t('view')" plain size="sm" icon-only />
                                    <IconButton v-if="can('handouts', 'edit')" :href="route('handouts.edit', h.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                                    <IconButton v-if="can('handouts', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = h.id" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="handouts.links" class="mt-4" />

        <ConfirmModal :show="deleteId !== null" :title="t('delete')" :message="t('handout.delete_confirm')" :confirm-label="t('delete')"
            @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
