<script setup>
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import InstitutionFields from '@/Components/InstitutionFields.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

/**
 * Add an institution from inside the academic form. It posts to the JSON
 * endpoint rather than making an Inertia visit, because a visit would throw
 * away the half-filled school-year form behind it.
 *
 * Mount it OUTSIDE any other <form>: Modal.vue renders a plain <dialog> (no
 * Teleport), so a nested <form> would also submit the outer one.
 */
const props = defineProps({
    show: { type: Boolean, default: false },
    // [{ id, name, city }] for the "same name and city" warning.
    known: { type: Array, default: () => [] },
    // Prefilled type, from the school year's level.
    defaultType: { type: String, default: '' },
});
const emit = defineEmits(['close', 'created']);
const { t } = useI18n();

const blank = () => ({ name: '', type: props.defaultType || '', wilaya_id: '', city: '', address: '' });
const form = ref(blank());
const errors = ref({});
const failure = ref('');
const saving = ref(false);

// Wilayas and communes: fetched on the first open only (the player page does not carry them).
const geo = ref({ wilayas: [], communes: {} });
let geoRequest = null;
function loadGeo() {
    geoRequest ??= window.axios.get(route('institutions.geo')).then((response) => response.data);
    geoRequest
        .then((data) => { geo.value = data; })
        .catch(() => { geoRequest = null; failure.value = t('save_failed'); });
}

watch(() => props.show, (open) => {
    if (!open) return;
    form.value = blank();
    errors.value = {};
    failure.value = '';
    loadGeo();
});

async function submit() {
    saving.value = true;
    errors.value = {};
    failure.value = '';
    try {
        // window.axios (resources/js/bootstrap.js) sends the XSRF token and marks
        // the request as XMLHttpRequest, so Laravel answers in JSON.
        const response = await window.axios.post(route('institutions.quick.store'), {
            name: form.value.name,
            type: form.value.type || null,
            wilaya_id: form.value.wilaya_id || null,
            city: form.value.city || null,
            address: form.value.address || null,
        });
        emit('created', response.data.institution);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422) {
            errors.value = Object.fromEntries(Object.entries(e.response.data?.errors ?? {}).map(([field, messages]) => [field, messages[0]]));
        } else {
            // 403, 419 (expired session) and anything unexpected.
            failure.value = t('save_failed');
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Modal :show="show" max-width="lg" overflow-visible @close="emit('close')">
        <form class="p-6" @submit.prevent="submit">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('inst.new') }}</h3>
            <div class="mt-4">
                <InstitutionFields :form="form" :errors="errors" :wilayas="geo.wilayas" :communes="geo.communes" :known="known" />
            </div>
            <InputError :message="failure" class="mt-3" />
            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton type="submit" :disabled="saving">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
