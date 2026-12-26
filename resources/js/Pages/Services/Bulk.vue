<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import TagFields from './Partials/TagFields.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatDate } from '@/Composables/useFormatDate';
import { tagText } from '@/lib/serviceTags';
import { bulkPayload, isoWeekday, toItems } from '@/lib/serviceBulk';

const props = defineProps({
    service: { type: Object, required: true },
    query: { type: Object, required: true },
    rows: { type: Array, default: () => [] },
    truncated: Boolean,
    maxPreview: { type: Number, default: 500 },
    maxRows: { type: Number, default: 200 },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    canSeeMoney: Boolean,
});

const { t, locale } = useI18n();
const { formatDate } = useFormatDate();
const isPhone = useIsPhone();
const page = usePage();
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const field = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const linkBadge = 'rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-800 dark:bg-sky-500/15 dark:text-sky-300';
const loggedBadge = 'rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700 dark:bg-slate-700 dark:text-slate-200';
const lookups = computed(() => ({ branches: props.branches, categories: props.categories, groups: props.groups }));
const errors = computed(() => page.props.errors ?? {});

// 1. What to list. The server builds the rows, so the preview and the save agree.
const MODES = ['linked', 'weekdays'];
const filters = reactive({
    mode: props.query.mode ?? 'linked',
    from: props.query.from,
    to: props.query.to,
    branch_id: props.query.branch_id ?? null,
    category_id: props.query.category_id ?? null,
    group_id: props.query.group_id ?? null,
    weekdays: [...(props.query.weekdays ?? [])],
});

// ISO weekday 1..7 → localized name (2024-01-01 is a Monday).
const weekdayName = (n) => new Date(Date.UTC(2024, 0, n)).toLocaleDateString(locale.value, { weekday: 'long', timeZone: 'UTC' });
const weekdayOptions = computed(() => [1, 2, 3, 4, 5, 6, 7].map((n) => ({ value: String(n), label: weekdayName(n) })));
const weekdayValues = computed({
    get: () => filters.weekdays.map(String),
    set: (values) => { filters.weekdays = values.map(Number); },
});

const loading = ref(false);
function showList() {
    const params = { mode: filters.mode, from: filters.from, to: filters.to };
    if (filters.mode === 'linked') {
        for (const tag of ['branch_id', 'category_id', 'group_id']) {
            if (filters[tag] != null) params[tag] = filters[tag];
        }
    } else {
        params.weekdays = filters.weekdays;
    }
    router.get(route('services.bulk.create', props.service.id), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['rows', 'query', 'truncated'],
        onSuccess: () => { saving.clearErrors(); sentKeys.value = []; },
        onStart: () => { loading.value = true; },
        onFinish: () => { loading.value = false; },
    });
}

// 2. The preview: tick, untick, edit price / tags / note.
const items = ref([]);
const editingRow = ref(null);
// A reload replaces the rows: the tags modal must not keep pointing at an old one.
watch(() => props.rows, (rows) => { items.value = toItems(rows, items.value, props.maxRows); editingRow.value = null; }, { immediate: true });
// The list belongs to the mode it was asked for; switching tabs hides it until "Show the list".
const previewShown = computed(() => props.query.mode != null && props.query.mode === filters.mode);
const ticked = computed(() => items.value.filter((item) => item.ticked && !item.logged));
const tickedKeys = computed(() => ticked.value.map((item) => item.key));
const loggedCount = computed(() => items.value.filter((item) => item.logged).length);
const tooMany = computed(() => ticked.value.length > props.maxRows);
// More free rows than one save takes: only the first ones start ticked, and the page says so.
const capped = computed(() => !tooMany.value && items.value.filter((item) => !item.logged).length > props.maxRows);

function tickAll(on) {
    for (const item of items.value) {
        if (!item.logged) item.ticked = on;
    }
}
function toggle(key) {
    const item = items.value.find((i) => i.key === key);
    if (item && !item.logged) item.ticked = !item.ticked;
}

// 3. Save: one request, one transaction on the server; errors come back as rows.N.field.
const saving = useForm({ from: '', to: '', rows: [] });
const sentKeys = ref([]);
function save() {
    sentKeys.value = tickedKeys.value;
    // The period the list was built for: the server skips unlinked rows outside it.
    saving.from = props.query.from;
    saving.to = props.query.to;
    saving.rows = bulkPayload(items.value, props.canSeeMoney);
    saving.post(route('services.bulk.store', props.service.id), { preserveScroll: true, preserveState: true });
}
function rowError(item, name) {
    const at = sentKeys.value.indexOf(item.key);

    return at === -1 ? '' : (saving.errors[`rows.${at}.${name}`] ?? '');
}
const tagError = (item) => rowError(item, 'branch_id') || rowError(item, 'category_id') || rowError(item, 'group_id');
</script>

