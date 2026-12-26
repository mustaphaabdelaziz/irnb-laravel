<script setup>
import Modal from '@/Components/Modal.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TagFields from './TagFields.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { localToday } from '@/lib/localDate';
import { prefill } from '@/lib/serviceTags';

const props = defineProps({
    show: Boolean,
    service: { type: Object, required: true },
    // null = a new trip; otherwise the trip row from the page.
    trip: { type: Object, default: null },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});
const emit = defineEmits(['close']);

const { t } = useI18n();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const TYPES = ['training_session', 'game', 'activity'];

const form = useForm({ date: '', linked_type: '', linked_id: null, branch_id: null, category_id: null, group_id: null, note: '', price: '' });
const options = ref([]);
const loading = ref(false);
// While the form is being filled for an opened trip, its own link must not be cleared.
let filling = false;

function fill() {
    filling = true;
    const trip = props.trip;
    const data = trip
        ? { date: trip.date, linked_type: trip.linked_type ?? '', linked_id: trip.linked_id ?? null, branch_id: trip.branch_id, category_id: trip.category_id, group_id: trip.group_id, note: trip.note ?? '', price: trip.price ?? '' }
        : { date: localToday(), linked_type: '', linked_id: null, branch_id: prefill(props.service.branch_ids), category_id: prefill(props.service.category_ids), group_id: prefill(props.service.group_ids), note: '', price: props.service.default_price ?? '' };
    form.defaults(data);
    form.reset();
    form.clearErrors();
    // After this flush: the date/type watcher below has seen the fill by then.
    nextTick(() => { filling = false; });
}

watch(() => props.show, (open) => { if (open) { fill(); load(); } });

// The day's sessions, matches and activities, fetched again when the day changes.
let request = 0;
async function load() {
    options.value = [];
    if (!form.linked_type || !form.date) return;
    const mine = ++request;
    loading.value = true;
    try {
        const response = await window.axios.get(route('services.link-options', props.service.id), { params: { date: form.date } });
        if (mine === request) options.value = response.data.options ?? [];
    } finally {
        if (mine === request) loading.value = false;
    }
}
watch(() => [form.date, form.linked_type], (now, before) => {
    // A new day or a new type: the old pick may not exist there.
    if (!filling && before && (now[0] !== before[0] || now[1] !== before[1])) form.linked_id = null;
    load();
});

const typed = computed(() => options.value.filter((o) => o.type === form.linked_type));
// An edited trip whose linked item is gone (or off the loaded day) keeps its link: shown, not dropped.
const orphan = computed(() => {
    const trip = props.trip;
    if (!trip || !trip.linked_id || trip.linked_type !== form.linked_type || Number(form.linked_id) !== Number(trip.linked_id)) return null;
    if (typed.value.some((o) => Number(o.id) === Number(trip.linked_id))) return null;
    return trip.link_label || t('svc.link_removed');
});

// Picking an item fills the tags from it (spec D8); the user can still change them.
watch(() => form.linked_id, (id) => {
    const item = typed.value.find((o) => Number(o.id) === Number(id));
    if (!item) return;
    form.branch_id = item.branch_id ?? null;
    form.category_id = item.category_id ?? null;
    form.group_id = item.group_id ?? null;
});

function save() {
    const visit = { preserveScroll: true, onSuccess: () => emit('close') };
    form.transform((data) => {
        const { price, ...rest } = data;
        const payload = { ...(props.canSeeMoney ? data : rest), linked_type: data.linked_type || null };
        if (!payload.linked_type) payload.linked_id = null;
        return payload;
    });
    if (props.trip) form.put(route('services.trips.update', [props.service.id, props.trip.id]), visit);
    else form.post(route('services.trips.store', props.service.id), visit);
}
</script>

<template>
    <Modal :show="show" max-width="2xl" @close="emit('close')">
        <form class="space-y-4 p-6" data-help="svc-trip-form" @submit.prevent="save">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ trip ? t('svc.edit_trip') : t('svc.add_trip') }}</h2>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.trip_date') }}</span>
                    <input v-model="form.date" type="date" :class="input" required />
                    <InputError :message="form.errors.date" class="mt-1" />
                </label>
                <label v-if="canSeeMoney" class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.price') }}</span>
                    <TextInput v-model="form.price" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                    <InputError :message="form.errors.price" class="mt-1" />
                </label>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.link_kind') }}</span>
                    <select v-model="form.linked_type" :class="input">
                        <option value="">{{ t('svc.link_type.none') }}</option>
                        <option v-for="type in TYPES" :key="type" :value="type">{{ t(`svc.link_type.${type}`) }}</option>
                    </select>
                    <InputError :message="form.errors.linked_type" class="mt-1" />
                </label>
                <label v-if="form.linked_type" class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.link_pick') }}</span>
                    <p v-if="loading" class="mt-2 text-sm text-slate-500">{{ t('svc.link_loading') }}</p>
                    <p v-else-if="!typed.length && !orphan" class="mt-2 text-sm text-slate-500">{{ t('svc.link_none_found') }}</p>
                    <select v-else v-model="form.linked_id" :class="input">
                        <option :value="null">—</option>
                        <option v-if="orphan" :value="trip.linked_id" disabled>{{ orphan }}</option>
                        <option v-for="o in typed" :key="o.id" :value="o.id">{{ o.label }}{{ o.cancelled ? ` (${t('svc.link_cancelled')})` : '' }}</option>
                    </select>
                    <InputError :message="form.errors.linked_id" class="mt-1" />
                </label>
            </div>

            <TagFields v-model:branch-id="form.branch_id" v-model:category-id="form.category_id" v-model:group-id="form.group_id"
                :branches="branches" :categories="categories" :groups="groups"
                :only-branch-ids="service.branch_ids" :only-category-ids="service.category_ids" :only-group-ids="service.group_ids" />

            <label class="block text-sm">
                <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.trip_note') }}</span>
                <TextInput v-model="form.note" class="mt-1 block w-full" maxlength="500" />
                <InputError :message="form.errors.note" class="mt-1" />
            </label>

            <div class="flex justify-end gap-2">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
