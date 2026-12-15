<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import Modal from '@/Components/Modal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { computed, ref } from 'vue';
import { matchesWords, searchWords } from '@/lib/nameKey';
import { localToday } from '@/lib/localDate';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t, locale } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({
    coaches: Array,
    // { players: ?[{ value, label, description }], boardMembers: [...], users: [...] }
    options: Object,
    branches: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
    canEditMoney: Boolean,
});

// ---- Monthly presence sheet ----
const sheetMonth = ref(localToday().slice(0, 7));
const sheetBranch = ref('');
const sheetHref = computed(() => route('coaches.presence-sheet', { month: sheetMonth.value, ...(sheetBranch.value ? { branch_id: sheetBranch.value } : {}) }));

const KINDS = ['external', 'player', 'board_member', 'user'];
const blank = () => ({
    kind: 'external', name: '', phone: '', player_id: '', board_member_id: '', user_id: '',
    branch_ids: [], notes: '', is_active: true, is_paid: false, default_rate: '', withholding_rate: '', bank_name: '', rib: '',
});

const query = ref('');
const pay = ref('all'); // all | paid | volunteer
const branchFilter = ref(''); // '' = every branch
// Branch column, filter and form field only matter when the club has more than one branch.
const multiBranch = computed(() => props.branches.length > 1);
const listSep = computed(() => (locale.value === 'ar' ? '، ' : ', '));
const showInactive = ref(false);
const editing = ref(null); // null = closed, 0 = new, id = existing
const deleteId = ref(null);
const form = useForm(blank());

const kinds = computed(() => KINDS.filter((k) => k !== 'player' || props.options.players !== null));

const shown = computed(() => {
    const words = searchWords(query.value);
    return props.coaches.filter((c) => (showInactive.value || c.is_active)
        // Paid / volunteer is money: filtered only with Finance → view (no is_paid without it).
        && (!props.canSeeMoney || pay.value === 'all' || (pay.value === 'paid') === c.is_paid)
        && (branchFilter.value === '' || c.branch_ids.includes(Number(branchFilter.value)))
        && matchesWords(words, c.name, c.phone, ...c.teams, ...c.branch_names));
});

function open(coach = null) {
    form.clearErrors();
    const values = blank();
    if (coach) {
        Object.keys(values).forEach((key) => {
            if (coach[key] !== undefined && coach[key] !== null) values[key] = ['default_rate', 'withholding_rate'].includes(key) ? String(coach[key]) : coach[key];
        });
        values.branch_ids = [...(coach.branch_ids ?? [])];
    }
    Object.assign(form, values);
    editing.value = coach ? coach.id : 0;
}

function save() {
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
    form.transform(({ branch_ids: branchIds, ...data }) => ({
        ...data,
        player_id: data.player_id || null,
        board_member_id: data.board_member_id || null,
        user_id: data.user_id || null,
        // Hidden field (one-branch club): send nothing, so the saved branch stays.
        ...(multiBranch.value ? { branch_ids: branchIds } : {}),
    }));
    if (editing.value) form.put(route('coaches.update', editing.value), options);
    else form.post(route('coaches.store'), options);
}

function destroy() {
    router.delete(route('coaches.destroy', deleteId.value), { preserveScroll: true, onFinish: () => { deleteId.value = null; } });
}

const money = (value) => (value === null || value === undefined || value === '' ? '—' : Number(value).toLocaleString());
</script>

