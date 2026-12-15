<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { ref } from 'vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

defineProps({ opponents: Array });

const editingId = ref(null);
const deleteId = ref(null);

const form = useForm({ name: '', city: '', logo: null });
// Files only travel in multipart POSTs, so the update is a POST spoofing PUT.
const editForm = useForm({ _method: 'put', name: '', city: '', logo: null });

function add() {
    form.post(route('opponents.store'), { forceFormData: true, onSuccess: () => form.reset() });
}

function startEdit(opponent) {
    editingId.value = opponent.id;
    editForm.name = opponent.name;
    editForm.city = opponent.city || '';
    editForm.logo = null;
}

function saveEdit(id) {
    editForm.post(route('opponents.update', id), { forceFormData: true, onSuccess: () => { editingId.value = null; } });
}

function destroy() {
    router.delete(route('opponents.destroy', deleteId.value), { onFinish: () => { deleteId.value = null; } });
}
</script>

<template>
    <Head :title="t('opponents')" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('opponents') }}</h1>
        </template>

        <div class="mx-auto max-w-3xl space-y-6">
            <form v-if="can('opponents', 'add')" @submit.prevent="add" class="flex flex-wrap items-end gap-3 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="min-w-48 flex-1">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }}</label>
                    <TextInput v-model="form.name" class="mt-1 w-full" required data-help="opp-name" />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <div class="w-40">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('city') }}</label>
                    <TextInput v-model="form.city" class="mt-1 w-full" data-help="opp-city" />
                </div>
                <div data-help="opp-logo">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('comp.logo') }}</label>
                    <input type="file" accept="image/*" class="mt-1 block w-48 text-xs" @change="form.logo = $event.target.files[0]" />
                    <InputError :message="form.errors.logo" class="mt-1" />
                </div>
                <PrimaryButton :disabled="form.processing" data-help="opp-add">{{ t('add') }}</PrimaryButton>
            </form>

            <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800" data-help="opp-list">
                <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" :items="opponents ?? []" bare :empty-text="t('no_results')">
                    <template #leading="{ item }">
                        <img v-if="item.logo_url" :src="item.logo_url" alt="" class="h-7 w-7 shrink-0 rounded object-contain" />
                    </template>
                    <template #title="{ item }">{{ item.name }}</template>
                    <template #meta="{ item }">
                        <span v-if="item.city">{{ item.city }}</span>
                        <span>{{ t('games') }}: {{ item.games_count }}</span>
                    </template>
                    <template #below="{ item }">
                        <div v-if="editingId === item.id" class="space-y-2">
                            <TextInput v-model="editForm.name" class="w-full" :placeholder="t('name')" />
                            <InputError :message="editForm.errors.name" />
                            <TextInput v-model="editForm.city" class="w-full" :placeholder="t('city')" />
                            <input type="file" accept="image/*" :aria-label="t('comp.logo')" class="block w-full text-xs" @change="editForm.logo = $event.target.files[0]" />
                            <div class="flex justify-end gap-3">
                                <button @click="saveEdit(item.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400">{{ t('cancel') }}</button>
                            </div>
                        </div>
                    </template>
                    <template #actions="{ item }">
                        <template v-if="editingId !== item.id">
                            <IconButton v-if="can('opponents', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="startEdit(item)" />
                            <IconButton v-if="can('opponents', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                        </template>
                    </template>
                </PhoneCardList>
                <table v-else class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('city') }}</th>
                            <th class="px-4 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400" data-help="opp-games-col">{{ t('games') }}</th>
                            <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="opponent in opponents" :key="opponent.id">
                            <td class="px-4 py-3">
                                <div v-if="editingId === opponent.id" class="space-y-1">
                                    <TextInput v-model="editForm.name" class="w-full" />
                                    <InputError :message="editForm.errors.name" />
                                    <input type="file" accept="image/*" class="block text-xs" @change="editForm.logo = $event.target.files[0]" />
                                </div>
                                <div v-else class="flex items-center gap-2">
                                    <img v-if="opponent.logo_url" :src="opponent.logo_url" alt="" class="h-7 w-7 rounded object-contain" :data-help="`opp-logo-${opponent.id}`" />
                                    <span class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ opponent.name }}</span>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">
                                <TextInput v-if="editingId === opponent.id" v-model="editForm.city" class="w-full" />
                                <span v-else>{{ opponent.city }}</span>
                            </td>
                            <td class="px-4 py-3 text-center text-sm text-slate-600 dark:text-slate-300">{{ opponent.games_count }}</td>
                            <td class="px-4 py-3 text-end">
                                <div v-if="editingId === opponent.id" class="flex justify-end gap-2">
                                    <button @click="saveEdit(opponent.id)" class="text-sm text-primary-600 hover:text-primary-800 dark:text-primary-300 dark:hover:text-primary-200">{{ t('save') }}</button>
                                    <button @click="editingId = null" class="text-sm text-slate-500 dark:text-slate-400">{{ t('cancel') }}</button>
                                </div>
                                <div v-else class="flex justify-end gap-2">
                                    <IconButton v-if="can('opponents', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" :data-help="`opp-edit-${opponent.id}`" @click="startEdit(opponent)" />
                                    <IconButton v-if="can('opponents', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="deleteId = opponent.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!opponents?.length">
                            <td colspan="4" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
