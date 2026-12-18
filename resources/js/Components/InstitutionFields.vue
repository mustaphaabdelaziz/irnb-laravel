<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import TextInput from '@/Components/TextInput.vue';
import { INSTITUTION_TYPES, findDuplicate, institutionLabel } from '@/lib/institutions';

// The fields of one institution, shared by the App Configuration page and the
// academic form's quick add. Wilaya → city works like the player form: the
// wilaya's commune list when it has one, free text otherwise.
const props = defineProps({
    // { name, type, wilaya_id, city, address } — filled in place.
    form: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    wilayas: { type: Array, default: () => [] },
    communes: { type: Object, default: () => ({}) },
    // [{ id, name, city }] for the "same name and city" warning.
    known: { type: Array, default: () => [] },
    // The institution being edited: not its own duplicate.
    ignoreId: { type: Number, default: null },
});

const { t } = useI18n();

// The label follows the app language; the code is searchable ("47" finds Ghardaïa).
const wilayaOptions = computed(() => props.wilayas.map((w) => ({
    value: w.id,
    label: `${w.code} · ${w.localized_name || w.name}`,
    keywords: [w.name, w.ar_name, w.code].filter(Boolean).join(' '),
})));
const cityList = computed(() => (props.form.wilaya_id ? (props.communes[props.form.wilaya_id] || []) : []));
const cityOptions = computed(() => {
    const options = cityList.value.map((c) => ({ value: c, label: c }));
    if (props.form.city && !options.some((o) => o.value === props.form.city)) {
        options.unshift({ value: props.form.city, label: props.form.city });
    }
    return options;
});

// The city is cleared here, on the user's pick, not in a watch: opening a row
// for edit sets wilaya and city together and must keep the city.
function pickWilaya(id) {
    if (String(id) === String(props.form.wilaya_id)) return;
    props.form.wilaya_id = id;
    props.form.city = '';
}

const duplicate = computed(() => findDuplicate(props.known, props.form.name, props.form.city, props.ignoreId));

const selectClass = 'mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500';
</script>

<template>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <InputLabel :value="t('name')" />
            <TextInput v-model="form.name" type="text" maxlength="255" required class="mt-1 w-full" />
            <InputError :message="errors.name" class="mt-1" />
            <p v-if="duplicate" class="mt-1 text-xs text-amber-600 dark:text-amber-400">{{ t('inst.duplicate', { name: institutionLabel(duplicate) }) }}</p>
        </div>
        <div>
            <InputLabel :value="t('type')" />
            <select v-model="form.type" :class="selectClass">
                <option value="">{{ t('inst.no_type') }}</option>
                <option v-for="type in INSTITUTION_TYPES" :key="type" :value="type">{{ t(`inst.type.${type}`) }}</option>
            </select>
            <InputError :message="errors.type" class="mt-1" />
        </div>
        <div>
            <InputLabel :value="t('state')" />
            <SearchableSelect :model-value="form.wilaya_id" :options="wilayaOptions" :placeholder="t('search_wilaya')" @update:model-value="pickWilaya" />
            <InputError :message="errors.wilaya_id" class="mt-1" />
        </div>
        <div>
            <InputLabel :value="t('city')" />
            <SearchableSelect v-if="cityList.length" v-model="form.city" :options="cityOptions" :placeholder="t('search_city')" />
            <TextInput v-else v-model="form.city" type="text" maxlength="255" class="mt-1 w-full" />
            <InputError :message="errors.city" class="mt-1" />
        </div>
        <div>
            <InputLabel :value="t('address')" />
            <TextInput v-model="form.address" type="text" maxlength="255" class="mt-1 w-full" />
            <InputError :message="errors.address" class="mt-1" />
        </div>
    </div>
</template>
