<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { ref } from 'vue';
import { useCan } from '@/Composables/useCan';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({
    categories: Array,
});

const editingId = ref(null);
const deleteId = ref(null);

const form = useForm({ name: '', code: '', description: '' });
const editForm = useForm({ name: '', code: '', description: '' });

function addCategory() {
    form.post(route('equipment-categories.store'), {
        onSuccess: () => form.reset(),
    });
}

function startEdit(cat) {
    editingId.value = cat.id;
    editForm.name = cat.name;
    editForm.code = cat.code || '';
    editForm.description = cat.description || '';
}

function saveEdit(id) {
    editForm.put(route('equipment-categories.update', id), {
        onSuccess: () => { editingId.value = null; },
    });
}

function destroy() {
    router.delete(route('equipment-categories.destroy', deleteId.value), {
        onSuccess: () => { deleteId.value = null; },
    });
}
</script>

<template>
    <Head :title="t('equipment_categories')" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('equipment_categories') }}</h1>
        </template>

        <div class="mx-auto max-w-2xl space-y-6">
            <!-- Add form -->
            <form v-if="can('equipment_categories', 'add')" @submit.prevent="addCategory" class="flex flex-wrap items-end gap-3 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="flex-1">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }}</label>
                    <TextInput v-model="form.name" data-help="eqcat-name" class="mt-1 w-full" :placeholder="t('name')" required />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <div class="w-28">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('code') }}</label>
                    <TextInput v-model="form.code" data-help="eqcat-code" class="mt-1 w-full uppercase" placeholder="BALL" />
                    <InputError :message="form.errors.code" class="mt-1" />
                </div>
                <div class="flex-1">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('description') }}</label>
                    <TextInput v-model="form.description" data-help="eqcat-description" class="mt-1 w-full" :placeholder="t('description')" />
                </div>
                <PrimaryButton data-help="eqcat-add" :disabled="form.processing">{{ t('add') }}</PrimaryButton>
            </form>
            <p class="text-xs text-slate-500 dark:text-slate-400" data-help="eqcat-code-hint">{{ t('equipment.category_code_hint') }}</p>

            <!-- List -->
            <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" :items="categories ?? []" bare :empty-text="t('no_results')">
                    <template #title="{ item }">{{ item.name }}</template>
                    <template #meta="{ item }">
                        <span class="font-mono">{{ item.code || '-' }}</span>
                        <span>{{ t('equipments') }}: {{ item.catalogs_count }}</span>
                        <span v-if="item.description" class="basis-full">{{ item.description }}</span>
                    </template>
                    <template #below="{ item }">
                        <div v-if="editingId === item.id" class="space-y-2">
                            <div class="flex gap-2">
                                <TextInput v-model="editForm.name" class="min-w-0 flex-1" :placeholder="t('name')" />
                                <TextInput v-model="editForm.code" class="w-24 uppercase" :placeholder="t('code')" />
                            </div>
                            <TextInput v-model="editForm.description" class="w-full" :placeholder="t('description')" />
                            <div class="flex justify-end gap-3">
                                <button @click="saveEdit(item.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200">{{ t('cancel') }}</button>
                            </div>
                        </div>
                    </template>
                    <template #actions="{ item }">
                        <template v-if="editingId !== item.id">
                            <IconButton v-if="can('equipment_categories', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="startEdit(item)" />
                            <IconButton v-if="can('equipment_categories', 'delete')" icon="trash" :label="item.catalogs_count > 0 ? t('category_in_use') : t('delete')" variant="danger" plain size="sm" icon-only :disabled="item.catalogs_count > 0" @click="deleteId = item.id" />
                        </template>
                    </template>
                </PhoneCardList>
                <table v-else class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('code') }}</th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('description') }}</th>
                            <th class="px-4 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('equipments') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="cat in categories" :key="cat.id">
                            <td class="px-4 py-3">
                                <TextInput v-if="editingId === cat.id" v-model="editForm.name" class="w-full" />
                                <span v-else class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ cat.name }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <TextInput v-if="editingId === cat.id" v-model="editForm.code" class="w-24 uppercase" />
                                <span v-else class="font-mono text-sm text-slate-700 dark:text-slate-200">{{ cat.code || '-' }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <TextInput v-if="editingId === cat.id" v-model="editForm.description" class="w-full" />
                                <span v-else class="text-sm text-slate-600 dark:text-slate-300">{{ cat.description || '-' }}</span>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-bold text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ cat.catalogs_count }}</span>
                            </td>
                            <td class="px-4 py-3 text-end">
                                <div v-if="editingId === cat.id" class="flex justify-end gap-2">
                                    <button @click="saveEdit(cat.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                    <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200">{{ t('cancel') }}</button>
                                </div>
                                <div v-else class="flex justify-end gap-2">
                                    <IconButton v-if="can('equipment_categories', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="startEdit(cat)" />
                                    <IconButton v-if="can('equipment_categories', 'delete')" icon="trash" :label="cat.catalogs_count > 0 ? t('category_in_use') : t('delete')" variant="danger" plain size="sm" :disabled="cat.catalogs_count > 0" @click="deleteId = cat.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!categories?.length">
                            <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
