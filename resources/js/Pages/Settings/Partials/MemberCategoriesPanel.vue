<script setup>
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import { useCan } from '@/Composables/useCan';
import { useForm, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { computed, ref } from 'vue';
import { bandLabel, bornYears } from '@/lib/categoryBand';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({
    categories: { type: Array, default: () => [] },
    branchId: { type: Number, default: null }, // null: a club with no branches
});

const editingId = ref(null);
const deleteId = ref(null);

const form = useForm({ branch_id: props.branchId, name: '', name_ar: '', name_fr: '', name_en: '', description: '', min_age: '', max_age: '' });
const editForm = useForm({ name: '', name_ar: '', name_fr: '', name_en: '', description: '', min_age: '', max_age: '' });

const page = usePage();
const seasonStart = computed(() => page.props.seasonStartYear);
const seasonLabel = computed(() => `${seasonStart.value}-${String(seasonStart.value + 1).slice(2)}`);
function bornHint(min, max) {
    const years = bornYears(min, max, seasonStart.value);
    if (!years) return t('category_band.no_rule');
    if (years.from === null) return t('category_band.born_or_earlier', { season: seasonLabel.value, year: years.to });
    if (years.to === null) return t('category_band.born_or_later', { season: seasonLabel.value, year: years.from });
    return t('category_band.born_between', { season: seasonLabel.value, from: years.from, to: years.to });
}

function addCategory() {
    form.post(route('categories.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset('name', 'name_ar', 'name_fr', 'name_en', 'description', 'min_age', 'max_age'),
    });
}

function startEdit(cat) {
    editingId.value = cat.id;
    editForm.clearErrors();
    editForm.name = cat.name;
    editForm.name_ar = cat.name_ar || '';
    editForm.name_fr = cat.name_fr || '';
    editForm.name_en = cat.name_en || '';
    editForm.description = cat.description || '';
    editForm.min_age = cat.min_age ?? '';
    editForm.max_age = cat.max_age ?? '';
}

function saveEdit(id) {
    editForm.put(route('categories.update', id), {
        preserveScroll: true,
        onSuccess: () => { editingId.value = null; },
    });
}

function toggle(cat) {
    router.post(route('categories.toggle-active', cat.id), {}, { preserveScroll: true });
}

function destroy() {
    router.delete(route('categories.destroy', deleteId.value), {
        preserveScroll: true,
        onSuccess: () => { deleteId.value = null; },
    });
}
</script>

<template>
    <div class="space-y-6">
        <!-- Add form -->
        <form v-if="can('categories', 'add')" @submit.prevent="addCategory" data-help="cat-add-form" class="space-y-3 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }} <span class="text-xs text-slate-400">({{ t('default') }})</span></label>
                    <TextInput v-model="form.name" data-help="cat-name" class="mt-1 w-full" :placeholder="t('name')" required />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('description') }}</label>
                    <TextInput v-model="form.description" class="mt-1 w-full" :placeholder="t('description')" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }} (العربية)</label>
                    <TextInput v-model="form.name_ar" class="mt-1 w-full" placeholder="الاسم" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }} (Français)</label>
                    <TextInput v-model="form.name_fr" class="mt-1 w-full" placeholder="Nom" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('name') }} (English)</label>
                    <TextInput v-model="form.name_en" class="mt-1 w-full" placeholder="Name" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('category_band.min_age') }}</label>
                    <TextInput v-model="form.min_age" type="number" min="0" max="99" class="mt-1 w-full" data-help="cat-min-age" />
                    <InputError :message="form.errors.min_age" class="mt-1" />
                </div>
                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('category_band.max_age') }}</label>
                    <TextInput v-model="form.max_age" type="number" min="0" max="99" class="mt-1 w-full" />
                    <InputError :message="form.errors.max_age" class="mt-1" />
                </div>
                <p class="text-xs text-slate-500 dark:text-slate-400 sm:col-span-2">{{ bornHint(form.min_age, form.max_age) }}</p>
            </div>
            <div class="flex justify-end">
                <PrimaryButton data-help="cat-add" :disabled="form.processing">{{ t('add') }}</PrimaryButton>
            </div>
        </form>

        <!-- List -->
        <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
        <PhoneCardList v-if="isPhone" :items="categories" :empty-text="t('no_results')">
            <template #title="{ item }">
                <span :class="{ 'opacity-60': item.is_active === false }">{{ item.localized_name || item.name }}</span>
            </template>
            <template #meta="{ item }">
                <span v-if="item.is_active === false" class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('category_tab.inactive') }}</span>
                <span>{{ t('category_band.column') }}: {{ bandLabel(item.min_age, item.max_age) }}</span>
                <span>{{ t('members') }}: {{ item.registrations_count }}</span>
                <span v-if="item.description" class="basis-full">{{ item.description }}</span>
            </template>
            <template #below="{ item }">
                <div v-if="editingId === item.id" class="space-y-1.5">
                    <TextInput v-model="editForm.name" class="w-full" :placeholder="t('name')" />
                    <TextInput v-model="editForm.name_ar" class="w-full" placeholder="العربية" />
                    <TextInput v-model="editForm.name_fr" class="w-full" placeholder="Français" />
                    <TextInput v-model="editForm.name_en" class="w-full" placeholder="English" />
                    <TextInput v-model="editForm.description" class="w-full" :placeholder="t('description')" />
                    <div class="grid grid-cols-2 gap-1.5">
                        <TextInput v-model="editForm.min_age" type="number" min="0" max="99" class="w-full" :placeholder="t('category_band.min_age')" />
                        <TextInput v-model="editForm.max_age" type="number" min="0" max="99" class="w-full" :placeholder="t('category_band.max_age')" />
                    </div>
                    <InputError :message="editForm.errors.name" class="mt-1" />
                    <InputError :message="editForm.errors.min_age" class="mt-1" />
                    <InputError :message="editForm.errors.max_age" class="mt-1" />
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ bornHint(editForm.min_age, editForm.max_age) }}</p>
                    <div class="flex justify-end gap-2 pt-1">
                        <SecondaryButton type="button" @click="editingId = null">{{ t('cancel') }}</SecondaryButton>
                        <PrimaryButton type="button" :disabled="editForm.processing" @click="saveEdit(item.id)">{{ t('save') }}</PrimaryButton>
                    </div>
                </div>
            </template>
            <template #actions="{ item }">
                <template v-if="editingId !== item.id">
                    <IconButton v-if="can('categories', 'edit')" :icon="item.is_active === false ? 'check' : 'close'" :label="item.is_active === false ? t('category_tab.activate') : t('category_tab.deactivate')" :variant="item.is_active === false ? 'success' : 'neutral'" plain size="sm" icon-only @click="toggle(item)" />
                    <IconButton v-if="can('categories', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="startEdit(item)" />
                    <IconButton v-if="can('categories', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                </template>
            </template>
        </PhoneCardList>
        <!-- Tablet/desktop: the description folds under the name below xl (the
             sidebar makes lg narrow); actions are icon-only in a fixed-width
             column, so hovering never resizes the columns. -->
        <div v-else class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                <thead class="bg-slate-50 dark:bg-slate-950">
                    <tr>
                        <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                        <th class="hidden px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('description') }}</th>
                        <th class="whitespace-nowrap px-4 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('category_band.column') }}</th>
                        <th class="whitespace-nowrap px-4 py-3 text-center text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('members') }}</th>
                        <th class="w-px whitespace-nowrap px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    <tr
                        v-for="(cat, index) in categories"
                        :key="cat.id"
                        :data-help="index === 0 ? 'cat-row-first' : null"
                        class="transition-colors"
                        :class="editingId === cat.id ? 'bg-primary-50/40 dark:bg-primary-900/10' : 'hover:bg-slate-50/70 dark:hover:bg-slate-800/40'"
                    >
                        <td class="px-4 py-3 align-top">
                            <div v-if="editingId === cat.id" class="min-w-56 space-y-1.5">
                                <TextInput v-model="editForm.name" class="w-full" :placeholder="t('name')" />
                                <TextInput v-model="editForm.name_ar" class="w-full" placeholder="العربية" />
                                <TextInput v-model="editForm.name_fr" class="w-full" placeholder="Français" />
                                <TextInput v-model="editForm.name_en" class="w-full" placeholder="English" />
                                <TextInput v-model="editForm.description" class="w-full xl:hidden" :placeholder="t('description')" />
                                <div class="grid grid-cols-2 gap-1.5">
                                    <TextInput v-model="editForm.min_age" type="number" min="0" max="99" class="w-full" :placeholder="t('category_band.min_age')" />
                                    <TextInput v-model="editForm.max_age" type="number" min="0" max="99" class="w-full" :placeholder="t('category_band.max_age')" />
                                </div>
                                <InputError :message="editForm.errors.name" class="mt-1" />
                                <InputError :message="editForm.errors.min_age" class="mt-1" />
                                <InputError :message="editForm.errors.max_age" class="mt-1" />
                                <p class="text-xs text-slate-500 dark:text-slate-400">{{ bornHint(editForm.min_age, editForm.max_age) }}</p>
                            </div>
                            <template v-else>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="text-sm font-medium text-slate-900 dark:text-slate-100" :class="{ 'opacity-60': cat.is_active === false }">{{ cat.localized_name || cat.name }}</span>
                                    <span v-if="cat.is_active === false" class="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('category_tab.inactive') }}</span>
                                </div>
                                <p v-if="cat.description" class="mt-0.5 text-xs text-slate-500 dark:text-slate-400 xl:hidden">{{ cat.description }}</p>
                            </template>
                        </td>
                        <td class="hidden px-4 py-3 align-top xl:table-cell">
                            <TextInput v-if="editingId === cat.id" v-model="editForm.description" class="w-full" :placeholder="t('description')" />
                            <span v-else class="text-sm text-slate-600 dark:text-slate-300">{{ cat.description || '—' }}</span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-center align-top text-sm tabular-nums text-slate-600 dark:text-slate-300" :title="bornHint(cat.min_age, cat.max_age)">{{ bandLabel(cat.min_age, cat.max_age) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-center align-top text-sm tabular-nums text-slate-600 dark:text-slate-300">{{ cat.registrations_count }}</td>
                        <td class="w-px whitespace-nowrap px-4 py-3 align-top">
                            <div v-if="editingId === cat.id" class="flex flex-col items-stretch gap-2">
                                <PrimaryButton type="button" :disabled="editForm.processing" @click="saveEdit(cat.id)">{{ t('save') }}</PrimaryButton>
                                <SecondaryButton type="button" @click="editingId = null">{{ t('cancel') }}</SecondaryButton>
                            </div>
                            <div v-else class="flex items-center justify-end gap-1">
                                <IconButton v-if="can('categories', 'edit')" :data-help="index === 0 ? 'cat-toggle-first' : null" :icon="cat.is_active === false ? 'check' : 'close'" :label="cat.is_active === false ? t('category_tab.activate') : t('category_tab.deactivate')" :variant="cat.is_active === false ? 'success' : 'neutral'" plain size="sm" icon-only @click="toggle(cat)" />
                                <IconButton v-if="can('categories', 'edit')" :data-help="index === 0 ? 'cat-edit-first' : null" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="startEdit(cat)" />
                                <IconButton v-if="can('categories', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = cat.id" />
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!categories?.length">
                        <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('category_tab.inactive_hint') }}</p>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </div>
</template>
