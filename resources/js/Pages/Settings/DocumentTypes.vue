<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { ageRangeLabel } from '@/lib/documentAge';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t, locale } = useI18n();
const isPhone = useIsPhone();

const props = defineProps({
    documentTypes: { type: Array, default: () => [] },
    // [{ id, name }]
    branches: { type: Array, default: () => [] },
    // { [typeId]: { [branchId]: count } }: records that stop counting when a branch is unticked.
    recordsByBranch: { type: Object, default: () => ({}) },
});

// Every field the server accepts, with the value a new type starts from.
const FIELDS = {
    name: '',
    name_ar: '',
    name_fr: '',
    name_en: '',
    is_required: false,
    required_for_matches: false,
    validity: 'none',
    min_age: '',
    max_age: '',
    copies: 1,
    sort_order: 0,
    is_active: true,
    branch_ids: [],
};

const form = useForm({ ...FIELDS });
// null = modal closed, 0 = adding, otherwise the id being edited.
const editing = ref(null);
const deleteId = ref(null);

const validityLabels = computed(() => ({
    none: t('doc_validity_none'),
    season: t('doc_validity_season'),
    date: t('doc_validity_date'),
}));

const branchName = (id) => props.branches.find((branch) => branch.id === id)?.name ?? `#${id}`;

// Branches no active type is ticked for: a new branch starts with none.
const branchesWithoutDocuments = computed(() => props.branches.filter(
    (branch) => !props.documentTypes.some((type) => type.is_active && (type.branch_ids ?? []).includes(branch.id)),
));
const bannerNames = computed(() => branchesWithoutDocuments.value.map((branch) => branch.name).join(locale.value === 'ar' ? '، ' : ', '));

// Unticking a branch that holds records: say how many stop counting before saving.
const untickWarning = ref('');

function untickedWithRecords() {
    const type = props.documentTypes.find((row) => row.id === editing.value);
    if (!type) return [];
    const counts = props.recordsByBranch[type.id] ?? {};
    return (type.branch_ids ?? [])
        .filter((id) => !form.branch_ids.includes(id) && (counts[id] ?? 0) > 0)
        .map((id) => t('doc_untick_warning', { count: counts[id], branch: branchName(id) }));
}

const inputClass = 'mt-1 w-full rounded-lg border-slate-300 text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/40 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100';

// The full payload for a type (or for a blank one): the server expects every
// field on update, and an empty age box means "no limit on that side".
function payloadOf(type) {
    return Object.fromEntries(Object.keys(FIELDS).map((key) => {
        if (key === 'min_age' || key === 'max_age') return [key, type[key] ?? ''];
        if (key === 'branch_ids') return [key, [...(type.branch_ids ?? [])]];
        return [key, type[key] ?? FIELDS[key]];
    }));
}

function openCreate() {
    Object.assign(form, payloadOf(FIELDS));
    // A new type starts required in every branch (owner, 2026-11-07).
    form.branch_ids = props.branches.map((branch) => branch.id);
    form.clearErrors();
    editing.value = 0;
}

function openEdit(type) {
    Object.assign(form, payloadOf(type));
    form.clearErrors();
    editing.value = type.id;
}

function save(confirmed = false) {
    if (editing.value && !confirmed) {
        const warnings = untickedWithRecords();
        if (warnings.length) {
            untickWarning.value = warnings.join(' ');
            return;
        }
    }
    untickWarning.value = '';

    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; } };

    if (editing.value) {
        form.put(route('document-types.update', editing.value), options);
    } else {
        form.post(route('document-types.store'), options);
    }
}

function toggleActive(type) {
    router.put(route('document-types.update', type.id), { ...payloadOf(type), is_active: !type.is_active }, { preserveScroll: true });
}

