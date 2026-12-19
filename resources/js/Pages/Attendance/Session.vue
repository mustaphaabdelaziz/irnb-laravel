<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
import MenuButton from '@/Components/MenuButton.vue';
import PageActions from '@/Components/PageActions.vue';
import Modal from '@/Components/Modal.vue';
import InputError from '@/Components/InputError.vue';
import { useCan } from '@/Composables/useCan';
import { categoriesForBranch } from '@/lib/categoryPicker';
import { groupsFor } from '@/lib/groupPicker';
import { useAttendanceCodes } from '@/Composables/useAttendanceCodes';
import SessionCoaches from './Partials/SessionCoaches.vue';
import { foldText } from '@/lib/nameKey';

const props = defineProps({
    session: { type: Object, required: true },
    saved: { type: Boolean, default: false },
    marksCount: { type: Number, default: 0 },
    rows: { type: Array, default: () => [] },
    candidates: { type: Array, default: () => [] },
    coachLines: { type: Array, default: () => [] },
    coachOptions: { type: Array, default: () => [] },
    legacyCoach: { type: String, default: null },
    future: { type: Boolean, default: false },
    canSeeMoney: { type: Boolean, default: false },
    canEditMoney: { type: Boolean, default: false },
    statuses: { type: Array, default: () => [] },
    reasons: { type: Array, default: () => [] },
    allCategories: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    playerStatuses: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] }, // the training groups of the session's category: [{ id, branch_id, category_id, name }]
});
const { t, locale } = useI18n();
const { can } = useCan();
const { codes, label, chipStyle, takesMinutes } = useAttendanceCodes();
// A hidden custom code is offered only on a row whose saved mark already has it.
const savedStatus = Object.fromEntries(props.rows.map((r) => [r.player_id, r.status]));
const offered = (row, s) => codes.value[s]?.active !== false || savedStatus[row.player_id] === s;
const page = usePage();
const errors = computed(() => page.props.errors ?? {});

const cancelled = computed(() => props.session.state === 'cancelled');
const editable = computed(() => can('attendance', 'edit') && !cancelled.value);

// Paper sheet for this session: blank, or with the marks once they are saved.
const sheetHref = computed(() => route('attendance.sheets.session', props.session.id));
const filledSheetHref = computed(() => route('attendance.sheets.session', { session: props.session.id, filled: 1 }));
// Both sheets behind one print menu (owner 2026-12-19); the filled one waits for saved marks.
const printItems = computed(() => [
    { key: 'blank', icon: 'print', label: t('print_menu.blank_sheet'), hint: t('att.sheet.print_hint'), href: sheetHref.value, target: '_blank' },
    { key: 'filled', icon: 'clipboard', label: t('print_menu.filled_sheet'), hint: t('print_menu.filled_hint'),
      href: filledSheetHref.value, target: '_blank', disabled: !props.saved, disabledHint: t('print_menu.filled_needs_save') },
]);
const dateLabel = computed(() => new Date(`${props.session.date}T00:00:00`).toLocaleDateString(locale.value === 'ar' ? 'ar' : locale.value, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }));

const rows = ref(props.rows.map((r) => ({ ...r, note: r.note ?? '' })));
const log = reactive({ title: props.session.title ?? '', notes: props.session.notes ?? '' });

// Marks not yet saved: the table differs from the stored marks.
const marksKey = (list) => JSON.stringify(list.map((r) => [r.player_id, r.status, r.minutes || null, r.reason || null, r.note || '']));
const marksUnsaved = computed(() => marksKey(rows.value) !== marksKey(props.rows));

const takesReason = (s) => s === 'absent_excused' || s === 'not_training';
function setStatus(row, status) {
    row.status = status;
    if (!takesMinutes(status)) row.minutes = null;
    if (!takesReason(status)) row.reason = null;
    if (status === 'absent_excused' && !row.reason) row.reason = 'other';
}
const allPresent = () => rows.value.forEach((r) => setStatus(r, 'present'));

const idleChip = 'bg-slate-100 text-slate-500 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-slate-800';
const counts = computed(() => rows.value.reduce((acc, r) => ((acc[r.status] = (acc[r.status] ?? 0) + 1), acc), {}));

