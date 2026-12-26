<script setup>
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { categoriesForBranch } from '@/lib/categoryPicker';
import { groupsFor } from '@/lib/groupPicker';
import { categoryOrphaned, limitOptions, tagBranch } from '@/lib/serviceTags';

// Branch → category → group, all optional (spec 2026-12-25, D8).
const branchId = defineModel('branchId', { default: null });
const categoryId = defineModel('categoryId', { default: null });
const groupId = defineModel('groupId', { default: null });

const props = defineProps({
    branches: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    // The empty choice's text: "— None —" on a trip, "— All —" in a list scope.
    emptyLabel: { type: String, default: '' },
    // A trip offers only its service's lists (empty = no limit); the stored value stays an option.
    onlyBranchIds: { type: Array, default: () => [] },
    onlyCategoryIds: { type: Array, default: () => [] },
    onlyGroupIds: { type: Array, default: () => [] },
});

const { t } = useI18n();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900';

const branchOptions = computed(() => limitOptions(props.branches, props.onlyBranchIds, branchId.value));
const categoryOptions = computed(() => limitOptions(categoriesForBranch(props.categories, branchId.value, [categoryId.value]), props.onlyCategoryIds, categoryId.value));
// A single-branch club hides the branch select; its groups still belong to that branch.
const effectiveBranch = computed(() => tagBranch(props.branches, branchId.value));
const groupOptions = computed(() => limitOptions(groupsFor(props.groups, effectiveBranch.value, categoryId.value), props.onlyGroupIds, groupId.value));

// A narrower tag the new branch orphans is cleared, never guessed. A stored value
// that arrives with a load (e.g. an inactive category) never fitted, so it stays.
watch(branchId, (now, before) => {
    if (categoryOrphaned(props.categories, before, now, categoryId.value)) categoryId.value = null;
});
watch([branchId, categoryId], () => {
    if (groupId.value != null && !groupOptions.value.some((g) => Number(g.id) === Number(groupId.value))) groupId.value = null;
});
</script>

<template>
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <label v-if="branches.length > 1" class="block text-sm">
            <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.branch') }}</span>
            <select v-model="branchId" :class="input">
                <option :value="null">{{ emptyLabel || t('svc.no_tag') }}</option>
                <option v-for="b in branchOptions" :key="b.id" :value="b.id">{{ b.name }}</option>
            </select>
        </label>
        <label class="block text-sm">
            <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.category') }}</span>
            <select v-model="categoryId" :class="input">
                <option :value="null">{{ emptyLabel || t('svc.no_tag') }}</option>
                <option v-for="c in categoryOptions" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
        </label>
        <label v-if="groupOptions.length" class="block text-sm">
            <span class="font-medium text-slate-700 dark:text-slate-300">{{ t('svc.group') }}</span>
            <select v-model="groupId" :class="input">
                <option :value="null">{{ emptyLabel || t('svc.no_tag') }}</option>
                <option v-for="g in groupOptions" :key="g.id" :value="g.id">{{ g.name }}</option>
            </select>
        </label>
    </div>
</template>
