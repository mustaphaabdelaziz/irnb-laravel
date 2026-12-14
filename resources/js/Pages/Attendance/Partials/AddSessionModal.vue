<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Modal from '@/Components/Modal.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { categoriesForBranch } from '@/lib/categoryPicker';
import { groupsFor } from '@/lib/groupPicker';

const props = defineProps({
    show: { type: Boolean, default: false },
    kind: { type: String, default: 'extra' }, // extra | preseason
    categories: { type: Array, default: () => [] },
    categoryId: { type: Number, default: null }, // pre-selected primary category
    branches: { type: Array, default: () => [] },
    branchId: { type: Number, default: null }, // pre-selected (the calendar's switch)
    groups: { type: Array, default: () => [] }, // every training group: [{ id, branch_id, category_id, name }]
    date: { type: String, required: true }, // 'Y-m-d'
    playerStatuses: { type: Array, default: () => [] }, // [{ id, name }]
    rosterStatusIds: { type: Array, default: () => [] }, // the settings' default roster set
    coachOptions: { type: Array, default: () => [] }, // [{ value, label, description }]
});
const emit = defineEmits(['close']);
const { t } = useI18n();

const form = useForm({ branch_id: null, category_id: null, group_id: null, category_ids: [], kind: 'extra', date: '', start_time: '18:00', end_time: '19:30', title: '', roster_status_ids: [], coaches: [] });
const offered = computed(() => categoriesForBranch(props.categories, form.branch_id));
// The training groups of the chosen branch + category; none = the field is not shown.
const groupOptions = computed(() => groupsFor(props.groups, form.branch_id, form.category_id));
// A group belongs to one branch + category: another choice drops it.
watch(() => [form.branch_id, form.category_id], () => {
    if (!groupOptions.value.some((g) => g.id === form.group_id)) form.group_id = null;
});

watch(() => props.show, (open) => {
    if (!open) return;
    form.reset();
    form.clearErrors();
    const branchId = props.branchId ?? props.branches[0]?.id ?? null;
    const own = categoriesForBranch(props.categories, branchId);
    Object.assign(form, {
        branch_id: branchId,
        category_id: own.some((c) => c.id === props.categoryId) ? props.categoryId : (own[0]?.id ?? null),
        category_ids: [],
        kind: props.kind,
        date: props.date,
        roster_status_ids: [...props.rosterStatusIds],
    });
});

// A different branch offers different categories: keep the choice only if it still fits.
watch(() => form.branch_id, () => {
    if (!offered.value.some((c) => c.id === form.category_id)) form.category_id = offered.value[0]?.id ?? null;
    form.category_ids = form.category_ids.filter((id) => offered.value.some((c) => c.id === id));
});

// Only a pre-season session can be shared; the primary category is always part of it.
const others = computed(() => offered.value.filter((c) => c.id !== form.category_id));

// ---- Coaches of the new session ----
const coachPick = ref('');
const coachLabel = (id) => props.coachOptions.find((o) => o.value === id)?.label ?? '';
const coachChoices = computed(() => props.coachOptions.filter((o) => !form.coaches.some((c) => c.coach_id === o.value)));
function addCoach(id) {
    if (id && !form.coaches.some((c) => c.coach_id === id)) form.coaches.push({ coach_id: id, role: form.coaches.length ? 'assistant' : 'head' });
    nextTick(() => { coachPick.value = ''; });
}

function submit() {
    form
        .transform((d) => ({
            ...d,
            category_ids: d.kind === 'preseason' ? [d.category_id, ...d.category_ids.filter((id) => id !== d.category_id)] : [],
            title: d.title || null,
            coaches: d.coaches.map(({ coach_id, role }) => ({ coach_id, role })),
            // A pre-season session never has a group.
            group_id: d.kind === 'preseason' ? null : d.group_id,
            // No player status defined at all: left out, the roster takes the default.
            roster_status_ids: props.playerStatuses.length ? d.roster_status_ids : undefined,
        }))
        .post(route('attendance.sessions.store'), { onSuccess: () => emit('close') });
}

const tr = (e) => (typeof e === 'string' && e.startsWith('att.') ? t(e) : e);
const otherErrors = computed(() => Object.fromEntries(Object.entries(form.errors).filter(([k]) => k !== 'category_id')));
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
</script>

