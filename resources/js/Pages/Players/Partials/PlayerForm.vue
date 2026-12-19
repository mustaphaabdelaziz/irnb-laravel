<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PhoneInput from '@/Components/PhoneInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import JobQuickCreateModal from '@/Components/JobQuickCreateModal.vue';
import IconButton from '@/Components/IconButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import RegistrationCard from '@/Pages/Players/Partials/RegistrationCard.vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { phoneDigits } from '@/lib/phone';
import { sportLabeller } from '@/lib/sportLabels';
import { useCan } from '@/Composables/useCan';
import { isMinor, localToday } from '@/lib/localDate';
import { cardFromRegistration, cardPayload, newCard, withFreshIds, withoutCard } from '@/lib/registrationCards';
import { PARENT_STATES, PARENTS_STATES, fatherStatusKey, motherStatusKey, parentsStatusKey } from '@/lib/familySituation';

const { t } = useI18n();
const { can } = useCan();

const props = defineProps({
    player: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
    positions: { type: Array, default: () => [] },
    playerStatuses: { type: Array, default: () => [] },
    sportingStatuses: { type: Array, default: () => [] },
    jobs: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    trainingGroups: { type: Array, default: () => [] }, // every training group, for the cards' Group field
    playerGroups: { type: [Object, Array], default: () => ({}) }, // branch id => { id, name } held today
    wilayas: { type: Array, default: () => [] },
    communes: { type: Object, default: () => ({}) },
    nextSequenceByYear: { type: Object, default: () => ({}) },
    defaultJoinYear: { type: Number, default: () => new Date().getFullYear() },
});

const isEdit = !!props.player;
const p = props.player || {};

const form = useForm({
    firstname: p.firstname || '',
    lastname: p.lastname || '',
    father: p.father || '',
    grandfather: p.grandfather || '',
    // Family situation (owner 2026-12-18): '' = not filled in.
    father_status: p.father_status || '',
    mother_status: p.mother_status || '',
    parents_status: p.parents_status || '',
    nickname: p.nickname || '',
    birthdate: p.birthdate ? String(p.birthdate).split('T')[0] : '',
    gender: p.gender || 'Male',
    health_blood_group_rhesus: p.health_blood_group_rhesus || '',
    licence_number: p.licence_number || '',
    phone: p.phones?.[0] || '',
    email: p.email || '',
    wilaya_id: p.wilaya_id || '',
    // "Unknown" is how an empty city is stored (the column is NOT NULL).
    city: p.city && p.city !== 'Unknown' ? p.city : '',
    // New players default to "worker" (Student once the birthdate says under 18,
    // see below); edits keep the stored value.
    is_student: isEdit ? (p.is_student ?? true) : false,
    // New players default to "enrolled" (منخرط); edits keep the stored value.
    status_id: isEdit ? (p.status_id || null) : (props.playerStatuses[0]?.id ?? null),
    left_at: p.left_at || '',
    category_id: p.category_id || '',
    position_id: p.position_id || '',
    other_position_ids: (p.other_positions || []).map((pos) => pos.id),
    member_job_id: p.member_job_id || '',
    registrations: (p.registrations || []).map((registration, index) => cardFromRegistration(registration, p.other_positions || [], index === 0, props.playerGroups?.[registration.branch_id]?.id ?? null)),
    join_year: p.join_year || props.defaultJoinYear,
    picture: null,
    health_medical_conditions: p.health_medical_conditions || '',
    emergency_contact_name: p.emergency_contacts?.[0]?.name || '',
    emergency_contact_phone: p.emergency_contacts?.[0]?.phones?.[0] || '',
    emergency_contact_relationship: p.emergency_contacts?.[0]?.relationship || '',
    archived: p.archived || false,
});