<template>
    <Head :title="t('svc.bulk_add')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="min-w-0">
                <Link :href="route('services.show', service.id)" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ service.name }}</Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('svc.bulk_add') }}</h1>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section :class="card" class="space-y-4">
                <div role="tablist" data-help="svc-bulk-mode" class="flex w-full rounded-lg bg-slate-100 p-1 sm:inline-flex sm:w-auto dark:bg-slate-800">
                    <button
                        v-for="m in MODES"
                        :key="m"
                        type="button"
                        role="tab"
                        :aria-selected="filters.mode === m"
                        class="flex-1 rounded-md px-3 py-1.5 text-sm font-medium sm:flex-none"
                        :class="filters.mode === m
                            ? 'bg-white text-slate-900 shadow-sm dark:bg-slate-900 dark:text-slate-100'
                            : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'"
                        @click="filters.mode = m"
                    >{{ t(`svc.bulk_mode_${m}`) }}</button>
                </div>

                <p class="text-sm text-slate-600 dark:text-slate-300">{{ t(`svc.bulk_hint_${filters.mode}`) }}</p>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.from') }}</span>
                        <input v-model="filters.from" type="date" :max="filters.to || undefined" :class="field" />
                        <InputError :message="errors.from" class="mt-1" />
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.to') }}</span>
                        <input v-model="filters.to" type="date" :min="filters.from || undefined" :class="field" />
                        <InputError :message="errors.to" class="mt-1" />
                    </label>
                </div>

                <TagFields
                    v-if="filters.mode === 'linked'"
                    v-model:branch-id="filters.branch_id"
                    v-model:category-id="filters.category_id"
                    v-model:group-id="filters.group_id"
                    :branches="branches"
                    :categories="categories"
                    :groups="groups"
                    :empty-label="t('svc.bulk_all')"
                />

                <div v-else class="text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.bulk_weekdays') }}</span>
                    <MultiSelectFilter v-model="weekdayValues" :options="weekdayOptions" :placeholder="t('svc.bulk_weekdays_pick')" names-in-summary class="mt-1 w-full sm:w-80" />
                    <InputError :message="errors.weekdays" class="mt-1" />
                </div>

                <div class="flex justify-end">
                    <PrimaryButton type="button" data-help="svc-bulk-show" :disabled="loading" @click="showList">{{ t('svc.bulk_show') }}</PrimaryButton>
                </div>
            </section>

            <section v-if="previewShown" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="text-slate-600 dark:text-slate-300">{{ t('svc.bulk_counts', { ticked: ticked.length, logged: loggedCount }) }}</span>
                    <div v-if="items.length" class="flex flex-wrap gap-2">
                        <SecondaryButton type="button" @click="tickAll(true)">{{ t('svc.bulk_tick_all') }}</SecondaryButton>
                        <SecondaryButton type="button" @click="tickAll(false)">{{ t('svc.bulk_tick_none') }}</SecondaryButton>
                    </div>
                </div>

                <p v-if="truncated" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30">{{ t('svc.bulk_truncated', { max: maxPreview }) }}</p>

                <p v-if="!items.length" :class="card" class="text-center text-sm text-slate-500 dark:text-slate-400">{{ t('svc.bulk_nothing') }}</p>

                <PhoneCardList
                    v-else-if="isPhone"
                    :items="items"
                    item-key="key"
                    :selected="tickedKeys"
                    :selectable="(item) => !item.logged"
                    :select-label="(item) => formatDate(item.date)"
                    @toggle="toggle"
                >
                    <template #title="{ item }">{{ formatDate(item.date) }} · {{ weekdayName(isoWeekday(item.date)) }}</template>
                    <template #meta="{ item }">
                        <span v-if="item.linked_type" :class="linkBadge">{{ t(`svc.link_type.${item.linked_type}`) }}</span>
                        <span v-if="item.label">{{ item.label }}</span>
                        <span v-if="tagText(item, lookups)">{{ tagText(item, lookups) }}</span>
                        <span v-if="item.logged" :class="loggedBadge">{{ t('svc.bulk_logged') }}</span>
                    </template>
                    <template #below="{ item }">
                        <div v-if="!item.logged && item.ticked" class="grid grid-cols-1 gap-2">
                            <template v-if="canSeeMoney">
                                <TextInput v-model="item.price" type="number" min="0" step="0.01" class="block w-full" :aria-label="t('svc.price')" :placeholder="t('svc.price')" />
                                <InputError :message="rowError(item, 'price')" />
                            </template>
                            <TextInput v-model="item.note" maxlength="500" class="block w-full" :aria-label="t('svc.trip_note')" :placeholder="t('svc.trip_note')" />
                            <InputError :message="rowError(item, 'note') || tagError(item)" />
                        </div>
                    </template>
                    <template #actions="{ item }">
                        <IconButton v-if="!item.logged" icon="pencil" :label="t('svc.bulk_edit_tags')" plain size="sm" @click="editingRow = item" />
                    </template>
                </PhoneCardList>

                <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                            <tr>
                                <th class="w-10 px-3 py-3"><span class="sr-only">{{ t('select_row') }}</span></th>
                                <th class="px-3 py-3 text-start">{{ t('svc.trip_date') }}</th>
                                <th v-if="query.mode === 'linked'" class="px-3 py-3 text-start">{{ t('svc.bulk_item') }}</th>
                                <th class="px-3 py-3 text-start">{{ t('svc.default_tags') }}</th>
                                <th class="px-3 py-3 text-start">{{ t('svc.trip_note') }}</th>
                                <th v-if="canSeeMoney" class="px-3 py-3 text-end">{{ t('svc.price') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="item in items" :key="item.key" :class="item.logged ? 'bg-slate-50 text-slate-400 dark:bg-slate-800/40 dark:text-slate-500' : ''">
                                <td class="px-3 py-2 align-top">
                                    <input
                                        v-model="item.ticked"
                                        type="checkbox"
                                        :disabled="item.logged"
                                        :aria-label="formatDate(item.date)"
                                        class="mt-1 h-4 w-4 rounded border-slate-300 text-primary-600 focus:ring-primary-500 disabled:cursor-not-allowed disabled:opacity-40 dark:border-slate-600 dark:bg-slate-800"
                                    />
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 align-top">
                                    <div>{{ formatDate(item.date) }}</div>
                                    <div class="text-xs text-slate-500 dark:text-slate-400">{{ weekdayName(isoWeekday(item.date)) }}</div>
                                    <span v-if="item.logged" :class="loggedBadge" class="mt-1 inline-block">{{ t('svc.bulk_logged') }}</span>
                                </td>
                                <td v-if="query.mode === 'linked'" class="px-3 py-2 align-top">
                                    <span :class="linkBadge">{{ t(`svc.link_type.${item.linked_type}`) }}</span>
                                    <span class="ms-2">{{ item.label }}</span>
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <div class="flex items-center gap-1">
                                        <span :class="item.logged ? '' : 'text-slate-600 dark:text-slate-300'">{{ tagText(item, lookups) || '—' }}</span>
                                        <IconButton v-if="!item.logged" icon="pencil" :label="t('svc.bulk_edit_tags')" plain size="sm" @click="editingRow = item" />
                                    </div>
                                    <InputError :message="tagError(item)" class="mt-1" />
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <TextInput v-if="!item.logged" v-model="item.note" maxlength="500" class="block w-full min-w-40 text-sm" :aria-label="t('svc.trip_note')" />
                                    <InputError :message="rowError(item, 'note')" class="mt-1" />
                                </td>
                                <td v-if="canSeeMoney" class="px-3 py-2 text-end align-top">
                                    <TextInput v-if="!item.logged" v-model="item.price" type="number" min="0" step="0.01" class="ms-auto block w-28 text-end text-sm" :aria-label="t('svc.price')" />
                                    <InputError :message="rowError(item, 'price')" class="mt-1" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="items.length" class="flex flex-wrap items-center justify-end gap-3">
                    <p v-if="tooMany" class="text-sm font-medium text-rose-600 dark:text-rose-400">{{ t('svc.bulk_too_many', { max: maxRows }) }}</p>
                    <p v-else-if="capped" class="text-sm text-amber-700 dark:text-amber-300">{{ t('svc.bulk_first_ticked', { max: maxRows }) }}</p>
                    <InputError :message="saving.errors.rows || saving.errors.from || saving.errors.to" />
                    <PrimaryButton type="button" data-help="svc-bulk-save" :disabled="!ticked.length || tooMany || saving.processing" @click="save">
                        {{ t('svc.bulk_save', { count: ticked.length }) }}
                    </PrimaryButton>
                </div>
            </section>
        </div>

        <Modal :show="editingRow !== null" max-width="lg" @close="editingRow = null">
            <div v-if="editingRow" class="space-y-4 p-6">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('svc.bulk_edit_tags') }} · {{ formatDate(editingRow.date) }}</h2>
                <TagFields
                    v-model:branch-id="editingRow.branch_id"
                    v-model:category-id="editingRow.category_id"
                    v-model:group-id="editingRow.group_id"
                    :branches="branches"
                    :categories="categories"
                    :groups="groups"
                    :only-branch-ids="service.branch_ids"
                    :only-category-ids="service.category_ids"
                    :only-group-ids="service.group_ids"
                />
                <div class="flex justify-end">
                    <PrimaryButton type="button" @click="editingRow = null">{{ t('svc.bulk_done') }}</PrimaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
