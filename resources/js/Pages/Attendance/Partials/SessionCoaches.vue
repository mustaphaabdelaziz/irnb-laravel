<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';

const props = defineProps({
    sessionId: { type: Number, required: true },
    lines: { type: Array, default: () => [] }, // [{ coach_id, name, role, presence, replaces_coach_id, is_paid, rate? }]
    coachOptions: { type: Array, default: () => [] }, // [{ value, label, description, is_paid }]
    legacyCoach: { type: String, default: null },
    editable: { type: Boolean, default: false },
    future: { type: Boolean, default: false },
    canSeeMoney: { type: Boolean, default: false },
    canEditMoney: { type: Boolean, default: false },
});
const { t } = useI18n();
const page = usePage();
const tr = (e) => (typeof e === 'string' && e.startsWith('att.') ? t(e) : e);
const error = computed(() => (page.props.errors?.lines === 'att.error.coach_paid_confirm' ? null : page.props.errors?.lines));
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';

const clone = (list) => list.map((l) => ({ ...l, rate: l.rate ?? '' }));
const rows = ref(clone(props.lines));
const key = (list) => JSON.stringify(list.map((l) => [l.coach_id, l.role, l.presence ?? null, l.replaces_coach_id ?? null, l.rate === '' || l.rate == null ? null : Number(l.rate)]));
const serverKey = computed(() => key(clone(props.lines)));
// Only a real change of the saved lines resets the rows: a reload that brings the same
// lines (a marks validation error, the Edit dialog) keeps the coach answers not yet saved.
watch(serverKey, () => (rows.value = clone(props.lines)));
const unsaved = computed(() => key(rows.value) !== serverKey.value);

const option = (id) => props.coachOptions.find((o) => o.value === id);
const nameOf = (id) => rows.value.find((r) => r.coach_id === id)?.name ?? '';
const free = computed(() => props.coachOptions.filter((o) => !rows.value.some((r) => r.coach_id === o.value)));
const isReplaced = (row) => rows.value.some((r) => r.replaces_coach_id === row.coach_id);
const dropReplacement = (row) => (rows.value = rows.value.filter((r) => r.replaces_coach_id !== row.coach_id));

const addPick = ref('');
function add(id) {
    const o = option(id);
    if (o) rows.value.push({ coach_id: o.value, name: o.label, role: rows.value.length ? 'assistant' : 'head', presence: null, replaces_coach_id: null, is_paid: o.is_paid, rate: '' });
    nextTick(() => (addPick.value = ''));
}
function remove(row) {
    dropReplacement(row);
    rows.value = rows.value.filter((r) => r !== row);
}
function setPresence(row, presence) {
    row.presence = row.presence === presence ? null : presence;
    if (row.presence !== 'absent') dropReplacement(row);
    if (row.presence !== 'present') row.rate = '';
}

// "Replaced by": the line becomes absent and the chosen coach is added, present, standing in for it.
const replacing = ref(null);
const replacePick = ref('');
function replace(id) {
    const o = option(id);
    const target = rows.value.find((r) => r.coach_id === replacing.value);
    if (o && target) {
        target.presence = 'absent';
        target.rate = '';
        dropReplacement(target);
        rows.value.push({ coach_id: o.value, name: o.label, role: target.role, presence: 'present', replaces_coach_id: target.coach_id, is_paid: o.is_paid, rate: '' });
    }
    replacing.value = null;
    nextTick(() => (replacePick.value = ''));
}

const saving = ref(false);
const confirmOpen = ref(false);
let waiting = null; // { resolve, reject } while the paid-item question is open
function put(confirm) {
    return new Promise((resolve, reject) => {
        let saved = false;
        let ask = false;
        router.put(route('attendance.sessions.coaches', props.sessionId), {
            lines: rows.value.map((r) => ({
                coach_id: r.coach_id, role: r.role, presence: r.presence, replaces_coach_id: r.replaces_coach_id,
                ...(props.canEditMoney && r.rate !== '' ? { rate: r.rate } : {}),
            })),
            ...(confirm ? { confirm_paid: true } : {}),
        }, {
            preserveScroll: true,
            onStart: () => (saving.value = true),
            onSuccess: () => (saved = true),
            onError: (errors) => (ask = errors.lines === 'att.error.coach_paid_confirm'),
            onFinish: () => {
                saving.value = false;
                if (saved) resolve();
                else reject(ask ? 'ask' : new Error('coaches not saved'));
            },
        });
    });
}
// Resolves once saved; rejects on a validation error (shown in this block), a refused question, or any other failure.
function save() {
    return put(false).catch((e) => {
        if (e !== 'ask') throw e;
        return new Promise((resolve, reject) => {
            waiting = { resolve, reject };
            confirmOpen.value = true;
        });
    });
}
function confirmPaid() {
    if (!waiting) return;
    confirmOpen.value = false;
    const w = waiting;
    waiting = null;
    put(true).then(w.resolve, w.reject);
}
function cancelPaid() {
    confirmOpen.value = false;
    waiting?.reject(new Error('cancelled'));
    waiting = null;
}
const saveBlock = () => save().catch(() => {});
// The page's main Save saves unsaved coach answers first.
defineExpose({ unsaved, save });