function destroy() {
    const id = deleteId.value;
    deleteId.value = null;
    router.delete(route('document-types.destroy', id), { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('document_types')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('document_types') }}</h1>
                <IconButton data-help="doc-add" icon="plus" :label="t('doc_add_type')" variant="primary" @click="openCreate" />
            </div>
        </template>

        <div class="mx-auto max-w-5xl space-y-4">
            <p v-if="branchesWithoutDocuments.length" class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30">
                {{ t('doc_branches_without_documents', { names: bannerNames }) }}
            </p>
            <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
            <PhoneCardList v-if="isPhone" :items="documentTypes" :empty-text="t('no_results')">
                <template #title="{ item }">
                    <span :class="{ 'opacity-60': !item.is_active }">{{ item.localized_name || item.name }}</span>
                </template>
                <template #meta="{ item }">
                    <Badge v-if="!item.is_active" :label="t('inactive')" color="slate" />
                    <span class="font-mono">{{ item.code }}</span>
                    <span>{{ validityLabels[item.validity] || item.validity }}</span>
                    <span>{{ ageRangeLabel(t, item) ?? t('doc_all_ages') }}</span>
                    <span>{{ t('doc_copies') }}: {{ item.copies }}</span>
                    <span>{{ t('doc_records') }}: {{ item.player_documents_count }}</span>
                </template>
                <template #below="{ item }">
                    <div class="flex flex-wrap gap-1">
                        <Badge v-if="item.is_required" :label="t('doc_required')" color="primary" />
                        <Badge v-else :label="t('doc_optional')" color="slate" />
                        <Badge v-if="item.required_for_matches" :label="t('doc_required_for_matches')" color="amber" />
                    </div>
                    <div class="mt-1 flex flex-wrap gap-1">
                        <Badge v-for="id in item.branch_ids" :key="id" :label="branchName(id)" color="primary" />
                        <Badge v-if="!item.branch_ids?.length" :label="t('doc_no_branch')" color="slate" />
                    </div>
                </template>
                <template #actions="{ item }">
                    <IconButton icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(item)" />
                    <IconButton
                        :icon="item.is_active ? 'archive' : 'restore'"
                        :label="item.is_active ? t('doc_deactivate') : t('doc_activate')"
                        :variant="item.is_active ? 'neutral' : 'success'"
                        plain
                        size="sm"
                        icon-only
                        @click="toggleActive(item)"
                    />
                    <IconButton v-if="item.player_documents_count === 0" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                </template>
            </PhoneCardList>
            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr>
                            <!-- Column priority: below xl (the sidebar opens at lg, so lg is narrower than md)
                                 validity + age move under the name so the table fits; overflow-x stays as a safety net. -->
                            <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                            <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('doc_branches') }}</th>
                            <th class="px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('doc_required') }}</th>
                            <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('doc_validity') }}</th>
                            <th class="hidden px-3 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('doc_max_age') }}</th>
                            <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('doc_copies') }}</th>
                            <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('doc_records') }}</th>
                            <th class="px-3 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="type in documentTypes" :key="type.id" :data-help="type.code === 'photo' ? 'doc-row-photo' : null" :class="{ 'opacity-60': !type.is_active }">
                            <td class="px-3 py-3">
                                <p class="text-sm font-medium text-slate-900 dark:text-slate-100">
                                    {{ type.localized_name || type.name }}
                                    <span v-if="!type.is_active" class="ms-2 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t('inactive') }}</span>
                                </p>
                                <p class="font-mono text-xs text-slate-400">{{ type.code }}</p>
                                <p class="mt-0.5 text-xs text-slate-500 dark:text-slate-400 xl:hidden">
                                    {{ validityLabels[type.validity] || type.validity }} · {{ ageRangeLabel(t, type) ?? t('doc_all_ages') }}
                                </p>
                            </td>
                            <td class="px-3 py-3">
                                <div class="flex max-w-xs flex-wrap gap-1">
                                    <Badge v-for="id in type.branch_ids" :key="id" :label="branchName(id)" color="primary" />
                                    <Badge v-if="!type.branch_ids?.length" :label="t('doc_no_branch')" color="slate" />
                                </div>
                            </td>
                            <td class="px-3 py-3">
                                <div class="flex flex-wrap gap-1">
                                    <Badge v-if="type.is_required" :label="t('doc_required')" color="primary" />
                                    <Badge v-else :label="t('doc_optional')" color="slate" />
                                    <Badge v-if="type.required_for_matches" :label="t('doc_required_for_matches')" color="amber" />
                                </div>
                            </td>
                            <td class="hidden px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">{{ validityLabels[type.validity] || type.validity }}</td>
                            <td class="hidden px-3 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">
                                {{ ageRangeLabel(t, type) ?? t('doc_all_ages') }}
                            </td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums text-slate-600 dark:text-slate-300">{{ type.copies }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums text-slate-600 dark:text-slate-300">{{ type.player_documents_count }}</td>
                            <td class="whitespace-nowrap px-3 py-3 text-end">
                                <!-- icon-only: a name sliding open would widen the column and shift the whole table -->
                                <div class="flex items-center justify-end gap-0.5">
                                    <IconButton icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(type)" />
                                    <IconButton
                                        :icon="type.is_active ? 'archive' : 'restore'"
                                        :label="type.is_active ? t('doc_deactivate') : t('doc_activate')"
                                        :variant="type.is_active ? 'neutral' : 'success'"
                                        plain
                                        size="sm"
                                        icon-only
                                        @click="toggleActive(type)"
                                    />
                                    <!-- Refused server-side too while any player has a record of this type. -->
                                    <IconButton v-if="type.player_documents_count === 0" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = type.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!documentTypes.length">
                            <td colspan="8" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="lg" @close="editing = null">
            <form class="space-y-4 p-6" data-help="doc-modal" @submit.prevent="save()">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editing ? t('doc_edit_type') : t('doc_add_type') }}</h3>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <InputLabel :value="t('name')" />
                        <TextInput v-model="form.name" data-help="doc-name" class="mt-1 w-full" required />
                        <InputError :message="form.errors.name" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel value="العربية" />
                        <TextInput v-model="form.name_ar" class="mt-1 w-full" dir="rtl" />
                    </div>
                    <div>
                        <InputLabel value="Français" />
                        <TextInput v-model="form.name_fr" class="mt-1 w-full" />
                    </div>
                    <div>
                        <InputLabel value="English" />
                        <TextInput v-model="form.name_en" class="mt-1 w-full" />
                    </div>
                    <div>
                        <InputLabel :value="t('doc_validity')" />
                        <select v-model="form.validity" data-help="doc-validity" :class="inputClass">
                            <option v-for="(label, value) in validityLabels" :key="value" :value="value">{{ label }}</option>
                        </select>
                        <InputError :message="form.errors.validity" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('doc_age_min')" />
                        <input v-model="form.min_age" data-help="doc-min-age" type="number" min="1" max="99" :class="inputClass" />
                        <InputError :message="form.errors.min_age" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('doc_age_max')" />
                        <input v-model="form.max_age" data-help="doc-max-age" type="number" min="1" max="99" :class="inputClass" />
                        <InputError :message="form.errors.max_age" class="mt-1" />
                    </div>
                    <!-- Right under the two age boxes: it used to sit under the order box and read as its hint. -->
                    <p class="text-xs text-slate-500 dark:text-slate-400 sm:col-span-2">{{ t('doc_age_hint') }}</p>
                    <div>
                        <InputLabel :value="t('doc_copies')" />
                        <input v-model="form.copies" data-help="doc-copies" type="number" min="1" max="99" :class="inputClass" />
                        <InputError :message="form.errors.copies" class="mt-1" />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('doc_copies_raise_hint') }}</p>
                    </div>
                    <div>
                        <InputLabel :value="t('sort_order')" />
                        <input v-model="form.sort_order" type="number" min="0" :class="inputClass" />
                        <InputError :message="form.errors.sort_order" class="mt-1" />
                    </div>
                    <fieldset v-if="branches.length" data-help="doc-branches" class="sm:col-span-2">
                        <legend class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('doc_branches') }}</legend>
                        <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('doc_branches_hint') }}</p>
                        <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <label v-for="branch in branches" :key="branch.id" class="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                                <input v-model="form.branch_ids" :value="branch.id" :data-help="'doc-branch-' + branch.id" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                {{ branch.name }}
                            </label>
                        </div>
                        <InputError :message="form.errors.branch_ids" class="mt-1" />
                    </fieldset>
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input v-model="form.is_required" data-help="doc-required" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                        {{ t('doc_required') }}
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input v-model="form.required_for_matches" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                        {{ t('doc_required_for_matches') }}
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                        {{ t('active') }}
                    </label>
                </div>

                <div class="flex justify-end gap-3">
                    <SecondaryButton type="button" @click="editing = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton data-help="doc-save" :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
        <ConfirmModal :show="!!untickWarning" :message="untickWarning" @confirm="save(true)" @cancel="untickWarning = ''" />
    </AuthenticatedLayout>
</template>
