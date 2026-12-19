<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import InstitutionFields from '@/Components/InstitutionFields.vue';
import Modal from '@/Components/Modal.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useListFilters } from '@/Composables/useListFilters';

// Schools, lycées, universities and training centres the players attend,
// picked in the academic section of the player page (owner, 2026-12-18).
const props = defineProps({
    institutions: { type: Array, default: () => [] },
    known: { type: Array, default: () => [] },
    wilayas: { type: Array, default: () => [] },
    communes: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
});

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

// Server-side, Arabic-spelling-insensitive search (name or city).
const search = ref(props.filters?.search ?? '');
const { loading } = useListFilters('institutions.index', () => ({ search: search.value }), {
    only: ['institutions', 'filters'],
});

const blank = () => ({ name: '', type: '', wilaya_id: '', city: '', address: '' });
const form = useForm(blank());
const open = ref(false);
const editingId = ref(null); // null = adding

function openAdd() {
    editingId.value = null;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    open.value = true;
}

function openEdit(institution) {
    editingId.value = institution.id;
    form.clearErrors();
    form.name = institution.name;
    form.type = institution.type ?? '';
    form.wilaya_id = institution.wilaya_id ?? '';
    form.city = institution.city ?? '';
    form.address = institution.address ?? '';
    open.value = true;
}

function submit() {
    form.transform((data) => ({
        name: data.name,
        type: data.type || null,
        wilaya_id: data.wilaya_id || null,
        city: data.city || null,
        address: data.address || null,
    }));
    const options = { preserveScroll: true, onSuccess: () => { open.value = false; } };
    if (editingId.value) {
        form.put(route('institutions.update', editingId.value), options);
    } else {
        form.post(route('institutions.store'), options);
    }
}

const deleteId = ref(null);
function destroy() {
    router.delete(route('institutions.destroy', deleteId.value), {
        preserveScroll: true,
        onFinish: () => { deleteId.value = null; },
    });
}

const wilayaName = (institution) => (institution.wilaya
    ? `${institution.wilaya.code} · ${institution.wilaya.localized_name || institution.wilaya.name}`
    : '');
</script>

<template>
    <Head :title="t('institutions')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-2">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('institutions') }}</h1>
                <IconButton v-if="can('institutions', 'add')" icon="plus" :label="t('inst.add')" variant="primary" @click="openAdd" />
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4" :class="{ 'opacity-60': loading }">
            <input :value="search" @input="search = $event.target.value" type="search" :placeholder="t('inst.filter_placeholder')" :aria-label="t('search')"
                class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm shadow-sm focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500 sm:w-72 dark:border-slate-700 dark:bg-slate-900" />

            <!-- Phones: one card per institution (PhoneCardList) -->
            <PhoneCardList v-if="isPhone" :items="institutions" :empty-text="search ? t('no_results') : t('inst.empty')">
                <template #title="{ item }">{{ item.name }}</template>
                <template #meta="{ item }">
                    <span v-if="item.type">{{ t(`inst.type.${item.type}`) }}</span>
                    <span v-if="item.city">{{ item.city }}</span>
                    <span v-if="item.wilaya">{{ wilayaName(item) }}</span>
                    <span>{{ t('inst.years_count') }}: <bdi dir="ltr" class="tabular-nums">{{ item.academic_years_count }}</bdi></span>
                </template>
                <template #below="{ item }">
                    <span v-if="item.address" class="break-words">{{ item.address }}</span>
                </template>
                <template #actions="{ item }">
                    <IconButton v-if="can('institutions', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(item)" />
                    <IconButton v-if="can('institutions', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                </template>
            </PhoneCardList>
            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                            <th class="px-4 py-3 text-start">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('type') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('state') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('city') }}</th>
                            <th class="hidden px-4 py-3 text-start xl:table-cell">{{ t('address') }}</th>
                            <th class="px-4 py-3 text-center">{{ t('inst.years_count') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="institution in institutions" :key="institution.id">
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ institution.name }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600 dark:text-slate-300">{{ institution.type ? t(`inst.type.${institution.type}`) : '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600 dark:text-slate-300">{{ wilayaName(institution) || '—' }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ institution.city || '—' }}</td>
                            <td class="hidden px-4 py-3 text-slate-600 xl:table-cell dark:text-slate-300">{{ institution.address || '—' }}</td>
                            <td class="px-4 py-3 text-center tabular-nums text-slate-600 dark:text-slate-300">{{ institution.academic_years_count }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-end">
                                <div class="inline-flex items-center gap-1">
                                    <IconButton v-if="can('institutions', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(institution)" />
                                    <IconButton v-if="can('institutions', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = institution.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!institutions.length">
                            <td colspan="7" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ search ? t('no_results') : t('inst.empty') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="open" max-width="lg" overflow-visible @close="open = false">
            <form class="p-6" @submit.prevent="submit">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editingId ? t('inst.edit') : t('inst.add') }}</h2>
                <div class="mt-4">
                    <InstitutionFields :form="form" :errors="form.errors" :wilayas="wilayas" :communes="communes" :known="known" :ignore-id="editingId" />
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="open = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