// ---- Add a player by hand: any active player, searched by full name ----
const query = ref('');
// Folded like the player search: "eric" finds "Éric", «ابراهيم» finds «إبراهيم».
const fold = (v) => foldText(String(v ?? '').normalize('NFKD').replace(/\p{M}/gu, ''));
const matches = computed(() => {
    const q = fold(query.value.trim());
    if (!q) return [];
    const listed = new Set(rows.value.map((r) => r.player_id));

    return props.candidates.filter((c) => !listed.has(c.id) && fold(c.name).includes(q)).slice(0, 20);
});
function addPlayer(p) {
    if (!rows.value.some((r) => r.player_id === p.id)) rows.value.push({ player_id: p.id, name: p.name, picture: p.picture, category: null, status: 'present', minutes: null, reason: null, note: '' });
    query.value = '';
}
const removeRow = (row) => (rows.value = rows.value.filter((r) => r !== row));

const saving = ref(false);
const coachesBlock = ref(null);
// One click saves both: coach answers not yet saved go first (a successful marks save remounts
// the page and would drop them); if they fail, nothing else is sent and everything stays on screen.
async function save() {
    if (coachesBlock.value?.unsaved) {
        saving.value = true;
        try {
            await coachesBlock.value.save();
        } catch {
            saving.value = false;
            return;
        }
    }
    router.put(route('attendance.sessions.marks', props.session.id), {
        ...log,
        marks: rows.value.map(({ name, picture, category, ...mark }) => mark),
    }, { preserveScroll: true, preserveState: 'errors', onStart: () => (saving.value = true), onFinish: () => (saving.value = false) });
}
const rowError = (i) => ['minutes', 'reason', 'note', 'status'].map((f) => errors.value[`marks.${i}.${f}`]).map(tr).find(Boolean);

// ---- Cancel ----
const showCancel = ref(false);
const cancelForm = useForm({ reason: '' });
const submitCancel = () => cancelForm.post(route('attendance.sessions.cancel', props.session.id), { onSuccess: () => (showCancel.value = false) });

// ---- Delete / erase marks ----
// Erasing only makes sense once there is something to erase (marks, or a cancellation).
const canReset = computed(() => props.saved || cancelled.value);
const showDelete = ref(false);
const deleteMode = ref('delete');
const deleting = ref(false);
const openDelete = () => {
    deleteMode.value = 'delete';
    showDelete.value = true;
};
const submitDelete = () => {
    const options = { onStart: () => (deleting.value = true), onFinish: () => (deleting.value = false), onSuccess: () => (showDelete.value = false) };
    if (deleteMode.value === 'reset') {
        router.post(route('attendance.sessions.reset', props.session.id), {}, options);
    } else {
        router.delete(route('attendance.sessions.destroy', props.session.id), options);
    }
};
// ---- Edit: details any time; branch, group, roster, categories and kind until marks are first saved ----
const handAdded = computed(() => props.session.kind !== 'regular');
const showEdit = ref(false);
const editForm = useForm({ title: '', date: '', start_time: '', end_time: '', notes: '', branch_id: null, group_id: null, roster_status_ids: [], kind: 'extra', category_ids: [] });
// The training groups of the chosen branch and the session's category; none = the field is not shown.
const editGroups = computed(() => groupsFor(props.groups, editForm.branch_id, props.session.category_id));
// The session's own categories stay listed until they are changed.
const editCategories = computed(() => categoriesForBranch(props.allCategories, editForm.branch_id, props.session.categories.map((c) => c.id)));
// A different branch offers different categories: drop the ticked ones that no longer fit.
watch(() => editForm.branch_id, (branchId, before) => {
    if (before === null || branchId === before) return; // null: the dialog is being filled
    const fits = categoriesForBranch(props.allCategories, branchId);
    editForm.category_ids = editForm.category_ids.filter((id) => fits.some((c) => c.id === id));
    // A group belongs to one branch: it does not follow the session to another.
    if (!editGroups.value.some((g) => g.id === editForm.group_id)) editForm.group_id = null;
});
const sortedKey = (ids) => [...ids].sort((a, b) => a - b).join(',');
let prefilledStatusKey = '';
function openEdit() {
    const s = props.session;
    prefilledStatusKey = sortedKey(s.roster_status_ids ?? []);
    Object.assign(editForm, {
        // Title and notes come from the side panel, so text typed there is not lost.
        title: log.title, date: s.date, start_time: s.start_time, end_time: s.end_time, notes: log.notes,
        branch_id: s.branch_id, group_id: s.group_id ?? null, roster_status_ids: [...(s.roster_status_ids ?? [])], kind: s.kind, category_ids: s.categories.map((c) => c.id),
    });
    editForm.clearErrors();
    showEdit.value = true;
}
// Locked or unchanged roster fields are left out, so the server keeps them as they are.
function editPayload(d) {
    const s = props.session;
    const out = { title: d.title || null, date: d.date, start_time: d.start_time, end_time: d.end_time, notes: d.notes || null };
    if (!props.saved) {
        // Only a real change is sent: the pre-filled set is the effective default, and sending it back would pin it.
        if (props.playerStatuses.length && sortedKey(d.roster_status_ids) !== prefilledStatusKey) out.roster_status_ids = d.roster_status_ids;
        if (handAdded.value && d.kind !== s.kind) out.kind = d.kind;
        if (handAdded.value && props.branches.length && d.branch_id !== s.branch_id) out.branch_id = d.branch_id;
        // A pre-season session never has a group: the server clears it with the kind.
        if (handAdded.value && d.kind !== 'preseason' && (d.group_id ?? null) !== (s.group_id ?? null)) out.group_id = d.group_id ?? null;
        if (d.kind === 'preseason' && sortedKey(d.category_ids) !== sortedKey(s.categories.map((c) => c.id))) out.category_ids = d.category_ids;
    }
    return out;
}
function submitEdit() {
    const payload = editPayload(editForm.data());
    // Same roster: the page stays as it is (unsaved marks included) and the side panel shows the saved text.
    // A new roster remounts the page, losing unsaved marks ('errors' keeps the modal open on a validation error).
    // Before the first save the roster also depends on the date (players who left by then drop out).
    // The side-panel text is not lost either way: the dialog was filled from it and saves it.
    const reshapesRoster = (!props.saved && payload.date !== props.session.date)
        || ['branch_id', 'group_id', 'kind', 'category_ids', 'roster_status_ids'].some((f) => f in payload);
    if (reshapesRoster && marksUnsaved.value && !window.confirm(t('att.edit_discard_confirm'))) return;
    editForm.transform(() => payload).put(route('attendance.sessions.update', props.session.id), {
        preserveScroll: true,
        preserveState: reshapesRoster ? 'errors' : true,
        onSuccess: () => {
            if (!reshapesRoster) Object.assign(log, { title: editForm.title, notes: editForm.notes });
            showEdit.value = false;
        },
    });
}

