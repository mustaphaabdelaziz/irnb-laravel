<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { similarName } from '@/lib/nameKey.js';

const { t } = useI18n();

// equipmentCategories is managed in Settings > Equipment Categories.
const props = defineProps({
    equipmentCategories: { type: Array, default: () => [] },
    catalogNames: { type: Array, default: () => [] },
    // Finance → view: the price field shows (and is saved) only with it.
    canSeeMoney: { type: Boolean, default: false },
});

const form = useForm({
    name: '',
    category: '',
    // Most club equipment is counted, not serialized, so count-tracking is
    // the default. Ticking this gives every unit its own serial and history.
    requires_serial: false,
    brand: '',
    description: '',
    purchase_price: '',
    picture: null,
});

// A similar name only warns; saving it stays allowed (owner decision).
const similar = computed(() => similarName(props.catalogNames, form.name));

function submit() {
    form.post(route('equipment.catalogs.store'), { forceFormData: true });
}
</script>

<template>
    <Head :title="t('add_equipment')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <Link :href="route('equipment.catalogs.index')" class="text-slate-400 dark:text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">
                    <svg class="h-5 w-5 rtl:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('add_equipment') }}</h1>
            </div>
        </template>

        <form @submit.prevent="submit" class="mx-auto max-w-2xl space-y-6">
            <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel :value="t('name')" />
                            <TextInput v-model="form.name" data-help="eq-name" class="mt-1 w-full" required />
                            <p v-if="similar" data-help="eq-similar" class="mt-1 text-xs text-amber-600 dark:text-amber-400">{{ t('equipment.similar_name_exists', { name: similar }) }}</p>
                            <InputError :message="form.errors.name" class="mt-1" />
                        </div>
                        <div>
                            <InputLabel :value="t('category')" />
                            <select v-model="form.category" data-help="eq-category" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" required>
                                <option value="">{{ t('select_category') }}</option>
                                <option v-for="cat in equipmentCategories" :key="cat" :value="cat">{{ cat }}</option>
                            </select>
                            <InputError :message="form.errors.category" class="mt-1" />
                        </div>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <InputLabel :value="t('brand')" />
                            <TextInput v-model="form.brand" data-help="eq-brand" class="mt-1 w-full" />
                        </div>
                        <div v-if="canSeeMoney">
                            <InputLabel :value="t('price')" />
                            <TextInput v-model="form.purchase_price" data-help="eq-price" type="number" step="0.01" min="0" class="mt-1 w-full" />
                            <InputError :message="form.errors.purchase_price" class="mt-1" />
                        </div>
                    </div>
                    <label data-help="eq-track" class="flex items-start gap-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 p-3">
                        <input type="checkbox" v-model="form.requires_serial"
                            class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-primary-600 focus:ring-primary-500" />
                        <span>
                            <span class="block text-sm font-medium text-slate-900 dark:text-slate-100">{{ t('equipment.track_each_unit') }}</span>
                            <span class="block text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.track_each_unit_hint') }}</span>
                        </span>
                    </label>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="form.description" rows="3" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                    </div>
                    <div>
                        <InputLabel :value="t('picture')" />
                        <input type="file" accept="image/*" @change="form.picture = $event.target.files[0]"
                            class="w-full text-sm text-slate-600 dark:text-slate-300 file:me-4 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-primary-700 hover:file:bg-primary-100 dark:file:bg-primary-500/10 dark:file:text-primary-300 dark:hover:file:bg-primary-500/15" />
                    </div>
                </div>
            </div>
            <div class="flex items-center justify-end gap-3">
                <Link :href="route('equipment.catalogs.index')">
                    <SecondaryButton type="button">{{ t('cancel') }}</SecondaryButton>
                </Link>
                <PrimaryButton data-help="eq-save" :disabled="form.processing">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </AuthenticatedLayout>
</template>
