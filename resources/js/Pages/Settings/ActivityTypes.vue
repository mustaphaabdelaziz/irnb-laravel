<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useCan } from '@/Composables/useCan';
import { Head, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ref } from 'vue';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

defineProps({ types: Array });

const editingId = ref(null);
const deleteId = ref(null);
const form = useForm({ name: '' });
const editForm = useForm({ name: '', sort_order: 0 });

function add() {
    form.post(route('activity-types.store'), { onSuccess: () => form.reset() });
}

function startEdit(type) {
    editingId.value = type.id;
    editForm.name = type.name;
    editForm.sort_order = type.sort_order;
}

function saveEdit(id) {
    editForm.put(route('activity-types.update', id), { onSuccess: () => { editingId.value = null; } });
}

function destroy() {
    router.delete(route('activity-types.destroy', deleteId.value), { onFinish: () => { deleteId.value = null; } });
}
</script>

<template>
    <Head :title="t('activity_types')" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('activity_types') }}</h1>
        </template>

        <div class="mx-auto max-w-3xl space-y-6">
            <form v-if="can('activity_types', 'add')" @submit.prevent="add" class="flex flex-wrap items-end gap-3 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="min-w-48 flex-1">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }}</label>
                    <TextInput v-model="form.name" class="mt-1 w-full" required data-help="atype-name" />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <PrimaryButton :disabled="form.processing" data-help="atype-add">{{ t('add') }}</PrimaryButton>
            </form>

            <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800" data-help="atype-list">
                <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" :items="types ?? []" bare :empty-text="t('no_results')">
                    <template #title="{ item }">{{ item.name }}</template>
                    <template #meta="{ item }">
                        <span>#{{ item.sort_order }}</span>
                        <span>{{ t('activities') }}: {{ item.activities_count }}</span>
                    </template>
                    <template #below="{ item }">
                        <div v-if="editingId === item.id" class="space-y-2">
                            <div class="flex gap-2">
                                <TextInput v-model="editForm.sort_order" type="number" min="0" class="w-16" />
                                <TextInput v-model="editForm.name" class="min-w-0 flex-1" />
                            </div>
                            <InputError :message="editForm.errors.name" />
                            <div class="flex justify-end gap-3">
                                <button @click="saveEdit(item.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400">{{ t('cancel') }}</button>
                            </div>
                        </div>
                    </template>
                    <template #actions="{ item }">
                        <template v-if="editingId !== item.id">
                            <IconButton v-if="can('activity_types', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="startEdit(item)" />
                            <IconButton v-if="can('activity_types', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only :disabled="item.activities_count > 0" @click="deleteId = item.id" />
                        </template>
                    </template>
                </PhoneCardList>
                <table v-else class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr>
                            <th data-help="atype-order-col" class="w-20 px-4 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">#</th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                            <th data-help="atype-count-col" class="px-4 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('activities') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="type in types" :key="type.id" :data-help="`atype-row-${type.id}`">
                            <td class="px-4 py-3 text-center text-sm text-slate-500 dark:text-slate-400">
                                <TextInput v-if="editingId === type.id" v-model="editForm.sort_order" type="number" min="0" class="w-16" data-help="atype-order-edit" />
                                <span v-else>{{ type.sort_order }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <div v-if="editingId === type.id" class="space-y-1">
                                    <TextInput v-model="editForm.name" class="w-full" data-help="atype-name-edit" />
                                    <InputError :message="editForm.errors.name" />
                                </div>
                                <span v-else class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ type.name }}</span>
                            </td>
                            <td class="px-4 py-3 text-center text-sm text-slate-600 dark:text-slate-300">{{ type.activities_count }}</td>
                            <td class="px-4 py-3 text-end">
                                <div v-if="editingId === type.id" class="flex justify-end gap-2">
                                    <button @click="saveEdit(type.id)" data-help="atype-save" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                    <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400">{{ t('cancel') }}</button>
                                </div>
                                <div v-else class="flex justify-end gap-2">
                                    <IconButton v-if="can('activity_types', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" :data-help="`atype-edit-${type.id}`" @click="startEdit(type)" />
                                    <IconButton v-if="can('activity_types', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" :disabled="type.activities_count > 0" :data-help="`atype-delete-${type.id}`" @click="deleteId = type.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!types?.length">
                            <td colspan="4" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
