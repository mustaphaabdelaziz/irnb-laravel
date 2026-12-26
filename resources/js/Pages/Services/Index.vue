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
import PhoneCardList from '@/Components/PhoneCardList.vue';
import SeasonCost from './Partials/SeasonCost.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { matchesWords, searchWords } from '@/lib/nameKey';
import { categoriesForBranches } from '@/lib/categoryPicker';
import { groupsForLists, keptTicks, serviceTagText } from '@/lib/serviceTags';

const props = defineProps({
    services: { type: Array, default: () => [] },
    suppliers: { type: Array, default: () => [] },
    expenseCategories: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    season: { type: Object, default: null },
    canSeeMoney: Boolean,
});

const { t } = useI18n();
const { can } = useCan();
const { formatMoney } = useFormatMoney();
const isPhone = useIsPhone();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const filterInput = 'block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';
const lookups = computed(() => ({ branches: props.branches, categories: props.categories, groups: props.groups }));

const query = ref('');
const supplierFilter = ref('');
const branchFilter = ref('');
const showInactive = ref(false);
const shown = computed(() => {
    const words = searchWords(query.value);
    return props.services.filter((s) => (showInactive.value || s.is_active)
        && (supplierFilter.value === '' || Number(s.supplier_id) === Number(supplierFilter.value))
        && (branchFilter.value === '' || (s.branch_ids ?? []).some((id) => Number(id) === Number(branchFilter.value)))
        && matchesWords(words, s.name, s.supplier_name));
});

const blank = () => ({
    supplier_id: '', name: '', default_price: '', finance_category_id: null,
    branch_ids: [], category_ids: [], group_ids: [], notes: '', is_active: true,
});
const editing = ref(null); // null = closed, 0 = new, id = existing
const deleteId = ref(null);
const form = useForm(blank());

// While a service is loaded into the form, its own ticks must not be dropped.
let loading = false;
function open(service = null) {
    loading = true;
    form.clearErrors();
    if (service) {
        form.defaults({
            ...blank(),
            supplier_id: service.supplier_id, name: service.name, default_price: service.default_price ?? '',
            finance_category_id: service.finance_category_id ?? null,
            branch_ids: [...(service.branch_ids ?? [])], category_ids: [...(service.category_ids ?? [])], group_ids: [...(service.group_ids ?? [])],
            notes: service.notes ?? '', is_active: service.is_active,
        });
        form.reset();
        editing.value = service.id;
    } else {
        form.defaults(blank());
        form.reset();
        editing.value = 0;
    }
    // After this flush: the tick watchers below have seen the load by then.
    nextTick(() => { loading = false; });
}

// The lists (2026-12-26): categories of the ticked branches (all when none), groups of
// the ticked branches + categories. A ticked value stays listed; unticking a branch or
// a category drops only the ticks that fitted before and no longer fit.
const offeredCategories = computed(() => categoriesForBranches(props.categories, form.branch_ids, form.category_ids));
const offeredGroups = computed(() => {
    const offered = groupsForLists(props.groups, form.branch_ids, form.category_ids);
    const ticked = props.groups.filter((g) => form.group_ids.includes(g.id) && !offered.includes(g));
    return [...offered, ...ticked];
});
const idsIn = (list) => {
    const ids = new Set(list.map((entry) => Number(entry.id)));
    return (id) => ids.has(Number(id));
};
watch(() => [...form.branch_ids], (now, before) => {
    if (loading) return;
    form.category_ids = keptTicks(form.category_ids, idsIn(categoriesForBranches(props.categories, before)), idsIn(categoriesForBranches(props.categories, now)));
});
watch(() => [[...form.branch_ids], [...form.category_ids]], ([branches, categories], [oldBranches, oldCategories]) => {
    if (loading) return;
    form.group_ids = keptTicks(form.group_ids, idsIn(groupsForLists(props.groups, oldBranches, oldCategories)), idsIn(groupsForLists(props.groups, branches, categories)));
});
// Same names in two branches (U12 swimming, U12 football) or two categories (Groupe 1): say which.
const nameOf = (list, id) => list.find((entry) => Number(entry.id) === Number(id))?.name;
function labelled(items, owner) {
    const counts = new Map();
    for (const item of items) counts.set(item.name, (counts.get(item.name) || 0) + 1);
    return (item) => (counts.get(item.name) > 1 && owner(item) ? `${item.name} · ${owner(item)}` : item.name);
}
const categoryLabel = computed(() => labelled(offeredCategories.value, (c) => nameOf(props.branches, c.branch_id)));
const groupLabel = computed(() => labelled(offeredGroups.value, (g) => nameOf(props.categories, g.category_id)));
// A list's error, or the first of its items' (branch_ids.1).
const listError = (key) => form.errors[key] ?? Object.entries(form.errors).find(([name]) => name.startsWith(`${key}.`))?.[1];
const checkbox = 'rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900';