// --- One card per branch ---
const branchPick = ref('');
const branchesById = computed(() => Object.fromEntries(props.branches.map((b) => [b.id, b])));
const branchOptions = computed(() => {
    const taken = new Set(form.registrations.map((card) => card.branch_id));
    return props.branches
        .filter((b) => !taken.has(b.id))
        .map((b) => ({ value: b.id, label: b.localized_name || b.name }));
});
const defaultStatusId = computed(() => props.playerStatuses[0]?.id ?? '');
function addBranch() {
    if (!branchPick.value) return;
    const id = Number(branchPick.value);
    if (!form.registrations.some((card) => card.branch_id === id)) {
        form.registrations.push(newCard(id, p, form.registrations.length === 0 && isEdit, defaultStatusId.value, props.positions));
    }
    branchPick.value = '';
}
// Registration errors are keyed by card position, so they would land on the wrong card after a removal.
function clearRegistrationErrors() {
    const keys = Object.keys(form.errors).filter((key) => key === 'registrations' || key.startsWith('registrations.'));
    if (keys.length > 0) form.clearErrors(...keys);
}
function removeCard(index) {
    form.registrations.splice(index, 1);
    clearRegistrationErrors();
}
// The built-in "left" status is found by its code; the card's own state never decides.
const leftStatusId = computed(() => props.playerStatuses.find((s) => s.code === 'left')?.id);
const usesCards = computed(() => props.branches.length > 0);

// Deleting is for a registration added by mistake; a real departure is a status.
const deletingCard = ref(null);
function deleteCard() {
    const card = deletingCard.value;
    deletingCard.value = null;
    router.delete(route('players.registrations.destroy', [p.id, card.id]), {
        preserveScroll: true,
        // Keep what was typed on the form, also when the delete is refused.
        preserveState: true,
        onSuccess: (page) => {
            if (!page.props.flash?.error) {
                form.registrations = withFreshIds(withoutCard(form.registrations, card.id, props.positions), page.props.player?.registrations);
                clearRegistrationErrors();
            }
        },
    });
}

// --- Other positions (searchable add + removable chips) ---
// Same add-picker + chips pattern as branches. The main position is never
// offered here — it is already recorded on its own field. Ids can arrive as
// either numbers (fresh from `positions`/`other_position_ids`) or strings
// (e.g. bounced back through a validation error round-trip), so every
// comparison below normalizes with Number() before matching.
// Two sports may share a position name; those get " · Sport" appended.
const positionLabel = computed(() => sportLabeller(props.positions, (pos) => `${pos.abbreviation} - ${pos.name}`));
const otherPositionOptions = computed(() => props.positions
    .filter((pos) => String(pos.id) !== String(form.position_id)
        && !form.other_position_ids.some((id) => Number(id) === Number(pos.id)))
    .map((pos) => ({ value: pos.id, label: positionLabel.value(pos) })));
const chosenOtherPositions = computed(() => form.other_position_ids
    .map((id) => props.positions.find((pos) => Number(pos.id) === Number(id)))
    .filter(Boolean));
function addOtherPosition(id) {
    if (id === '' || id === null || id === undefined) return;
    const numId = Number(id);
    if (!form.other_position_ids.some((value) => Number(value) === numId)) form.other_position_ids.push(numId);
}
function removeOtherPosition(id) {
    const numId = Number(id);
    form.other_position_ids = form.other_position_ids.filter((value) => Number(value) !== numId);
}
// Promoting a position to main drops it from the extras.
watch(() => form.position_id, (id) => { form.other_position_ids = form.other_position_ids.filter((value) => String(value) !== String(id)); });

// --- Membership id preview ---
const pad5 = (n) => String(n).padStart(5, '0');
const membershipPreview = computed(() => {
    // On edit the id is stable unless the enrollment year changes, in which case it is
    // regenerated server-side for the new year — show the projected value.
    if (isEdit && Number(form.join_year) === Number(p.join_year)) return p.membership_id || '';
    const seq = props.nextSequenceByYear[form.join_year] ?? 1;
    return `${form.join_year}-${pad5(seq)}`;
});

// --- Wilaya -> city dependency ---
// The wilaya is chosen by id; the label follows the app language, and the
// code is searchable so "47" finds Ghardaïa.
const wilayaOptions = computed(() => props.wilayas.map((w) => ({
    value: w.id,
    label: `${w.code} · ${w.localized_name || w.name}`,
    keywords: [w.name, w.ar_name, w.code].filter(Boolean).join(' '),
})));
const cityList = computed(() => (form.wilaya_id ? (props.communes[form.wilaya_id] || []) : []));
const hasCityList = computed(() => cityList.value.length > 0);
const cityOptions = computed(() => {
    const opts = cityList.value.map((c) => ({ value: c, label: c }));
    if (form.city && !opts.some((o) => o.value === form.city)) opts.unshift({ value: form.city, label: form.city });
    return opts;
});
// reset city when wilaya changes (fires only on change, not initial mount)
watch(() => form.wilaya_id, () => { form.city = ''; });

