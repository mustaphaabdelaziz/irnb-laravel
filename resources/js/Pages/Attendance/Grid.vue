<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Icon from '@/Components/Icon.vue';
import MenuButton from '@/Components/MenuButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import { useCan } from '@/Composables/useCan';
import { useAttendanceCodes } from '@/Composables/useAttendanceCodes';
import { periodTooLong } from '@/lib/attendanceStats';

const props = defineProps({
    category: { type: Object, required: true },
    month: { type: String, required: true },
    branch: { type: Object, default: null }, // { id, name }; null when the club has no branch
    sessions: { type: Array, default: () => [] },
    rows: { type: Array, default: () => [] },
    cells: { type: Object, default: () => ({}) }, // { playerId: { sessionId: code } }
    groups: { type: Array, default: () => [] }, // the group switch: [{ id, name }]; id 0 (name null) = the sessions with no group
    groupId: { type: Number, default: null }, // the entry shown; null = the category has no groups
});
const { t, locale } = useI18n();
const { can } = useCan();
const { activeStatuses, code, label, chipStyle, tint, takesMinutes, statusOf } = useAttendanceCodes();
const page = usePage();
const editable = computed(() => can('attendance', 'edit'));
const lang = computed(() => (locale.value === 'ar' ? 'ar' : locale.value));

const values = reactive(JSON.parse(JSON.stringify(props.cells)));
const dirty = reactive(new Set());
const sent = ref([]); // session ids in the order last posted, to map `columns.{i}` errors back

const inRoster = (pid, sid) => values[pid] !== undefined && sid in values[pid];
// The first cell that takes a code, as "row-column" (the Help Center screenshots ring it).
const firstCell = computed(() => {
    for (const [r, row] of props.rows.entries()) {
        const c = props.sessions.findIndex((s) => inRoster(row.id, s.id));
        if (c !== -1) return `${r}-${c}`;
    }
    return null;
});
const dayLabel = (s) => new Date(`${s.date}T00:00:00`).toLocaleDateString(lang.value, { weekday: 'short', day: 'numeric' });
const monthLabel = computed(() => new Date(`${props.month}-01T00:00:00`).toLocaleDateString(lang.value, { month: 'long', year: 'numeric' }));

// Paper sheets for this branch, category and month: blank, or with the codes already recorded.
const branchParam = computed(() => (props.branch ? { branch_id: props.branch.id } : {}));
// A category split into training groups shows (and prints) one group at a time. 0 is an entry too.
const groupParam = computed(() => (props.groupId === null ? {} : { group_id: props.groupId }));
const groupName = (g) => g.name ?? t('att.group_whole');
const shownGroup = computed(() => props.groups.find((g) => g.id === props.groupId) ?? null);
const sheetHref = computed(() => route('attendance.sheets.month', { category_id: props.category.id, month: props.month, ...branchParam.value, ...groupParam.value }));
const filledSheetHref = computed(() => route('attendance.sheets.month', { category_id: props.category.id, month: props.month, filled: 1, ...branchParam.value, ...groupParam.value }));
// Any period of this branch, category and group, from a small dialog (defaults to the grid's month).
const showPeriod = ref(false);
const period = reactive({ from: '', to: '' });
const periodOrdered = computed(() => !!period.from && !!period.to && period.from <= period.to);
const periodLong = computed(() => periodOrdered.value && periodTooLong(period.from, period.to));
const periodValid = computed(() => periodOrdered.value && !periodLong.value);
const periodSheetHref = computed(() => (periodValid.value
    ? route('attendance.sheets.period', { from: period.from, to: period.to, category_id: props.category.id, ...branchParam.value, ...groupParam.value })
    : null));
function openPeriod() {
    const [y, m] = props.month.split('-').map(Number);
    period.from = `${props.month}-01`;
    period.to = `${props.month}-${String(new Date(y, m, 0).getDate()).padStart(2, '0')}`;
    showPeriod.value = true;
}
// Every printout of the grid behind one print menu (owner 2026-12-19).
const printItems = computed(() => [
    { key: 'blank', icon: 'print', label: t('print_menu.blank_sheet'), hint: t('att.sheet.print_hint'), href: sheetHref.value, target: '_blank' },
    { key: 'filled', icon: 'clipboard', label: t('print_menu.filled_sheet'), hint: t('print_menu.filled_hint'), href: filledSheetHref.value, target: '_blank' },
    { key: 'period', icon: 'calendar', label: `${t('print_menu.period_sheet')}…`, hint: t('att.sheet.print_period_hint'), onClick: openPeriod },
]);
const dateInput = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100';
// A full visit: the page is rebuilt for the other group's sessions, so typed codes would be lost.
function switchGroup(id) {
    if (id === props.groupId) return;
    if (dirty.size && !window.confirm(t('att.grid_unsaved_confirm'))) return;
    router.get(route('attendance.grid', { category_id: props.category.id, month: props.month, ...branchParam.value, group_id: id }));
}

