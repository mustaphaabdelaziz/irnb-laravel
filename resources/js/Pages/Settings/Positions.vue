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
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const isPhone = useIsPhone();

const props = defineProps({
    positions: Array,
    branches: Array,
});

const editingId = ref(null);
const deleteId = ref(null);

const form = useForm({ name: '', abbreviation: '', branch_id: '' });
const editForm = useForm({ name: '', abbreviation: '', branch_id: '' });

function addPosition() {
    form.post(route('positions.store'), {
        onSuccess: () => form.reset(),
    });
}

function startEdit(pos) {
    editingId.value = pos.id;
    editForm.name = pos.name;
    editForm.abbreviation = pos.abbreviation || '';
    editForm.branch_id = pos.branch_id ?? '';
}

function saveEdit(id) {
    editForm.put(route('positions.update', id), {
        onSuccess: () => { editingId.value = null; },
    });
}

function destroy() {
    router.delete(route('positions.destroy', deleteId.value), {
        onSuccess: () => { deleteId.value = null; },
    });
}
</script>

<template>
    <Head :title="t('positions')" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('positions') }}</h1>
        </template>

        <div class="mx-auto max-w-3xl space-y-6">
            <!-- Add form -->
            <form @submit.prevent="addPosition" class="flex flex-wrap items-end gap-3 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="w-40">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('comp.sport') }}</label>
                    <select v-model="form.branch_id" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                        <option value="">—</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.localized_name || b.name }}</option>
                    </select>
                </div>
                <div class="w-24">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('abbreviation') }}</label>
                    <TextInput v-model="form.abbreviation" class="mt-1 w-full" placeholder="GK" required />
                    <InputError :message="form.errors.abbreviation" class="mt-1" />
                </div>
                <div class="flex-1">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }}</label>
                    <TextInput v-model="form.name" class="mt-1 w-full" :placeholder="t('name')" required />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <PrimaryButton :disabled="form.processing">{{ t('add') }}</PrimaryButton>
            </form>

            <!-- List -->
            <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" :items="positions ?? []" bare :empty-text="t('no_results')">
                    <template #leading="{ item }">
                        <span class="shrink-0 rounded bg-slate-100 dark:bg-slate-800 px-2 py-0.5 font-mono text-xs font-bold text-slate-700 dark:text-slate-200">{{ item.abbreviation }}</span>
                    </template>
                    <template #title="{ item }">{{ item.name }}</template>
                    <template #meta="{ item }">
                        <span>{{ item.branch?.localized_name || item.branch?.name || '—' }}</span>
                    </template>
                    <template #below="{ item }">
                        <div v-if="editingId === item.id" class="space-y-2">
                            <select v-model="editForm.branch_id" :aria-label="t('comp.sport')" class="w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                                <option value="">—</option>
                                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.localized_name || b.name }}</option>
                            </select>
                            <div class="flex gap-2">
                                <TextInput v-model="editForm.abbreviation" class="w-16" :placeholder="t('abbreviation')" />
                                <TextInput v-model="editForm.name" class="min-w-0 flex-1" :placeholder="t('name')" />
                            </div>
                            <div class="flex justify-end gap-3">
                                <button @click="saveEdit(item.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200">{{ t('cancel') }}</button>
                            </div>
                        </div>
                    </template>
                    <template #actions="{ item }">
                        <template v-if="editingId !== item.id">
                            <IconButton icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="startEdit(item)" />
                            <IconButton icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                        </template>
                    </template>
                </PhoneCardList>
                <table v-else class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('comp.sport') }}</th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('abbreviation') }}</th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="pos in positions" :key="pos.id">
                            <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">
                                <select v-if="editingId === pos.id" v-model="editForm.branch_id" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                                    <option value="">—</option>
                                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.localized_name || b.name }}</option>
                                </select>
                                <span v-else>{{ pos.branch?.localized_name || pos.branch?.name || '—' }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <TextInput v-if="editingId === pos.id" v-model="editForm.abbreviation" class="w-16" />
                                <span v-else class="rounded bg-slate-100 dark:bg-slate-800 px-2 py-0.5 font-mono text-xs font-bold text-slate-700 dark:text-slate-200">{{ pos.abbreviation }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <TextInput v-if="editingId === pos.id" v-model="editForm.name" class="w-full" />
                                <span v-else class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ pos.name }}</span>
                            </td>
                            <td class="px-4 py-3 text-end">
                                <div v-if="editingId === pos.id" class="flex justify-end gap-2">
                                    <button @click="saveEdit(pos.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                    <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200">{{ t('cancel') }}</button>
                                </div>
                                <div v-else class="flex justify-end gap-2">
                                    <IconButton icon="pencil" :label="t('edit')" plain size="sm" @click="startEdit(pos)" />
                                    <IconButton icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="deleteId = pos.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!positions?.length">
                            <td colspan="4" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
