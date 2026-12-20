<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InstitutionPicker from '@/Components/InstitutionPicker.vue';
import InstitutionQuickAddModal from '@/Components/InstitutionQuickAddModal.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { EDUCATION_LEVELS, academicYearOptions, yearLabel } from '@/lib/academic';
import { fitsLevel, levelToInstitutionType } from '@/lib/institutions';

// One school year: its number, level, institution, class. Its trimesters follow a new number.
const props = defineProps({
    show: { type: Boolean, default: false },
    player: { type: Object, required: true },
    year: { type: Object, default: null },
    years: { type: Array, default: () => [] },
    // Slim institution list [{ id, name, city, type }] for the picker.
    institutions: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'institution-added']);
const { t } = useI18n();

const form = useForm({ academic_year: '', education_level: '', institution_id: '', field_of_study: '' });
// A new level hides the other levels' institutions: drop a pick that no longer fits.
function onLevelChange() {
    const picked = props.institutions.find((i) => String(i.id) === String(form.institution_id));
    if (picked && !fitsLevel(picked, form.education_level)) form.institution_id = '';
}

// The player's other years are taken: shown, but not pickable.
const taken = computed(() => new Set(props.years
    .filter((y) => y.id !== props.year?.id)
    .map((y) => Number(y.academic_year))));
const yearOptions = computed(() => academicYearOptions(props.years, form.academic_year));

// The quick add opens on top. While it is open, Escape and the backdrop close
// only it (Modal listens on the whole document), not this form behind it.
const quickOpen = ref(false);
function onInstitutionCreated(institution) {
    emit('institution-added', institution);
    form.institution_id = institution.id;
}

watch(() => props.show, (open) => {
    if (!open || !props.year) return;
    form.clearErrors();
    quickOpen.value = false;
    form.academic_year = Number(props.year.academic_year);
    form.education_level = props.year.education_level ?? '';
    form.institution_id = props.year.institution_id ?? '';
    form.field_of_study = props.year.field_of_study ?? '';
});

function submit() {
    // Always send all four: an omitted field is kept as-is server-side.
    form.transform((data) => ({
        academic_year: Number(data.academic_year),
        education_level: data.education_level,
        institution_id: data.institution_id || null,
        field_of_study: data.field_of_study || null,
    })).put(route('players.academic-years.update', [props.player.id, props.year.id]), {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Modal :show="show" :closeable="!quickOpen" overflow-visible @close="emit('close')" max-width="md">
        <form v-if="year" @submit.prevent="submit" class="p-6">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                {{ t('edit_year') }} <bdi dir="ltr" class="tabular-nums">{{ yearLabel(year.academic_year) }}</bdi>
            </h3>
            <InputError :message="form.errors.student" class="mt-2" />
            <div class="mt-4 grid gap-4">
                <div>
                    <InputLabel :value="t('academic_year')" />
                    <select v-model.number="form.academic_year" required data-help="academic-year-number" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option v-for="y in yearOptions" :key="y" :value="y" :disabled="taken.has(y)">{{ yearLabel(y) }}</option>
                    </select>
                    <InputError :message="form.errors.academic_year" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('education_level')" />
                    <select v-model="form.education_level" @change="onLevelChange" required class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option v-for="level in EDUCATION_LEVELS" :key="level" :value="level">{{ t(`education_level_${level}`) }}</option>
                    </select>
                    <InputError :message="form.errors.education_level" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('institution')" />
                    <InstitutionPicker v-model="form.institution_id" :institutions="institutions" :level="form.education_level"
                        :legacy="year.institution_id ? '' : (year.institution || '')" @add="quickOpen = true" />
                    <InputError :message="form.errors.institution_id" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('field_of_study')" />
                    <TextInput v-model="form.field_of_study" type="text" maxlength="255" class="mt-1 w-full" />
                    <InputError :message="form.errors.field_of_study" class="mt-1" />
                </div>
            </div>
            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
    <InstitutionQuickAddModal :show="quickOpen" :known="institutions" :default-type="levelToInstitutionType(form.education_level) ?? ''"
        @close="quickOpen = false" @created="onInstitutionCreated" />
</template>
