<script setup>
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useCan } from '@/Composables/useCan';
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { ageRangeLabel } from '@/lib/documentAge';
import { localToday } from '@/lib/localDate';

const props = defineProps({
    playerId: { type: Number, required: true },
    // DocumentChecklist::for(): { registration_id, left, items, missing_count, expiring_count }
    checklist: { type: Object, required: true },
    // Which registration new records go on; null for a player with none.
    registrationId: { type: Number, default: null },
});

const { t } = useI18n();

const ageLabel = (type) => ageRangeLabel(t, type);
const { can } = useCan();

// Image types make phone browsers offer the camera. No `capture` attribute, so
// the gallery and the file picker stay available too.
const ACCEPT = 'application/pdf,image/jpeg,image/png,image/webp,.pdf,.jpg,.jpeg,.png,.webp';

const STATE_COLORS = {
    received_scanned: 'emerald',
    received_paper: 'blue',
    expires_soon: 'amber',
    expired: 'rose',
    incomplete: 'amber',
    missing: 'rose',
    not_required: 'slate',
};

const stateLabels = computed(() => ({
    received_scanned: t('doc_state_received_scanned'),
    received_paper: t('doc_state_received_paper'),
    expires_soon: t('doc_state_expires_soon'),
    expired: t('doc_state_expired'),
    incomplete: t('doc_state_incomplete'),
    missing: t('doc_state_missing'),
    not_required: t('doc_state_not_required'),
}));

const reasonLabels = computed(() => ({
    exempt: t('doc_reason_exempt'),
    optional: t('doc_optional'),
    age: t('doc_reason_age'),
    left: t('doc_reason_left'),
}));

const items = computed(() => props.checklist?.items ?? []);
// Records of types this branch no longer requires: kept, shown greyed, never counted.
const retired = computed(() => props.checklist?.retired ?? []);

const fileInputClass = 'mt-1 block w-full text-xs text-slate-500 file:me-3 file:rounded-lg file:border-0 file:bg-primary-50 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-primary-700 hover:file:bg-primary-100 dark:text-slate-400 dark:file:bg-primary-500/10 dark:file:text-primary-300 dark:hover:file:bg-primary-500/15';

function formatDate(value) {
    return value ? new Date(`${value}T00:00:00`).toLocaleDateString() : '—';
}

function formatSize(bytes) {
    return bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

// Local date, not UTC: toISOString() alone would say "yesterday" before 1 a.m. in Algiers.
const todayIso = localToday;

// Laravel reports array uploads as files.0, files.1, ...
function fileErrors(form) {
    return Object.entries(form.errors)
        .filter(([key]) => key === 'files' || key.startsWith('files.'))
        .map(([, message]) => message);
}

// The profile picture already settles the Photo: nothing left to receive or exempt.
const settledByPicture = (item) => item.type.is_photo && !item.document && item.state === 'received_scanned';
const canReceive = (item) => !item.document && !settledByPicture(item) && item.type.is_active && can('documents', 'add');
const canRenew = (item) => item.document?.state === 'received' && can('documents', 'edit');
const canUpload = (item) => item.document?.state === 'received' && can('documents', 'add');
// Recorded by mistake: back to missing. Gated as delete, since its files go too.
const canUnreceive = (item) => item.document?.state === 'received' && can('documents', 'delete');
const canExempt = (item) => item.type.is_active
    && item.document?.state !== 'exempt'
    && !settledByPicture(item)
    && can('documents', 'edit');
const canUnexempt = (item) => item.document?.state === 'exempt' && can('documents', 'edit');

const fileUrl = (file) => route('players.documents.files.show', { player: props.playerId, file: file.id });
const downloadUrl = (file) => route('players.documents.files.download', { player: props.playerId, file: file.id });

// --- Mark received / renew (same form) ---
const receiving = ref(null);
const receiveForm = useForm({ document_type_id: null, branch_registration_id: null, received_at: '', valid_until: '', notes: '', copies_received: null, files: [] });

function openReceive(item) {
    receiveForm.clearErrors();
    receiveForm.document_type_id = item.type.id;
    receiveForm.branch_registration_id = props.registrationId;
    const keepDates = item.state === 'incomplete' && item.document;
    receiveForm.received_at = keepDates ? item.document.received_at : todayIso();
    receiveForm.valid_until = keepDates ? (item.document.valid_until ?? '') : '';
    receiveForm.notes = item.document?.notes ?? '';
    receiveForm.files = [];
    // Prefilled with the full number: a normal receive stays one click.
    receiveForm.copies_received = item.type.copies;
    receiving.value = item;
}

function submitReceive() {
    const item = receiving.value;
    const options = {
        preserveScroll: true,
        preserveState: true,
        forceFormData: true,
        onSuccess: () => { receiving.value = null; },
    };

    if (item.document) {
        // PHP cannot read a multipart PUT: send it as POST with the method spoofed.
        receiveForm
            .transform((data) => ({ ...data, _method: 'put' }))
            .post(route('players.documents.update', { player: props.playerId, document: item.document.id }), options);
    } else {
        receiveForm
            .transform((data) => data)
            .post(route('players.documents.store', props.playerId), options);
    }
}

// --- Add files to a received document ---
const uploading = ref(null);
const uploadForm = useForm({ files: [] });

function openUpload(item) {
    uploadForm.clearErrors();
    uploadForm.files = [];
    uploading.value = item;
}

function submitUpload() {
    uploadForm.post(route('players.documents.files.store', { player: props.playerId, document: uploading.value.document.id }), {
        preserveScroll: true,
        preserveState: true,
        forceFormData: true,
        onSuccess: () => { uploading.value = null; },
    });
}

// --- Exempt / undo ---
const exempting = ref(null);
const exemptForm = useForm({ document_type_id: null, branch_registration_id: null, reason: '' });

function openExempt(item) {
    exemptForm.clearErrors();
    exemptForm.document_type_id = item.type.id;
    exemptForm.branch_registration_id = props.registrationId;
    exemptForm.reason = '';
    exempting.value = item;
}

function submitExempt() {
    exemptForm.post(route('players.documents.exempt', props.playerId), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => { exempting.value = null; },
    });
}