// --- Student follows age until picked by hand ---
// Under 18 means Student. A new player follows the birthdate both ways; an edit
// keeps its stored value and only turns Student when the new birthdate is a minor's.
const studentPicked = ref(false);
function pickStudent(value) {
    studentPicked.value = true;
    form.is_student = value === 'student';
}
watch(() => form.birthdate, (birthdate) => {
    if (studentPicked.value) return;
    if (isMinor(birthdate)) form.is_student = true;
    else if (!isEdit) form.is_student = false;
});

// --- Job gated on worker ---
watch(() => form.is_student, (student) => { if (student) form.member_job_id = ''; });

// Jobs the form offers: the server list plus anything created in this session.
// A validation-error round trip on submit() re-renders this same component
// instance (Inertia defaults preserveState to true for non-GET visits), so
// this ref — and the session-created job pushed into it — survives that trip
// without being reset back to props.jobs.
const jobList = ref([...props.jobs]);
const showJobModal = ref(false);
const jobNotice = ref('');
function onJobCreated(job, notice) {
    if (!jobList.value.some((item) => item.id === job.id)) jobList.value.push(job);
    form.member_job_id = job.id;
    jobNotice.value = notice || '';
}

// --- Image preview ---
const previewUrl = ref(null);
function setPicture(file) {
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
    form.picture = file || null;
    previewUrl.value = file ? URL.createObjectURL(file) : null;
}
function onFileChange(e) { setPicture(e.target.files?.[0]); }
function onDrop(e) { setPicture(e.dataTransfer.files?.[0]); }
function clearPicture() { setPicture(null); }
const shownImage = computed(() => previewUrl.value || (isEdit ? p.picture_url : null));
onBeforeUnmount(() => { if (previewUrl.value) URL.revokeObjectURL(previewUrl.value); });

function submit() {
    // The branch picker is not a native field, so the browser cannot flag it;
    // say so here instead of waiting for the server's answer.
    form.clearErrors('registrations');
    if (usesCards.value && !form.registrations.length) {
        form.setError('registrations', t('validation.branch_required'));
        return;
    }

    form.transform((data) => {
        // The form edits the first phone and the first emergency contact only;
        // any further ones (imported players) are sent back as they were, since
        // the server replaces the whole list.
        const phone = phoneDigits(data.phone);
        const phones = [...(phone ? [phone] : []), ...(p.phones || []).slice(1)];

        const emergencyPhone = phoneDigits(data.emergency_contact_phone);
        const [firstContact, ...otherContacts] = p.emergency_contacts || [];
        // A phone typed without a name is still sent, so the server can ask for
        // the name instead of the number being dropped without a word.
        const editedContact = (data.emergency_contact_name || emergencyPhone) ? [{
            name: data.emergency_contact_name,
            relationship: data.emergency_contact_relationship || null,
            phones: [...(emergencyPhone ? [emergencyPhone] : []), ...(firstContact?.phones || []).slice(1)],
        }] : [];
        const emergencyContacts = [
            ...editedContact,
            ...otherContacts.map((c) => ({ name: c.name, relationship: c.relationship || null, phones: c.phones || [] })),
        ];

        return {
        ...(isEdit ? { _method: 'put' } : {}),
        firstname: data.firstname,
        lastname: data.lastname,
        father: data.father,
        grandfather: data.grandfather,
        // Always sent, so emptying a select clears the stored value.
        father_status: data.father_status || null,
        mother_status: data.mother_status || null,
        parents_status: data.parents_status || null,
        nickname: data.nickname,
        birthdate: data.birthdate || null,
        gender: data.gender,
        health_blood_group_rhesus: data.health_blood_group_rhesus || null,
        // '' when empty, for the reason given at other_position_ids below: an
        // empty array never reaches the server, so the number could not be removed.
        phones: phones.length ? phones : '',
        email: data.email || null,
        wilaya_id: data.wilaya_id || null,
        city: data.city || null,
        is_student: data.is_student,
        member_job_id: data.member_job_id || null,
        // A club with no branches keeps the flat fields; otherwise each card holds them.
        ...(usesCards.value
            ? { registrations: data.registrations.map((card) => cardPayload(card, leftStatusId.value)) }
            : {
                licence_number: data.licence_number || null,
                status_id: data.status_id || null,
                // Only a "left" member has a leave date; empty lets the server stamp today.
                left_at: isLeftStatus.value ? (data.left_at || null) : null,
                category_id: data.category_id || null,
                position_id: data.position_id || null,
                // '' keeps an emptied list present: forceFormData drops empty arrays.
                other_position_ids: data.other_position_ids.length ? data.other_position_ids : '',
                join_year: data.join_year || null,
            }),
        picture: data.picture,
        health_medical_conditions: data.health_medical_conditions || null,
        emergency_contacts: emergencyContacts.length ? emergencyContacts : '',
        ...(isEdit ? { archived: data.archived } : {}),
    }; }).post(isEdit ? route('players.update', p.id) : route('players.store'), { forceFormData: true });
}