<template>
    <Head :title="t('coaches')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('coaches') }}</h1>
                <div class="flex flex-wrap items-center gap-2">
                    <Link v-if="can('coaches', 'add')" :href="route('coaches.legacy-names.index')" class="rounded-lg px-3 py-2 text-sm text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800">{{ t('coach.legacy.open') }}</Link>
                    <PrimaryButton v-if="can('coaches', 'add')" data-help="coach-add" @click="open()">{{ t('coach.add') }}</PrimaryButton>
                </div>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <TextInput :model-value="query" @input="query = $event.target.value" class="w-full sm:w-72" :placeholder="t('coach.filter_placeholder')" />
                <select v-if="canSeeMoney" v-model="pay" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    <option value="all">{{ t('all') }}</option>
                    <option value="paid">{{ t('coach.paid') }}</option>
                    <option value="volunteer">{{ t('coach.volunteer') }}</option>
                </select>
                <select v-if="multiBranch" v-model="branchFilter" :aria-label="t('branches')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                    <option value="">{{ t('all_branches') }}</option>
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
                <label class="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                    <input v-model="showInactive" type="checkbox" class="rounded" /> {{ t('coach.show_inactive') }}
                </label>
                <div class="ms-auto flex flex-wrap items-center gap-2">
                    <input v-model="sheetMonth" type="month" :aria-label="t('coach.sheet.month')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800" />
                    <select v-if="branches.length" v-model="sheetBranch" :aria-label="t('branch')" class="rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                        <option value="">{{ t('coach.sheet.all_branches') }}</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                    <IconButton :href="sheetHref" external target="_blank" icon="print" :label="t('coach.sheet.open')" />
                </div>
            </div>

            <!-- Phones: one card per coach (PhoneCardList), same pattern as the players list -->
            <PhoneCardList v-if="isPhone" :items="shown" :href="(c) => route('coaches.show', c.id)">
                <template #title="{ item: c }">
                    <span :class="{ 'opacity-60': !c.is_active }">{{ c.name }}</span>
                    <span v-if="c.link_lost" class="ms-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs font-normal text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">{{ t('coach.link_lost') }}</span>
                </template>
                <template #meta="{ item: c }">
                    <span>{{ t('coach.kind.' + c.kind) }}</span>
                    <span v-if="!c.is_active" class="rounded bg-slate-100 px-1.5 py-0.5 font-medium text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.inactive') }}</span>
                    <span v-if="canSeeMoney" :class="c.is_paid ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'" class="rounded px-1.5 py-0.5 font-medium">
                        {{ c.is_paid ? t('coach.paid') : t('coach.volunteer') }}
                    </span>
                    <bdi v-if="c.phone" dir="ltr">{{ c.phone }}</bdi>
                    <span v-if="multiBranch && c.branch_names.length">{{ c.branch_names.join(listSep) }}</span>
                    <span v-if="c.teams.length">{{ c.teams.join(listSep) }}</span>
                </template>
                <template v-if="canSeeMoney" #aside="{ item: c }">
                    <span :title="t('coach.field.default_rate')">{{ c.is_paid ? money(c.default_rate) : '' }}</span>
                </template>
                <template #actions="{ item: c }">
                    <IconButton v-if="can('coaches', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="open(c)" />
                    <IconButton v-if="can('coaches', 'delete') && !c.in_use" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = c.id" />
                </template>
            </PhoneCardList>
            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                            <th class="px-4 py-3 text-start">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.kind') }}</th>
                            <th v-if="multiBranch" class="px-4 py-3 text-start">{{ t('branches') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('phone') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.teams') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-start">{{ t('coach.pay') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('coach.field.default_rate') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="c in shown" :key="c.id" :class="{ 'opacity-60': !c.is_active }">
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">
                                <Link :href="route('coaches.show', c.id)" class="hover:underline">{{ c.name }}</Link>
                                <span v-if="c.link_lost" class="ms-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">{{ t('coach.link_lost') }}</span>
                            </td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ t('coach.kind.' + c.kind) }}</td>
                            <td v-if="multiBranch" class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ c.branch_names.join(listSep) || '—' }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300"><bdi dir="ltr">{{ c.phone }}</bdi></td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ c.teams.join(listSep) || '—' }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3">
                                <span :class="c.is_paid ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'" class="rounded px-1.5 py-0.5 text-xs font-medium">
                                    {{ c.is_paid ? t('coach.paid') : t('coach.volunteer') }}
                                </span>
                            </td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ c.is_paid ? money(c.default_rate) : '—' }}</td>
                            <td class="px-4 py-3 text-end">
                                <div class="flex justify-end gap-2">
                                    <IconButton v-if="can('coaches', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="open(c)" />
                                    <IconButton v-if="can('coaches', 'delete') && !c.in_use" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="deleteId = c.id" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!shown.length">
                            <td :colspan="5 + (canSeeMoney ? 2 : 0) + (multiBranch ? 1 : 0)" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="2xl" @close="editing = null">
            <form class="space-y-4 p-6" @submit.prevent="save">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editing ? t('coach.edit') : t('coach.add') }}</h2>

                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.kind') }}</label>
                    <div class="mt-1 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <label v-for="k in kinds" :key="k" class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm dark:border-slate-700" :class="form.kind === k ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/15' : 'border-slate-300'">
                            <input v-model="form.kind" type="radio" :value="k" class="text-primary-600" /> {{ t('coach.kind.' + k) }}
                        </label>
                    </div>
                    <InputError :message="form.errors.kind" class="mt-1" />
                </div>

                <div v-if="form.kind === 'external'">
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.name') }}</label>
                    <TextInput v-model="form.name" class="mt-1 w-full" required />
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>
                <div v-else>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.person') }}</label>
                    <SearchableSelect v-if="form.kind === 'player'" v-model="form.player_id" :options="options.players ?? []" class="mt-1" />
                    <SearchableSelect v-if="form.kind === 'board_member'" v-model="form.board_member_id" :options="options.boardMembers" class="mt-1" />
                    <SearchableSelect v-if="form.kind === 'user'" v-model="form.user_id" :options="options.users" class="mt-1" />
                    <InputError :message="form.errors.player_id || form.errors.board_member_id || (form.kind === 'user' ? form.errors.user_id : '')" class="mt-1" />
                </div>

                <div v-if="multiBranch">
                    <span class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('branches') }}</span>
                    <div class="mt-1 grid grid-cols-2 gap-2 sm:grid-cols-3">
                        <label v-for="b in branches" :key="b.id" class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm dark:border-slate-700" :class="form.branch_ids.includes(b.id) ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/15' : 'border-slate-300'">
                            <input v-model="form.branch_ids" type="checkbox" :value="b.id" class="rounded text-primary-600" /> {{ b.name }}
                        </label>
                    </div>
                    <InputError :message="form.errors.branch_ids || Object.entries(form.errors).find(([k]) => k.startsWith('branch_ids.'))?.[1]" class="mt-1" />
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('phone') }}</label>
                        <TextInput v-model="form.phone" class="mt-1 w-full" dir="ltr" />
                        <InputError :message="form.errors.phone" class="mt-1" />
                    </div>
                    <div v-if="form.kind !== 'user'">
                        <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.login') }}</label>
                        <SearchableSelect v-model="form.user_id" :options="options.users" class="mt-1" />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('coach.field.login_hint') }}</p>
                        <InputError :message="form.errors.user_id" class="mt-1" />
                    </div>
                </div>

                <fieldset v-if="canEditMoney" class="space-y-3 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700 dark:text-slate-200">
                        <input v-model="form.is_paid" type="checkbox" class="rounded" /> {{ t('coach.field.is_paid') }}
                    </label>
                    <div v-if="form.is_paid" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div v-for="f in ['default_rate', 'withholding_rate', 'bank_name', 'rib']" :key="f">
                            <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('coach.field.' + f) }}</label>
                            <TextInput v-model="form[f]" class="mt-1 w-full" :type="f.endsWith('rate') ? 'number' : 'text'" :step="f.endsWith('rate') ? '0.01' : undefined" min="0" :dir="f === 'rib' || f.endsWith('rate') ? 'ltr' : undefined" />
                            <InputError :message="form.errors[f]" class="mt-1" />
                        </div>
                    </div>
                </fieldset>
                <p v-else class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.money_hint') }}</p>

                <div>
                    <label class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('notes') }}</label>
                    <textarea v-model="form.notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800"></textarea>
                    <InputError :message="form.errors.notes" class="mt-1" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox" class="rounded" /> {{ t('active') }}</label>

                <div class="flex justify-end gap-2">
                    <SecondaryButton type="button" @click="editing = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