const unexempting = ref(null);

function confirmUnexempt() {
    const item = unexempting.value;
    unexempting.value = null;
    router.delete(route('players.documents.unexempt', { player: props.playerId, document: item.document.id }), { preserveScroll: true, preserveState: true });
}

// --- Undo a receipt ---
const unreceiving = ref(null);

function confirmUnreceive() {
    const item = unreceiving.value;
    unreceiving.value = null;
    router.delete(route('players.documents.destroy', { player: props.playerId, document: item.document.id }), { preserveScroll: true, preserveState: true });
}

// --- Remove a file ---
const removingFile = ref(null);

function confirmRemoveFile() {
    const file = removingFile.value;
    removingFile.value = null;
    router.delete(route('players.documents.files.destroy', { player: props.playerId, file: file.id }), { preserveScroll: true, preserveState: true });
}
</script>

<template>
    <div data-help="player-documents" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-4 dark:border-slate-800">
            <h3 class="flex items-center gap-2 text-base font-semibold text-slate-900 dark:text-slate-100">
                <Icon name="folder" class="text-slate-400" /> {{ t('documents') }}
            </h3>
            <div class="flex flex-wrap items-center gap-2">
                <Badge v-if="checklist.left" :label="t('doc_reason_left')" color="slate" />
                <template v-else-if="items.length">
                    <Badge v-if="checklist.missing_count > 0" :label="t('doc_missing_count', { count: checklist.missing_count })" color="rose" />
                    <Badge v-else :label="t('doc_complete')" color="emerald" />
                    <Badge v-if="checklist.expiring_count > 0" :label="t('doc_expiring_count', { count: checklist.expiring_count })" color="amber" />
                </template>
            </div>
        </div>

        <div v-if="!items.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ checklist.registration_id && !retired.length ? t('doc_branch_requires_none') : t('no_data') }}</div>

        <ul v-else class="divide-y divide-slate-100 dark:divide-slate-800">
            <li v-for="(item, i) in items" :key="item.type.id" class="px-5 py-4" :class="{ 'opacity-60': !item.type.is_active }">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-slate-900 dark:text-slate-100">
                            {{ item.type.name }}
                            <span v-if="item.type.is_required" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-normal text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t('doc_required') }}</span>
                            <span v-if="ageLabel(item.type)" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-normal text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ ageLabel(item.type) }}</span>
                            <span v-if="item.type.copies > 1" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-normal text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t('doc_copies_count', { count: item.type.copies }) }}</span>
                            <span v-if="item.state === 'incomplete'" class="rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-medium text-amber-800 dark:bg-amber-500/15 dark:text-amber-200">{{ t('doc_copies_of', { received: item.document.copies_received, total: item.type.copies }) }}</span>
                            <span v-if="!item.type.is_active" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-normal text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t('doc_inactive_type') }}</span>
                        </p>
                        <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500 dark:text-slate-400">
                            <span v-if="item.type.is_photo">{{ t('doc_photo_hint') }}</span>
                            <span v-if="item.document?.received_at">{{ t('doc_received_on') }} {{ formatDate(item.document.received_at) }}</span>
                            <span v-if="item.document?.valid_until">{{ t('doc_valid_until') }} {{ formatDate(item.document.valid_until) }}</span>
                            <span v-if="item.document?.state === 'exempt' && item.document.exempt_reason">{{ t('doc_exempt_reason') }}: {{ item.document.exempt_reason }}</span>
                            <span v-if="item.document?.notes" class="italic">{{ item.document.notes }}</span>
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge :label="stateLabels[item.state]" :color="STATE_COLORS[item.state]" dot />
                        <span v-if="item.state === 'not_required' && item.reason" class="text-xs text-slate-400">{{ reasonLabels[item.reason] }}</span>
                    </div>
                </div>

                <ul v-if="item.document?.files?.length" class="mt-2 space-y-1">
                    <li v-for="file in item.document.files" :key="file.id" class="flex flex-wrap items-center gap-2 text-xs">
                        <Icon name="document" class="text-primary-500 dark:text-primary-300" />
                        <a :href="fileUrl(file)" target="_blank" rel="noopener" class="min-w-0 max-w-xs truncate font-medium text-primary-600 hover:underline dark:text-primary-300">{{ file.original_name }}</a>
                        <span class="text-slate-400">{{ formatSize(file.size) }} · {{ formatDate(file.uploaded_at) }}</span>
                        <IconButton :href="downloadUrl(file)" external icon="download" :label="t('doc_download')" plain size="sm" />
                        <IconButton v-if="can('documents', 'delete')" icon="trash" :label="t('remove')" variant="danger" plain size="sm" @click="removingFile = file" />
                    </li>
                </ul>

                <div class="mt-3 flex flex-wrap gap-2">
                    <IconButton v-if="canReceive(item)" icon="check" :label="t('doc_mark_received')" variant="success" size="sm" :data-help="i === 0 ? 'document-toggle' : (item.type.is_photo ? 'document-photo' : null)" @click="openReceive(item)" />
                    <IconButton v-if="canRenew(item)" icon="refresh" :label="t('doc_renew')" size="sm" @click="openReceive(item)" />
                    <IconButton v-if="canUpload(item)" icon="upload" :label="t('doc_upload_files')" size="sm" @click="openUpload(item)" />
                    <IconButton v-if="canExempt(item)" icon="xcircle" :label="t('doc_exempt')" size="sm" @click="openExempt(item)" />
                    <IconButton v-if="canUnexempt(item)" icon="restore" :label="t('doc_unexempt')" size="sm" @click="unexempting = item" />
                    <IconButton v-if="canUnreceive(item)" icon="eraser" :label="t('doc_unreceive')" variant="danger" size="sm" @click="unreceiving = item" />
                </div>
            </li>
        </ul>

        <details v-if="retired.length" class="border-t border-slate-100 dark:border-slate-800">
            <summary class="cursor-pointer px-5 py-3 text-sm font-medium text-slate-500 dark:text-slate-400">
                {{ t('doc_retired_title') }} ({{ retired.length }})
            </summary>
            <ul class="divide-y divide-slate-100 opacity-60 dark:divide-slate-800">
                <li v-for="item in retired" :key="`retired-${item.type.id}`" class="px-5 py-3">
                    <p class="flex flex-wrap items-center gap-2 text-sm font-medium text-slate-900 dark:text-slate-100">
                        {{ item.type.name }}
                        <Badge :label="stateLabels[item.state]" color="slate" dot />
                    </p>
                    <p class="mt-1 flex flex-wrap gap-x-3 text-xs text-slate-500 dark:text-slate-400">
                        <span v-if="item.document?.state === 'exempt'">{{ t('doc_reason_exempt') }}</span>
                        <span v-if="item.document?.received_at">{{ t('doc_received_on') }} {{ formatDate(item.document.received_at) }}</span>
                        <span v-if="item.document?.valid_until">{{ t('doc_valid_until') }} {{ formatDate(item.document.valid_until) }}</span>
                    </p>
                    <ul v-if="item.document?.files?.length" class="mt-2 space-y-1">
                        <li v-for="file in item.document.files" :key="file.id" class="flex flex-wrap items-center gap-2 text-xs">
                            <Icon name="document" class="text-slate-400" />
                            <a :href="fileUrl(file)" target="_blank" rel="noopener" class="min-w-0 max-w-xs truncate text-primary-600 hover:underline dark:text-primary-300">{{ file.original_name }}</a>
                            <IconButton :href="downloadUrl(file)" external icon="download" :label="t('doc_download')" plain size="sm" />
                        </li>
                    </ul>
                </li>
            </ul>
        </details>

        <!-- Mark received / renew -->
        <Modal :show="!!receiving" max-width="md" @close="receiving = null">
            <form v-if="receiving" class="space-y-4 p-6" @submit.prevent="submitReceive">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                    {{ receiving.document ? t('doc_renew') : t('doc_mark_received') }} · {{ receiving.type.name }}
                </h3>
                <div>
                    <InputLabel :value="t('doc_received_on')" />
                    <TextInput v-model="receiveForm.received_at" type="date" class="mt-1 w-full" :max="todayIso()" required />
                    <InputError :message="receiveForm.errors.received_at" class="mt-1" />
                </div>
                <div v-if="receiving.type.validity === 'date'">
                    <InputLabel :value="t('doc_valid_until')" />
                    <TextInput v-model="receiveForm.valid_until" type="date" class="mt-1 w-full" :min="receiveForm.received_at" required />
                    <InputError :message="receiveForm.errors.valid_until" class="mt-1" />
                </div>
                <p v-else-if="receiving.type.validity === 'season'" class="text-xs text-slate-500 dark:text-slate-400">{{ t('doc_validity_season_hint') }}</p>
                <div v-if="receiving.type.copies > 1">
                    <InputLabel :value="t('doc_copies_received')" />
                    <input v-model.number="receiveForm.copies_received" data-help="document-copies" type="number" min="1" :max="receiving.type.copies" required class="mt-1 w-full rounded-lg border-slate-300 text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/40 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100" />
                    <InputError :message="receiveForm.errors.copies_received" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('notes')" />
                    <TextInput v-model="receiveForm.notes" class="mt-1 w-full" />
                    <InputError :message="receiveForm.errors.notes" class="mt-1" />
                </div>
                <div>
                    <InputLabel :value="t('doc_files')" />
                    <input type="file" multiple :accept="ACCEPT" :class="fileInputClass" @change="receiveForm.files = Array.from($event.target.files || [])" />
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('doc_files_hint') }}</p>
                    <InputError v-for="(message, index) in fileErrors(receiveForm)" :key="index" :message="message" class="mt-1" />
                </div>
                <div class="flex justify-end gap-3">
                    <SecondaryButton type="button" @click="receiving = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="receiveForm.processing" data-help="document-save">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <!-- Add files -->
        <Modal :show="!!uploading" max-width="md" @close="uploading = null">
            <form v-if="uploading" class="space-y-4 p-6" @submit.prevent="submitUpload">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('doc_upload_files') }} · {{ uploading.type.name }}</h3>
                <div>
                    <input type="file" multiple :accept="ACCEPT" :class="fileInputClass" required @change="uploadForm.files = Array.from($event.target.files || [])" />
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('doc_files_hint') }}</p>
                    <InputError v-for="(message, index) in fileErrors(uploadForm)" :key="index" :message="message" class="mt-1" />
                </div>
                <div class="flex justify-end gap-3">
                    <SecondaryButton type="button" @click="uploading = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="uploadForm.processing || !uploadForm.files.length">{{ t('upload') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <!-- Exempt -->
        <Modal :show="!!exempting" max-width="md" @close="exempting = null">
            <form v-if="exempting" class="space-y-4 p-6" @submit.prevent="submitExempt">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('doc_exempt') }} · {{ exempting.type.name }}</h3>
                <div>
                    <InputLabel :value="t('doc_exempt_reason')" />
                    <TextInput v-model="exemptForm.reason" class="mt-1 w-full" required minlength="3" maxlength="255" />
                    <InputError :message="exemptForm.errors.reason" class="mt-1" />
                </div>
                <div class="flex justify-end gap-3">
                    <SecondaryButton type="button" @click="exempting = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="exemptForm.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!unexempting" :message="t('doc_confirm_unexempt')" @confirm="confirmUnexempt" @cancel="unexempting = null" />
        <ConfirmModal :show="!!unreceiving" :message="unreceiving?.document?.files?.length ? t('doc_confirm_unreceive_files') : t('doc_confirm_unreceive')" @confirm="confirmUnreceive" @cancel="unreceiving = null" />
        <ConfirmModal :show="!!removingFile":message="t('doc_confirm_remove_file')" @confirm="confirmRemoveFile" @cancel="removingFile = null" />
    </div>
</template>