// The legend comes from the configured codes: late / left early show a sample with minutes.
const legendCode = (s) => code(s) + (takesMinutes(s) ? '15' : '');

function onInput(pid, sid, event) {
    values[pid][sid] = event.target.value.toUpperCase();
    dirty.add(sid);
}
// Only att.* codes are translation keys; anything else (e.g. a plain message) shows as is.
const tr = (e) => (typeof e === 'string' && e.startsWith('att.') ? t(e) : e);
function cellError(pid, sid) {
    const i = sent.value.indexOf(sid);
    const e = i === -1 ? null : page.props.errors?.[`columns.${i}.codes.${pid}`];
    return tr(e);
}
function columnError(sid) {
    const i = sent.value.indexOf(sid);
    const e = i === -1 ? null : page.props.errors?.[`columns.${i}`];
    return tr(e);
}
const columnMessages = computed(() => {
    const errors = page.props.errors ?? {};

    return Object.keys(errors)
        .filter((key) => /^columns\.\d+$/.test(key) || key === 'session' || key === 'marks')
        .map((key) => tr(errors[key]));
});
// A wash of the configured colour of the status the code stands for; present stays plain.
function cellStyle(value) {
    const status = statusOf(value);
    return status && status !== 'present' ? tint(status) : null;
}

// Spreadsheet-style navigation: arrows / Enter move between cells (mirrored in RTL).
function onKey(event, r, c) {
    const rtl = document.documentElement.dir === 'rtl';
    const moves = { ArrowUp: [-1, 0], ArrowDown: [1, 0], Enter: [1, 0], ArrowLeft: [0, rtl ? 1 : -1], ArrowRight: [0, rtl ? -1 : 1] };
    const move = moves[event.key];
    if (!move) return;
    event.preventDefault();
    let [nr, nc] = [r + move[0], c + move[1]];
    while (nr >= 0 && nr < props.rows.length && nc >= 0 && nc < props.sessions.length) {
        const el = document.querySelector(`[data-cell="${nr}-${nc}"]`);
        if (el) return el.focus();
        [nr, nc] = [nr + move[0], nc + move[1]];
    }
}

function save() {
    const columns = props.sessions
        .filter((s) => dirty.has(s.id))
        .map((s) => ({ session_id: s.id, codes: Object.fromEntries(props.rows.filter((r) => inRoster(r.id, s.id)).map((r) => [r.id, values[r.id][s.id] ?? ''])) }))
        .filter((c) => Object.keys(c.codes).length);
    if (!columns.length) return;
    sent.value = columns.map((c) => c.session_id);
    router.post(route('attendance.grid.save'), { columns, ...branchParam.value }, { preserveScroll: true, preserveState: 'errors', onSuccess: () => dirty.clear() });
}
</script>