// The built-in "left the club" status is found by its code, never its editable name.
const isLeftStatus = computed(() => props.playerStatuses.find((s) => s.id === form.status_id)?.code === 'left');

// Picking "left" pre-fills today; the date stays editable for a past departure.
watch(isLeftStatus, (left) => {
    if (!left || form.left_at) return;
    form.left_at = localToday();
});

const cancelHref = computed(() => (isEdit ? route('players.show', p.id) : route('players.index')));
</script>

<template>
    <form @submit.prevent="submit" class="space-y-6">
        <!-- Basic info -->
        <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('basic_info') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div data-help="player-lastname">
                    <InputLabel :value="t('lastname') + ' *'" />
                    <TextInput v-model="form.lastname" class="mt-1 w-full" required />
                    <InputError :message="form.errors.lastname" class="mt-1" />
                </div>
                <div data-help="player-firstname">
                    <InputLabel :value="t('firstname') + ' *'" />
                    <TextInput v-model="form.firstname" class="mt-1 w-full" required />
                    <InputError :message="form.errors.firstname" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('nickname')" />
                    <TextInput v-model="form.nickname" class="mt-1 w-full" />
                </div>
                <div data-help="player-father">
                    <InputLabel :value="t('father')" />
                    <TextInput v-model="form.father" class="mt-1 w-full" />
                </div>
                <div data-help="player-grandfather">
                    <InputLabel :value="t('grandfather')" />
                    <TextInput v-model="form.grandfather" class="mt-1 w-full" />
                </div>
                <div data-help="player-birthdate">
                    <InputLabel :value="t('date_of_birth')" />
                    <TextInput v-model="form.birthdate" type="date" class="mt-1 w-full" />
                    <InputError :message="form.errors.birthdate" class="mt-1" />
                </div>
                <div data-help="player-gender">
                    <InputLabel :value="t('gender')" />
                    <select v-model="form.gender" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="Male">{{ t('male') }}</option>
                        <option value="Female">{{ t('female') }}</option>
                    </select>
                </div>
                <div>
                    <InputLabel :value="t('blood_group')" />
                    <select v-model="form.health_blood_group_rhesus" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="bg in ['A+','A-','B+','B-','AB+','AB-','O+','O-']" :key="bg" :value="bg">{{ bg }}</option>
                    </select>
                </div>
                <div v-if="!usesCards">
                    <InputLabel :value="t('licence_number')" />
                    <TextInput v-model="form.licence_number" class="mt-1 w-full" maxlength="50" dir="ltr" />
                    <InputError :message="form.errors.licence_number" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('phone')" />
                    <PhoneInput v-model="form.phone" class="mt-1 w-full" />
                    <InputError :message="form.errors['phones.0']" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('email')" />
                    <TextInput v-model="form.email" type="email" class="mt-1 w-full" />
                    <InputError :message="form.errors.email" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('state')" />
                    <SearchableSelect v-model="form.wilaya_id" :options="wilayaOptions" :placeholder="t('search_wilaya')" />
                    <InputError :message="form.errors.wilaya_id" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('city')" />
                    <SearchableSelect v-if="hasCityList" v-model="form.city" :options="cityOptions" :placeholder="t('search_city')" />
                    <TextInput v-else v-model="form.city" class="mt-1 w-full" />
                    <InputError :message="form.errors.city" class="mt-1" />
                </div>
            </div>
        </div>

        <!-- Family situation (owner 2026-12-18): optional, '-' = not filled in -->
        <div data-help="player-family-form" class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('family.title') }}</h2>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <InputLabel :value="t('family.father_status')" />
                    <select v-model="form.father_status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="value in PARENT_STATES" :key="value" :value="value">{{ t(fatherStatusKey(value)) }}</option>
                    </select>
                    <InputError :message="form.errors.father_status" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('family.mother_status')" />
                    <select v-model="form.mother_status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="value in PARENT_STATES" :key="value" :value="value">{{ t(motherStatusKey(value)) }}</option>
                    </select>
                    <InputError :message="form.errors.mother_status" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('family.parents_status')" />
                    <select v-model="form.parents_status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="value in PARENTS_STATES" :key="value" :value="value">{{ t(parentsStatusKey(value)) }}</option>
                    </select>
                    <InputError :message="form.errors.parents_status" class="mt-1" />
                </div>
            </div>
        </div>

        <!-- Club details -->
        <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('role_and_position') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div v-if="!usesCards">
                    <InputLabel :value="t('membership_id')" />
                    <TextInput :model-value="membershipPreview" class="mt-1 w-full bg-slate-50 dark:bg-slate-950" readonly disabled />
                    <p class="mt-1 text-xs text-slate-400">{{ t('auto_generated') }}</p>
                </div>
                <div v-if="!usesCards">
                    <InputLabel :value="t('join_year')" />
                    <TextInput v-model="form.join_year" type="number" min="1900" :max="defaultJoinYear + 1" class="mt-1 w-full" />
                    <InputError :message="form.errors.join_year" class="mt-1" />
                </div>
                <div v-if="!usesCards">
                    <InputLabel :value="t('category')" />
                    <select v-model="form.category_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">{{ t('select_category') }}</option>
                        <option v-for="cat in categories" :key="cat.id" :value="cat.id">{{ cat.localized_name || cat.name }}</option>
                    </select>
                    <InputError :message="form.errors.category_id" class="mt-1" />
                </div>
                <div v-if="!usesCards">
                    <InputLabel :value="t('main_position')" />
                    <select v-model="form.position_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="pos in positions" :key="pos.id" :value="pos.id">{{ positionLabel(pos) }}</option>
                    </select>
                </div>
                <div v-if="!usesCards">
                    <InputLabel :value="t('other_positions')" />
                    <div v-if="chosenOtherPositions.length" class="mt-1 flex flex-wrap gap-1.5">
                        <span v-for="pos in chosenOtherPositions" :key="pos.id"
                            class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                            {{ pos.abbreviation }}
                            <button type="button" @click="removeOtherPosition(pos.id)" :aria-label="t('remove')" class="text-slate-400 hover:text-rose-500 dark:hover:text-rose-400">&times;</button>
                        </span>
                    </div>
                    <SearchableSelect v-if="otherPositionOptions.length" :model-value="''" :options="otherPositionOptions"
                        :placeholder="t('add_position')" class="mt-1" @update:modelValue="addOtherPosition" />
                    <InputError :message="form.errors.other_position_ids" class="mt-1" />
                </div>
                <div class="sm:col-span-2 lg:col-span-3">
                    <InputLabel :value="t('branches') + (branches.length ? ' *' : '')" />
                    <SearchableSelect v-if="branchOptions.length" v-model="branchPick" :options="branchOptions" :placeholder="t('add_branch')" class="mt-1" data-help="player-add-branch" @update:modelValue="addBranch" />
                    <InputError :message="form.errors.registrations" class="mt-1" />
                    <p v-if="!branches.length" class="mt-1 text-xs text-slate-400">
                        {{ t('no_branches_hint') }}
                        <Link :href="route('branches.index')" class="text-primary-600 hover:underline dark:text-primary-300">{{ t('branches') }}</Link>
                    </p>
                </div>
                <div v-if="form.registrations.length" class="space-y-4 sm:col-span-2 lg:col-span-3">
                    <RegistrationCard
                        v-for="(card, index) in form.registrations"
                        :key="card.branch_id"
                        :card="card"
                        :index="index"
                        :data-help="['player-branch-card', 'player-branch-card-2'][index] ?? null"
                        :branch="branchesById[card.branch_id] || { id: card.branch_id, name: `#${card.branch_id}` }"
                        :categories="categories"
                        :groups="trainingGroups"
                        :positions="positions"
                        :player-statuses="playerStatuses"
                        :sporting-statuses="sportingStatuses"
                        :errors="form.errors"
                        @remove="removeCard(index)"
                        @delete="deletingCard = card"
                    />
                </div>
                <div v-if="!usesCards">
                    <InputLabel :value="t('membership_status')" />
                    <!-- Options come from the player_statuses lookup, so they are
                         managed in Settings and translate with the interface. -->
                    <select v-model="form.status_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option :value="null">-</option>
                        <option v-for="s in playerStatuses" :key="s.id" :value="s.id">{{ s.localized_name }}</option>
                    </select>
                    <InputError :message="form.errors.status_id" class="mt-1" />
                </div>
                <div v-if="!usesCards && isLeftStatus">
                    <InputLabel :value="t('left_at')" />
                    <TextInput v-model="form.left_at" type="date" class="mt-1 w-full" />
                    <InputError :message="form.errors.left_at" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('status')" />
                    <select :value="form.is_student ? 'student' : 'worker'" @change="pickStudent($event.target.value)" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="student">{{ t('student') }}</option>
                        <option value="worker">{{ t('worker') }}</option>
                    </select>
                </div>
                <div v-if="!form.is_student">
                    <div class="flex items-center justify-between">
                        <InputLabel :value="t('job')" />
                        <IconButton v-if="can('categories', 'add')" icon="plus" :label="t('new_job')" variant="primary" plain size="sm" @click="showJobModal = true" />
                    </div>
                    <select v-model="form.member_job_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="">-</option>
                        <option v-for="job in jobList" :key="job.id" :value="job.id">{{ job.localized_name || job.name }}</option>
                    </select>
                    <p v-if="jobNotice" class="mt-1 text-xs text-amber-600 dark:text-amber-400">{{ jobNotice }}</p>
                </div>
                <div v-if="isEdit" class="flex items-center gap-2 pt-6">
                    <input type="checkbox" v-model="form.archived" id="archived" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                    <label for="archived" class="text-sm text-slate-700 dark:text-slate-200">{{ t('archived') }}</label>
                </div>
            </div>
        </div>

        <!-- Health & emergency -->
        <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('health_information') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <InputLabel :value="t('medical_conditions')" />
                    <textarea v-model="form.health_medical_conditions" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                </div>
                <div>
                    <InputLabel :value="t('emergency_contact') + ' - ' + t('name')" />
                    <TextInput v-model="form.emergency_contact_name" class="mt-1 w-full" />
                    <InputError :message="form.errors['emergency_contacts.0.name']" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('emergency_contact') + ' - ' + t('phone')" />
                    <PhoneInput v-model="form.emergency_contact_phone" class="mt-1 w-full" />
                    <InputError :message="form.errors['emergency_contacts.0.phones.0']" class="mt-1" />
                </div>
            </div>
        </div>

        <!-- Picture -->
        <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="mb-4 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('picture') }}</h2>
            <div class="flex items-center gap-4">
                <img v-if="shownImage" :src="shownImage" alt="" class="h-24 w-24 rounded-lg object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                <div v-else class="flex h-24 w-24 items-center justify-center rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-400 text-xs">{{ t('picture') }}</div>
                <div class="flex-1" @drop.prevent="onDrop" @dragover.prevent>
                    <label class="flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 border-dashed border-slate-300 dark:border-slate-700 px-4 py-4 text-center hover:border-primary-400">
                        <span class="text-sm text-slate-500 dark:text-slate-400">{{ t('drag_drop_image') }}</span>
                        <input type="file" accept="image/*" class="hidden" @change="onFileChange" />
                    </label>
                    <IconButton v-if="previewUrl" class="mt-2" icon="trash" :label="t('remove')" variant="danger" plain size="sm" @click="clearPicture" />
                    <InputError :message="form.errors.picture" class="mt-1" />
                </div>
            </div>
        </div>

        <div class="flex items-center justify-end gap-3">
            <Link :href="cancelHref"><SecondaryButton type="button">{{ t('cancel') }}</SecondaryButton></Link>
            <PrimaryButton :disabled="form.processing" data-help="player-save">{{ isEdit ? t('save_changes') : t('save') }}</PrimaryButton>
        </div>
    </form>

    <!--
        Deliberately OUTSIDE the <form> above. Modal.vue has no Teleport, so
        its content is a plain DOM descendant of wherever it's mounted — if
        it were nested inside the player <form>, the nearest form ancestor
        for its inputs would be THIS form, and pressing Enter in a job-name
        field would implicitly submit (save) the half-filled player instead
        of creating the job. Mounting it as a sibling here, and giving it
        its own <form> internally, gives Enter the right target.
    -->
    <JobQuickCreateModal :show="showJobModal" @close="showJobModal = false" @created="onJobCreated" />
    <ConfirmModal :show="!!deletingCard" :message="t('registration_delete_confirm')" @confirm="deleteCard" @cancel="deletingCard = null" />
</template>