const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const tr = (e) => (typeof e === 'string' && e.startsWith('att.') ? t(e) : e);
</script>

<template>
    <Head :title="t('attendance')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <Link :href="route('attendance.index', { category_id: session.category_id, month: session.date.slice(0, 7), branch_id: session.branch_id ?? undefined })" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 rtl:rotate-180 dark:hover:text-slate-300"><Icon name="back" /></Link>
                    <div>
                        <h1 class="flex items-center gap-2 text-lg font-bold text-slate-900 dark:text-slate-100">
                            <img v-if="session.branch?.logo_url" :src="session.branch.logo_url" alt="" class="h-6 w-6 rounded object-contain" />
                            <span>{{ [session.branch?.name, session.category, session.group].filter(Boolean).join(' · ') }} · {{ t(`att.kind.${session.kind}`) }}</span>
                        </h1>
                        <p class="text-sm capitalize text-slate-500 dark:text-slate-400">{{ dateLabel }} · <span dir="ltr">{{ session.start_time }}–{{ session.end_time }}</span> · <span data-help="att-state">{{ t(`att.state.${session.state}`) }}</span></p>
                        <p v-if="session.moved_from" class="text-xs text-slate-400">{{ t('att.moved_from', { date: session.moved_from }) }}</p>
                    </div>
                </div>
                <PageActions class="print:hidden">
                    <MenuButton v-if="!cancelled" icon="print" :label="t('print')" :items="printItems" data-help="att-print" />
                    <template v-if="editable">
                        <IconButton icon="pencil" :label="t('att.edit')" @click="openEdit" />
                        <IconButton data-help="att-cancel" icon="xcircle" :label="t('att.cancel')" variant="danger" @click="showCancel = true" />
                    </template>
                    <IconButton v-if="can('attendance', 'edit')" data-help="att-delete" icon="trash" :label="t('att.delete_session')" variant="danger" @click="openDelete" />
                </PageActions>
            </div>
        </template>

        <p v-if="cancelled" data-help="att-cancelled-banner" class="mb-4 rounded-lg bg-slate-100 p-3 text-sm text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('att.cancelled_because', { reason: session.cancel_reason }) }}</p>
        <p v-else-if="!saved" data-help="att-not-saved" class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">{{ t('att.not_saved') }}</p>
        <InputError :message="tr(errors.session)" class="mb-2" />

        <div class="grid gap-4 lg:grid-cols-3">
            <section class="rounded-xl bg-white ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800 lg:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 p-3 dark:border-slate-800">
                    <div class="flex flex-wrap gap-2 text-xs">
                        <span v-for="s in statuses" :key="s" v-show="counts[s]" class="rounded-full px-2 py-0.5" :style="chipStyle(s)">{{ label(s) }}: {{ counts[s] }}</span>
                    </div>
                    <IconButton v-if="editable" icon="check" :label="t('att.all_present')" variant="success" size="sm" @click="allPresent" />
                </div>
                <ul data-help="att-roster">
                    <li v-for="(row, i) in rows" :key="row.player_id" :data-help="i === 0 ? 'att-row-status' : null" class="border-b border-slate-100 p-3 last:border-0 dark:border-slate-800">
                        <div class="flex flex-wrap items-center gap-2">
                            <img v-if="row.picture" :src="row.picture" :alt="row.name" loading="lazy" class="h-9 w-9 shrink-0 rounded-full object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                            <span v-else class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary-50 text-sm font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20">{{ (row.name || '?').charAt(0).toUpperCase() }}</span>
                            <span class="min-w-[10rem] flex-1 font-medium text-slate-900 dark:text-slate-100">
                                {{ row.name }}
                                <span v-if="row.category" class="ms-1 text-xs font-normal text-slate-400">{{ row.category }}</span>
                            </span>
                            <button v-for="s in statuses.filter((st) => offered(row, st))" :key="s" :data-help="i === 0 ? { late: 'att-row-late', absent_excused: 'att-row-excused' }[s] : null" type="button" :disabled="!editable" class="rounded-lg px-2 py-1 text-xs font-semibold" :class="row.status === s ? '' : idleChip" :style="row.status === s ? chipStyle(s) : null" @click="setStatus(row, s)">{{ label(s) }}</button>
                            <IconButton v-if="editable" icon="trash" :label="t('att.remove')" variant="danger" plain size="sm" @click="removeRow(row)" />
                        </div>
                        <div v-if="takesMinutes(row.status) || takesReason(row.status) || row.note" class="mt-2 flex flex-wrap items-center gap-2">
                            <label v-if="takesMinutes(row.status)" class="text-xs text-slate-500 dark:text-slate-400">{{ t('att.minutes') }}
                                <input v-model.number="row.minutes" data-help="att-minutes" type="number" min="1" max="600" :disabled="!editable" :class="[input, 'ms-1 w-20']" />
                            </label>
                            <label v-if="takesReason(row.status)" class="text-xs text-slate-500 dark:text-slate-400">{{ t('att.reason') }}
                                <select v-model="row.reason" data-help="att-reason" :disabled="!editable" :class="[input, 'ms-1']">
                                    <option :value="null">—</option>
                                    <option v-for="r in reasons" :key="r" :value="r">{{ t(`att.reason.${r}`) }}</option>
                                </select>
                            </label>
                            <input v-model="row.note" type="text" maxlength="255" :placeholder="t('att.note')" :disabled="!editable" :class="[input, 'min-w-[12rem] flex-1']" />
                        </div>
                        <InputError :message="rowError(i)" />
                    </li>
                </ul>
                <div v-if="editable && candidates.length" class="border-t border-slate-100 p-3 dark:border-slate-800">
                    <input :value="query" @input="query = $event.target.value" data-help="att-guest" type="search" :placeholder="t('att.add_player_search')" :aria-label="t('att.add_player')" :class="[input, 'w-full']" />
                    <ul v-if="matches.length" class="mt-2 max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-lg ring-1 ring-slate-200 dark:divide-slate-800 dark:ring-slate-700">
                        <li v-for="(c, j) in matches" :key="c.id" :data-help="j === 0 ? 'att-guest-result' : null">
                            <button type="button" class="flex w-full flex-wrap items-center justify-between gap-x-3 px-3 py-1.5 text-start text-sm hover:bg-slate-50 dark:hover:bg-slate-800" @click="addPlayer(c)">
                                <span class="font-medium text-slate-900 dark:text-slate-100">{{ c.name }}</span>
                                <span class="text-xs text-slate-500 dark:text-slate-400">{{ [c.in_branch ? null : c.branches, c.category, c.status].filter(Boolean).join(' · ') }}</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else-if="query.trim()" class="mt-2 text-xs text-slate-500 dark:text-slate-400">{{ t('no_results') }}</p>
                </div>
            </section>

            <section class="h-fit space-y-3 rounded-xl bg-white p-4 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <SessionCoaches ref="coachesBlock" :session-id="session.id" :lines="coachLines" :coach-options="coachOptions" :legacy-coach="legacyCoach" :editable="editable" :future="future" :can-see-money="canSeeMoney" :can-edit-money="canEditMoney" />
                <hr class="border-slate-200 dark:border-slate-800" />
                <label class="block text-sm">{{ t('att.title_goal') }}<input v-model="log.title" type="text" maxlength="150" :placeholder="t('att.title_placeholder')" :disabled="!editable" :class="[input, 'mt-1 block w-full']" /></label>
                <label class="block text-sm">{{ t('att.notes') }}<textarea v-model="log.notes" rows="4" maxlength="2000" :disabled="!editable" :class="[input, 'mt-1 block w-full']"></textarea></label>
                <InputError :message="tr(errors.marks)" />
                <button v-if="editable" data-help="att-save" type="button" :disabled="saving || !rows.length" class="w-full rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50" @click="save">{{ t('att.save') }}</button>
            </section>
        </div>

        <Modal :show="showCancel" max-width="md" @close="showCancel = false">
            <form class="space-y-3 p-5" @submit.prevent="submitCancel">
                <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ t('att.cancel') }}</h2>
                <label class="block text-sm">{{ t('att.cancel_reason') }}<input v-model="cancelForm.reason" data-help="att-cancel-reason" type="text" maxlength="255" :class="[input, 'mt-1 block w-full']" /></label>
                <InputError :message="tr(cancelForm.errors.reason)" />
                <div class="flex justify-end gap-2">
                    <button type="button" class="rounded-lg px-3 py-2 text-sm text-slate-500 ring-1 ring-slate-200 dark:ring-slate-700 dark:text-slate-400" @click="showCancel = false">{{ t('att.close') }}</button>
                    <button type="submit" data-help="att-cancel-confirm" :disabled="cancelForm.processing" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700">{{ t('att.cancel') }}</button>
                </div>
            </form>
        </Modal>

        <Modal :show="showDelete" max-width="md" @close="showDelete = false">
            <form class="space-y-3 p-5" @submit.prevent="submitDelete">
                <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ t('att.delete_session') }}</h2>
                <div data-help="att-delete-choices" class="space-y-3">
                    <label class="flex gap-2 rounded-lg p-3 text-sm ring-1 ring-slate-200 dark:ring-slate-700">
                        <input v-model="deleteMode" type="radio" value="delete" class="mt-0.5" />
                        <span>
                            <span class="block font-semibold text-slate-900 dark:text-slate-100">{{ t('att.delete_choice_delete') }}</span>
                            <span class="block text-slate-500 dark:text-slate-400">{{ t('att.delete_choice_delete_hint') }}</span>
                            <span v-if="session.kind === 'regular'" class="block text-slate-500 dark:text-slate-400">{{ t('att.delete_regular_hint') }}</span>
                        </span>
                    </label>
                    <label v-if="canReset" data-help="att-delete-reset" class="flex gap-2 rounded-lg p-3 text-sm ring-1 ring-slate-200 dark:ring-slate-700">
                        <input v-model="deleteMode" type="radio" value="reset" class="mt-0.5" />
                        <span>
                            <span class="block font-semibold text-slate-900 dark:text-slate-100">{{ t('att.delete_choice_reset') }}</span>
                            <span class="block text-slate-500 dark:text-slate-400">{{ t('att.delete_choice_reset_hint') }}</span>
                        </span>
                    </label>
                </div>
                <p v-if="marksCount" class="rounded-lg bg-rose-50 p-3 text-sm font-semibold text-rose-700 dark:bg-rose-500/10 dark:text-rose-300">{{ t('att.delete_marks_count', { count: marksCount }) }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="rounded-lg px-3 py-2 text-sm text-slate-500 ring-1 ring-slate-200 dark:ring-slate-700 dark:text-slate-400" @click="showDelete = false">{{ t('att.close') }}</button>
                    <button type="submit" data-help="att-delete-confirm" :disabled="deleting" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-50">{{ deleteMode === 'reset' ? t('att.reset_confirm') : t('att.delete_confirm') }}</button>
                </div>
            </form>
        </Modal>

        <Modal :show="showEdit" max-width="lg" @close="showEdit = false">
            <form class="space-y-3 p-5" @submit.prevent="submitEdit">
                <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ t('att.edit_session') }}</h2>
                <label class="block text-sm">{{ t('att.title_goal') }}<input v-model="editForm.title" type="text" maxlength="150" :placeholder="t('att.title_placeholder')" :class="[input, 'mt-1 block w-full']" /></label>
                <label class="block text-sm">{{ t('att.date') }}<input v-model="editForm.date" type="date" :class="[input, 'mt-1 block w-full']" /></label>
                <div class="flex gap-2">
                    <label class="flex-1 text-sm">{{ t('att.start') }}<input v-model="editForm.start_time" type="time" :class="[input, 'mt-1 block w-full']" /></label>
                    <label class="flex-1 text-sm">{{ t('att.end') }}<input v-model="editForm.end_time" type="time" :class="[input, 'mt-1 block w-full']" /></label>
                </div>
                <label class="block text-sm">{{ t('att.notes') }}<textarea v-model="editForm.notes" rows="3" maxlength="2000" :class="[input, 'mt-1 block w-full']"></textarea></label>

                <div v-if="!saved && (handAdded || playerStatuses.length)" class="space-y-3 border-t border-slate-100 pt-3 dark:border-slate-800">
                    <div v-if="handAdded" class="inline-flex rounded-lg p-0.5 ring-1 ring-slate-200 dark:ring-slate-700" role="radiogroup" :aria-label="t('att.col.kind')">
                        <button v-for="k in ['extra', 'preseason']" :key="k" type="button" role="radio" :aria-checked="editForm.kind === k" class="rounded-md px-3 py-1 text-sm font-semibold" :class="editForm.kind === k ? (k === 'preseason' ? 'bg-amber-500 text-white' : 'bg-primary-600 text-white') : 'text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 dark:text-slate-400'" @click="editForm.kind = k">{{ t(`att.kind.${k}`) }}</button>
                    </div>
                    <label v-if="handAdded && branches.length" class="block text-sm">{{ t('branch') }}
                        <select v-model="editForm.branch_id" :class="[input, 'mt-1 block w-full']">
                            <option :value="null" disabled>{{ t('select') }}</option>
                            <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </select>
                    </label>
                    <label v-if="handAdded && editForm.kind !== 'preseason' && editGroups.length" class="block text-sm">{{ t('att.group') }}
                        <select v-model="editForm.group_id" :class="[input, 'mt-1 block w-full']">
                            <option :value="null">{{ t('att.group_whole') }}</option>
                            <option v-for="g in editGroups" :key="g.id" :value="g.id">{{ g.name }}</option>
                        </select>
                    </label>
                    <fieldset v-if="editForm.kind === 'preseason'" class="text-sm">
                        <legend class="mb-1">{{ t('att.categories') }}</legend>
                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                            <label v-for="c in editCategories" :key="c.id" class="inline-flex items-center gap-1.5">
                                <input v-model="editForm.category_ids" type="checkbox" :value="c.id" class="rounded border-slate-300 text-primary-600 dark:border-slate-700 dark:bg-slate-900" />
                                {{ c.name }}
                            </label>
                        </div>
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('att.categories_help') }}</p>
                    </fieldset>
                    <fieldset v-if="playerStatuses.length" class="text-sm">
                        <legend class="mb-1">{{ t('att.roster_statuses') }}</legend>
                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                            <label v-for="s in playerStatuses" :key="s.id" class="inline-flex items-center gap-1.5">
                                <input v-model="editForm.roster_status_ids" type="checkbox" :value="s.id" class="rounded border-slate-300 text-primary-600 dark:border-slate-700 dark:bg-slate-900" />
                                {{ s.name }}
                            </label>
                        </div>
                    </fieldset>
                </div>
                <p v-else-if="saved" class="rounded-lg bg-slate-50 p-2 text-xs text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t(groups.length ? 'att.edit_locked_hint_groups' : 'att.edit_locked_hint') }}</p>

                <InputError v-for="(e, k) in editForm.errors" :key="k" :message="tr(e)" />
                <div class="flex justify-end gap-2">
                    <button type="button" class="rounded-lg px-3 py-2 text-sm text-slate-500 ring-1 ring-slate-200 dark:ring-slate-700 dark:text-slate-400" @click="showEdit = false">{{ t('att.close') }}</button>
                    <button type="submit" :disabled="editForm.processing || (editForm.kind === 'preseason' && !saved && !editForm.category_ids.length) || (!saved && playerStatuses.length > 0 && !editForm.roster_status_ids.length)" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('att.save') }}</button>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