function save() {
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
    // Money fields leave the browser only for Finance → view; the server ignores them otherwise.
    form.transform((data) => {
        const { default_price, finance_category_id, ...rest } = data;
        return props.canSeeMoney ? data : rest;
    });
    if (editing.value) form.put(route('services.update', editing.value), options);
    else form.post(route('services.store'), options);
}

function destroy() {
    router.delete(route('services.destroy', deleteId.value), { preserveScroll: true, onFinish: () => { deleteId.value = null; } });
}
</script>

<template>
    <Head :title="t('services')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('services') }}</h1>
                <!-- Creating a service needs Finance → view: its price is money. -->
                <PrimaryButton v-if="can('services', 'add') && canSeeMoney" data-help="svc-add" @click="open()">{{ t('svc.add') }}</PrimaryButton>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <TextInput v-model="query" type="search" :placeholder="t('svc.find_placeholder')" class="w-full sm:w-72" data-help="svc-find" />
                <select v-model="supplierFilter" :class="[filterInput, 'sm:w-56']" :aria-label="t('svc.supplier')">
                    <option value="">{{ t('svc.all_suppliers') }}</option>
                    <option v-for="s in suppliers" :key="s.value" :value="s.value">{{ s.label }}</option>
                </select>
                <select v-if="branches.length > 1" v-model="branchFilter" :class="[filterInput, 'sm:w-48']" :aria-label="t('svc.branch')">
                    <option value="">{{ t('svc.all_branches') }}</option>
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
                <label class="inline-flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                    <input v-model="showInactive" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 dark:bg-slate-900" />
                    {{ t('svc.show_inactive') }}
                </label>
            </div>

            <SeasonCost v-if="canSeeMoney && season" :season="season" />

            <p v-if="!shown.length" class="rounded-2xl bg-white p-6 text-center text-sm text-slate-500 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-400 dark:ring-slate-800">{{ t('svc.empty') }}</p>

            <PhoneCardList v-else-if="isPhone" :items="shown" :href="(s) => route('services.show', s.id)">
                <template #title="{ item }">{{ item.name }}</template>
                <template #meta="{ item }">
                    <span>{{ item.supplier_name }}</span>
                    <span v-if="serviceTagText(item, lookups)">{{ serviceTagText(item, lookups) }}</span>
                    <span v-if="!item.is_active">{{ t('svc.inactive') }}</span>
                    <span v-if="canSeeMoney">{{ Number(item.owed) < 0 ? t('svc.money.advance') : t('svc.owed') }}: <bdi dir="ltr" class="tabular-nums">{{ formatMoney(Math.abs(Number(item.owed))) }}</bdi></span>
                </template>
                <template #aside="{ item }">{{ canSeeMoney ? formatMoney(item.season_total) : item.season_trips }}</template>
                <template #actions="{ item }">
                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="open(item)" />
                    <IconButton v-if="can('services', 'delete') && !item.in_use" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteId = item.id" />
                </template>
            </PhoneCardList>

            <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 text-start text-xs font-semibold uppercase text-slate-500 dark:bg-slate-800/50 dark:text-slate-400">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ t('svc.name') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.supplier') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('svc.default_tags') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.default_price') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('svc.season_trips') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.season_total') }}</th>
                            <th v-if="canSeeMoney" class="px-4 py-3 text-end">{{ t('svc.owed') }}</th>
                            <th class="px-4 py-3"><span class="sr-only">{{ t('actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="s in shown" :key="s.id" :class="{ 'opacity-60': !s.is_active }">
                            <td class="px-4 py-3 font-medium">
                                <Link :href="route('services.show', s.id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ s.name }}</Link>
                                <span v-if="!s.is_active" class="ms-2 text-xs text-slate-500">{{ t('svc.inactive') }}</span>
                            </td>
                            <td class="px-4 py-3">{{ s.supplier_name }}</td>
                            <td class="px-4 py-3 text-slate-600 dark:text-slate-300">{{ serviceTagText(s, lookups) }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(s.default_price) }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ s.season_trips }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end tabular-nums">{{ formatMoney(s.season_total) }}</td>
                            <td v-if="canSeeMoney" class="px-4 py-3 text-end font-semibold tabular-nums" :class="Number(s.owed) < 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-slate-900 dark:text-slate-100'" ><span v-if="Number(s.owed) < 0" class="me-1 text-xs font-normal">{{ t('svc.money.advance') }}</span><bdi dir="ltr">{{ formatMoney(Math.abs(Number(s.owed))) }}</bdi></td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-1">
                                    <IconButton v-if="can('services', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" @click="open(s)" />
                                    <IconButton v-if="can('services', 'delete') && !s.in_use" icon="trash" :label="t('delete')" plain size="sm" variant="danger" @click="deleteId = s.id" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="2xl" @close="editing = null">
            <form class="space-y-4 p-6" @submit.prevent="save">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editing ? t('svc.edit') : t('svc.add') }}</h2>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.supplier') }}</span>
                    <SearchableSelect v-model="form.supplier_id" :options="suppliers" :placeholder="t('svc.supplier_placeholder')" class="mt-1" />
                    <InputError :message="form.errors.supplier_id" class="mt-1" />
                </label>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.name') }}</span>
                    <TextInput v-model="form.name" class="mt-1 block w-full" :placeholder="t('svc.name_placeholder')" maxlength="150" />
                    <InputError :message="form.errors.name" class="mt-1" />
                </label>

                <div v-if="canSeeMoney" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.default_price') }}</span>
                        <TextInput v-model="form.default_price" type="number" min="0" step="0.01" class="mt-1 block w-full" />
                        <InputError :message="form.errors.default_price" class="mt-1" />
                    </label>
                    <label class="block text-sm">
                        <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.finance_category') }}</span>
                        <select v-model="form.finance_category_id" :class="input">
                            <option :value="null">{{ t('svc.no_category') }}</option>
                            <option v-for="c in expenseCategories" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                        <InputError :message="form.errors.finance_category_id" class="mt-1" />
                    </label>
                </div>

                <fieldset class="space-y-3">
                    <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('svc.default_tags') }}</legend>
                    <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('svc.tags_hint') }}</p>
                    <div v-if="branches.length > 1">
                        <div class="text-sm text-slate-600 dark:text-slate-400">{{ t('svc.branches') }}</div>
                        <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2">
                            <label v-for="b in branches" :key="b.id" class="inline-flex min-w-0 items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <input v-model="form.branch_ids" type="checkbox" :value="b.id" :class="checkbox" />
                                <span class="break-words">{{ b.name }}</span>
                            </label>
                        </div>
                        <InputError :message="listError('branch_ids')" class="mt-1" />
                    </div>
                    <div v-if="offeredCategories.length">
                        <div class="text-sm text-slate-600 dark:text-slate-400">{{ t('svc.categories') }}</div>
                        <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2">
                            <label v-for="c in offeredCategories" :key="c.id" class="inline-flex min-w-0 items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <input v-model="form.category_ids" type="checkbox" :value="c.id" :class="checkbox" />
                                <span class="break-words">{{ categoryLabel(c) }}</span>
                            </label>
                        </div>
                        <InputError :message="listError('category_ids')" class="mt-1" />
                    </div>
                    <div v-if="offeredGroups.length">
                        <div class="text-sm text-slate-600 dark:text-slate-400">{{ t('svc.groups') }}</div>
                        <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2">
                            <label v-for="g in offeredGroups" :key="g.id" class="inline-flex min-w-0 items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <input v-model="form.group_ids" type="checkbox" :value="g.id" :class="checkbox" />
                                <span class="break-words">{{ groupLabel(g) }}</span>
                            </label>
                        </div>
                        <InputError :message="listError('group_ids')" class="mt-1" />
                    </div>
                </fieldset>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.notes') }}</span>
                    <textarea v-model="form.notes" rows="2" :class="input" maxlength="2000"></textarea>
                </label>

                <label v-if="editing" class="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                    <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 dark:border-slate-700 dark:bg-slate-900" />
                    {{ t('svc.active') }}
                </label>

                <div class="flex justify-end gap-2">
                    <SecondaryButton type="button" @click="editing = null">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal :show="!!deleteId" :message="t('svc.delete_confirm')" @confirm="destroy" @cancel="deleteId = null" />
    </AuthenticatedLayout>
</template>