<template>
    <Modal :show="show" max-width="md" @close="emit('close')">
        <form class="space-y-3 p-5" @submit.prevent="submit">
            <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ form.kind === 'preseason' ? t('att.add_preseason') : t('att.add_extra') }}</h2>
            <div data-help="add-kind" class="inline-flex rounded-lg p-0.5 ring-1 ring-slate-200 dark:ring-slate-700" role="radiogroup" :aria-label="t('att.col.kind')">
                <button v-for="k in ['extra', 'preseason']" :key="k" type="button" role="radio" :aria-checked="form.kind === k" class="rounded-md px-3 py-1 text-sm font-semibold" :class="form.kind === k ? (k === 'preseason' ? 'bg-amber-500 text-white' : 'bg-primary-600 text-white') : 'text-slate-500 hover:text-slate-700 dark:hover:text-slate-300 dark:text-slate-400'" @click="form.kind = k">{{ t(`att.kind.${k}`) }}</button>
            </div>
            <label v-if="branches.length" class="block text-sm">{{ t('branch') }}
                <select v-model="form.branch_id" :class="[input, 'mt-1 block w-full']">
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
            </label>
            <label data-help="add-category" class="block text-sm">{{ t('att.category') }}
                <select v-model="form.category_id" :class="[input, 'mt-1 block w-full']">
                    <option v-for="c in offered" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <InputError :message="form.errors.category_id" class="mt-1" />
            </label>
            <label v-if="form.kind !== 'preseason' && groupOptions.length" data-help="add-group" class="block text-sm">{{ t('att.group') }}
                <select v-model="form.group_id" :class="[input, 'mt-1 block w-full']">
                    <option :value="null">{{ t('att.group_whole') }}</option>
                    <option v-for="g in groupOptions" :key="g.id" :value="g.id">{{ g.name }}</option>
                </select>
            </label>
            <fieldset v-if="form.kind === 'preseason' && others.length" data-help="add-other-categories" class="text-sm">
                <legend class="mb-1">{{ t('att.other_categories') }}</legend>
                <div class="flex flex-wrap gap-x-4 gap-y-1">
                    <label v-for="c in others" :key="c.id" class="inline-flex items-center gap-1.5">
                        <input v-model="form.category_ids" type="checkbox" :value="c.id" class="rounded border-slate-300 text-primary-600 dark:border-slate-700 dark:bg-slate-900" />
                        {{ c.name }}
                    </label>
                </div>
            </fieldset>
            <label data-help="add-date" class="block text-sm">{{ t('att.date') }}<input v-model="form.date" type="date" :class="[input, 'mt-1 block w-full']" /></label>
            <div data-help="add-times" class="flex gap-2">
                <label class="flex-1 text-sm">{{ t('att.start') }}<input v-model="form.start_time" type="time" :class="[input, 'mt-1 block w-full']" /></label>
                <label class="flex-1 text-sm">{{ t('att.end') }}<input v-model="form.end_time" type="time" :class="[input, 'mt-1 block w-full']" /></label>
            </div>
            <fieldset v-if="playerStatuses.length" class="text-sm">
                <legend class="mb-1">{{ t('att.roster_statuses') }}</legend>
                <div class="flex flex-wrap gap-x-4 gap-y-1">
                    <label v-for="s in playerStatuses" :key="s.id" class="inline-flex items-center gap-1.5">
                        <input v-model="form.roster_status_ids" type="checkbox" :value="s.id" class="rounded border-slate-300 text-primary-600 dark:border-slate-700 dark:bg-slate-900" />
                        {{ s.name }}
                    </label>
                </div>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('att.roster_statuses_help') }}</p>
            </fieldset>
            <label data-help="add-title" class="block text-sm">{{ t('att.title_goal') }}<input v-model="form.title" type="text" maxlength="150" :placeholder="t('att.title_placeholder')" :class="[input, 'mt-1 block w-full']" /></label>
            <div class="space-y-2 text-sm">
                <div>{{ t('att.coaches') }}</div>
                <div v-for="(c, i) in form.coaches" :key="c.coach_id" class="flex items-center gap-2">
                    <span class="flex-1 font-medium text-slate-800 dark:text-slate-200">{{ coachLabel(c.coach_id) }}</span>
                    <select v-model="c.role" :aria-label="t('att.coaches')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900">
                        <option v-for="r in ['head', 'assistant']" :key="r" :value="r">{{ t(`comp.coach_${r}`) }}</option>
                    </select>
                    <button type="button" class="text-xs text-rose-600 hover:underline dark:text-rose-400" @click="form.coaches.splice(i, 1)">{{ t('att.delete') }}</button>
                </div>
                <SearchableSelect v-model="coachPick" :options="coachChoices" :placeholder="t('att.add_coach')" @update:model-value="addCoach" />
            </div>
            <InputError v-for="(e, k) in otherErrors" :key="k" :message="tr(e)" />
            <div class="flex justify-end gap-2">
                <button type="button" class="rounded-lg px-3 py-2 text-sm text-slate-500 ring-1 ring-slate-200 dark:ring-slate-700 dark:text-slate-400" @click="emit('close')">{{ t('att.close') }}</button>
                <button type="submit" data-help="add-save" :disabled="form.processing || (playerStatuses.length > 0 && !form.roster_status_ids.length)" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('att.save') }}</button>
            </div>
        </form>
    </Modal>
</template>