const chip = (on, tone) => (on
    ? (tone === 'present' ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white')
    : 'bg-slate-100 text-slate-500 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-slate-700');
</script>

<template>
    <div data-help="att-coach" class="space-y-2">
        <div class="flex items-center justify-between gap-2">
            <span class="text-sm font-semibold text-slate-800 dark:text-slate-200">{{ t('att.coaches') }}</span>
            <span v-if="unsaved" class="text-xs text-amber-700 dark:text-amber-300">{{ t('coach.unsaved') }}</span>
        </div>
        <p v-if="!rows.length && legacyCoach" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.legacy_name', { name: legacyCoach }) }}</p>
        <p v-if="future && editable" class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.future_hint') }}</p>
        <ul class="space-y-2">
            <li v-for="row in rows" :key="row.coach_id" class="rounded-lg p-2 ring-1 ring-slate-200 dark:ring-slate-700">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-slate-900 dark:text-slate-100">{{ row.name }}</span>
                    <IconButton v-if="editable" icon="close" :label="t('att.delete')" variant="danger" plain size="sm" @click="remove(row)" />
                </div>
                <p v-if="row.replaces_coach_id" class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.replaces', { name: nameOf(row.replaces_coach_id) }) }}</p>
                <div class="mt-1 flex flex-wrap items-center gap-1">
                    <select v-model="row.role" :disabled="!editable" :aria-label="t('att.coaches')" :class="[input, 'py-1']">
                        <option v-for="r in ['head', 'assistant']" :key="r" :value="r">{{ t(`comp.coach_${r}`) }}</option>
                    </select>
                    <template v-if="!row.replaces_coach_id">
                        <button type="button" :disabled="!editable || future" class="rounded-md px-2 py-1 text-xs font-semibold disabled:opacity-50" :class="chip(row.presence === 'present', 'present')" @click="setPresence(row, 'present')">{{ t('coach.presence.present') }}</button>
                        <button type="button" :disabled="!editable || future" class="rounded-md px-2 py-1 text-xs font-semibold disabled:opacity-50" :class="chip(row.presence === 'absent', 'absent')" @click="setPresence(row, 'absent')">{{ t('coach.presence.absent') }}</button>
                        <button v-if="editable && !future && !isReplaced(row)" type="button" class="rounded-md px-2 py-1 text-xs text-primary-700 hover:underline dark:text-primary-300" @click="replacing = row.coach_id">{{ t('coach.replaced_by') }}</button>
                    </template>
                    <input v-if="canSeeMoney && row.is_paid && row.presence === 'present'" v-model="row.rate" type="number" min="0" step="0.01" :disabled="!editable || !canEditMoney" :placeholder="t('coach.rate_per_session')" :aria-label="t('coach.rate_per_session')" :class="[input, 'w-28 py-1']" />
                </div>
                <SearchableSelect v-if="replacing === row.coach_id" v-model="replacePick" :options="free" :placeholder="t('coach.replaced_by')" class="mt-2" @update:model-value="replace" />
            </li>
        </ul>
        <SearchableSelect v-if="editable" v-model="addPick" :options="free" :placeholder="t('att.add_coach')" @update:model-value="add" />
        <InputError :message="tr(error)" />
        <button v-if="editable" type="button" :disabled="saving || !unsaved" class="w-full rounded-lg px-4 py-2 text-sm font-semibold text-primary-700 ring-1 ring-primary-200 hover:bg-primary-50 disabled:opacity-50 dark:text-primary-300 dark:ring-primary-500/30 dark:hover:bg-slate-800" @click="saveBlock">{{ t('coach.save_presence') }}</button>
        <ConfirmModal :show="confirmOpen" :message="t('att.error.coach_paid_confirm')" :confirm-label="t('coach.paid_confirm.save')" @confirm="confirmPaid" @cancel="cancelPaid" />
    </div>
</template>