<template>
    <Head :title="t('att.grid')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <Link :href="route('attendance.index', { category_id: category.id, month, ...branchParam })" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 rtl:rotate-180 dark:hover:text-slate-300"><Icon name="back" /></Link>
                    <h1 class="text-lg font-bold capitalize text-slate-900 dark:text-slate-100">{{ t('att.grid') }}<template v-if="branch"> · {{ branch.name }}</template> · {{ category.name }}<template v-if="shownGroup"> · {{ groupName(shownGroup) }}</template> · {{ monthLabel }}</h1>
                </div>
                <div class="flex flex-wrap items-center gap-2 print:hidden">
                    <MenuButton data-help="grid-print" icon="print" :label="t('print')" :items="printItems" />
                    <button v-if="editable" data-help="grid-save" :disabled="!dirty.size" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50" @click="save">{{ t('att.save') }}</button>
                </div>
            </div>
        </template>

        <div v-if="groups.length" class="mb-3 print:hidden">
            <div data-help="grid-groups" role="tablist" :aria-label="t('att.group')" class="inline-flex flex-wrap rounded-lg bg-slate-100 p-0.5 dark:bg-slate-800">
                <button
                    v-for="g in groups"
                    :key="g.id"
                    type="button"
                    role="tab"
                    :aria-selected="groupId === g.id"
                    class="rounded-md px-3 py-1 text-sm font-semibold"
                    :class="groupId === g.id ? 'bg-white text-slate-900 shadow-sm dark:bg-slate-900 dark:text-slate-100' : 'text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-300'"
                    @click="switchGroup(g.id)"
                >{{ groupName(g) }}</button>
            </div>
        </div>
        <div data-help="grid-legend" class="mb-2 flex flex-wrap gap-2 text-xs">
            <span v-for="s in activeStatuses" :key="s" class="inline-flex items-center gap-1 rounded-full px-2 py-0.5" :style="chipStyle(s)">
                <b class="font-mono" dir="ltr">{{ legendCode(s) }}</b>{{ label(s) }}
            </span>
        </div>
        <p data-help="grid-help" class="mb-3 text-xs text-slate-500 dark:text-slate-400">{{ t('att.grid_help_codes', { late: code('late') }) }}</p>
        <InputError :message="tr(page.props.errors?.columns)" />
        <InputError v-for="(msg, idx) in columnMessages" :key="idx" :message="msg" />

        <p v-if="!sessions.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('att.no_sessions') }}</p>
        <div v-else class="overflow-x-auto rounded-xl bg-white ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
            <table class="text-sm">
                <thead>
                    <tr class="bg-slate-50 dark:bg-slate-800/50">
                        <th class="sticky start-0 z-10 bg-slate-50 p-2 text-start dark:bg-slate-800">{{ t('att.player') }}</th>
                        <th v-for="(s, c) in sessions" :key="s.id" :data-help="c === 0 ? 'grid-column-first' : null" class="min-w-[3.5rem] p-1 text-center text-xs font-semibold" :class="columnError(s.id) ? 'text-rose-600 dark:text-rose-400' : dirty.has(s.id) ? 'text-primary-600 dark:text-primary-300' : 'text-slate-500 dark:text-slate-400'" :title="columnError(s.id) ?? ''">
                            <Link :href="route('attendance.sessions.show', s.id)" class="hover:underline">{{ dayLabel(s) }}</Link>
                            <div class="font-normal" :class="s.state === 'held' ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400'">{{ s.state === 'held' ? '✓' : '·' }}</div>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, r) in rows" :key="row.id" class="border-t border-slate-100 dark:border-slate-800">
                        <td class="sticky start-0 z-10 whitespace-nowrap bg-white p-2 font-medium dark:bg-slate-900">{{ row.name }}</td>
                        <td v-for="(s, c) in sessions" :key="s.id" class="p-0.5 text-center">
                            <template v-if="inRoster(row.id, s.id)">
                                <input
                                    :data-cell="`${r}-${c}`"
                                    :data-help="firstCell === `${r}-${c}` ? 'grid-cell-first' : null"
                                    :value="values[row.id][s.id]"
                                    :disabled="!editable"
                                    maxlength="12"
                                    dir="ltr"
                                    class="w-14 rounded border-slate-200 p-1 text-center font-mono text-xs uppercase dark:border-slate-700 dark:bg-slate-900"
                                    :class="cellError(row.id, s.id) ? 'border-rose-500 ring-1 ring-rose-500' : ''"
                                    :style="cellStyle(values[row.id][s.id])"
                                    :title="cellError(row.id, s.id) ?? ''"
                                    @input="onInput(row.id, s.id, $event)"
                                    @keydown="onKey($event, r, c)"
                                />
                            </template>
                            <span v-else class="text-slate-300">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Modal :show="showPeriod" max-width="md" @close="showPeriod = false">
            <div class="space-y-3 p-5">
                <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ t('att.sheet.print_period') }}</h2>
                <p class="text-sm text-slate-500 dark:text-slate-400">{{ t('att.sheet.print_period_hint') }}</p>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('activity.from') }}<input v-model="period.from" type="date" :class="dateInput" /></label>
                    <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('activity.to') }}<input v-model="period.to" type="date" :class="dateInput" /></label>
                </div>
                <InputError :message="period.from && period.to && !periodOrdered ? t('att.sheet.period_order') : (periodLong ? t('att.sheet.period_too_long') : '')" />
                <div class="flex justify-end gap-2">
                    <button type="button" class="rounded-lg px-3 py-2 text-sm text-slate-500 ring-1 ring-slate-200 dark:text-slate-400 dark:ring-slate-700" @click="showPeriod = false">{{ t('att.close') }}</button>
                    <a
                        :href="periodSheetHref ?? undefined"
                        target="_blank"
                        :aria-disabled="!periodValid"
                        :class="['rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700', periodValid ? '' : 'pointer-events-none opacity-50']"
                        @click="showPeriod = false"
                    >{{ t('print') }}</a>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
