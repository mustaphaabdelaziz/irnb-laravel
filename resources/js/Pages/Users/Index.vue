<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import SearchInput from '@/Components/SearchInput.vue';
import Badge from '@/Components/Badge.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import InputError from '@/Components/InputError.vue';
import { useI18n } from 'vue-i18n';
import { computed, ref } from 'vue';
import { asList, useListFilters } from '@/Composables/useListFilters';
import MultiSelectFilter from '@/Components/MultiSelectFilter.vue';
import IconButton from '@/Components/IconButton.vue';
import FilterBar from '@/Components/FilterBar.vue';
import WhatsAppLink from '@/Components/WhatsAppLink.vue';
import { useCan } from '@/Composables/useCan';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t, locale } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({
    users: Object,
    filters: Object,
    pendingCount: Number,
    canManageAccess: { type: Boolean, default: false },
    currentUserId: { type: Number, default: 0 },
    roles: { type: Array, default: () => [] },
});

const search = ref(props.filters?.search || '');
// Multi-select filters: OR within one, AND across. Approval and activity are
// separate (an old ?status= link is mapped onto them by the server).
const approvalFilter = ref(asList(props.filters?.approval));
const activityFilter = ref(asList(props.filters?.activity));
const roleFilter = ref(asList(props.filters?.role));
const approvalOptions = computed(() => [
    { value: 'pending', label: t('pending_approval') },
    { value: 'approved', label: t('approved') },
]);
const activityOptions = computed(() => [
    { value: 'active', label: t('active') },
    { value: 'inactive', label: t('inactive') },
]);
const roleOptions = computed(() => [
    { value: 'superadmin', label: t('super_admin') },
    ...props.roles.map((r) => ({ value: String(r.id), label: roleName(r) })),
    { value: 'none', label: t('no_role') },
]);
const deleteId = ref(null);

const { loading: filtering } = useListFilters('users.index', () => ({
    search: search.value,
    approval: approvalFilter.value,
    activity: activityFilter.value,
    role: roleFilter.value,
}), { only: ['users', 'filters'] });

const activeFilterCount = computed(() => [approvalFilter.value, activityFilter.value, roleFilter.value].filter((value) => value.length > 0).length);
function clearFilters() {
    approvalFilter.value = [];
    activityFilter.value = [];
    roleFilter.value = [];
}

function approve(id) {
    router.post(route('users.approve', id), {}, { preserveScroll: true });
}

function destroy() {
    router.delete(route('users.destroy', deleteId.value), {
        onSuccess: () => { deleteId.value = null; },
        onError: () => { deleteId.value = null; },
    });
}

const page = usePage();
const canImpersonate = computed(() => page.props.auth?.canImpersonate ?? false);

// Two-step sign-in reset (lost phone): users/edit, never yourself.
const twoFactorOn = computed(() => page.props.auth?.twoFactor ?? false);
const resetTwoFactorId = ref(null);

function resetTwoFactor() {
    router.post(route('users.two-factor-reset', resetTwoFactorId.value), {}, {
        preserveScroll: true,
        onFinish: () => { resetTwoFactorId.value = null; },
    });
}

function impersonate(id) {
    router.post(route('users.impersonate', id));
}

function toggleActive(id) {
    router.post(route('users.toggleActive', id), {}, { preserveScroll: true });
}

// Reset-password modal (superadmin only).
const pwUser = ref(null);
const pwForm = useForm({ password: '', password_confirmation: '' });

function openReset(user) {
    pwUser.value = user;
    pwForm.reset();
    pwForm.clearErrors();
}

function submitReset() {
    pwForm.post(route('users.password', pwUser.value.id), {
        preserveScroll: true,
        onSuccess: () => { pwUser.value = null; },
    });
}

function roleName(role) {
    return role.name?.[locale.value] || role.name?.en || role.key;
}

function initial(user) {
    return (user.fullname || user.name || '?').charAt(0).toUpperCase();
}
</script>

<template>
    <Head :title="t('users')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('users') }}</h1>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <Badge v-if="pendingCount" :label="`${pendingCount} ${t('pending_approval')}`" color="amber" />
                    <Link :href="route('users.activity.index')" class="text-sm font-medium text-primary-700 hover:underline dark:text-primary-300">{{ t('activity.title') }}</Link>
                    <IconButton v-if="can('users', 'add')" :href="route('users.create')" icon="plus" :label="t('new_user')" variant="primary" data-help="users-new" />
                </div>
            </div>
        </template>

        <div class="space-y-4">
            <!-- Filters -->
            <div class="flex flex-wrap items-center gap-3" data-help="users-filters">
                <FilterBar :active-count="activeFilterCount" @clear="clearFilters">
                <template #search>
                <div class="w-full sm:w-64">
                    <SearchInput v-model="search" data-help="users-search" :loading="filtering" :placeholder="t('search')" />
                </div>
                </template>
                <MultiSelectFilter v-model="approvalFilter" collapse-all :options="approvalOptions" :label="t('filter.approval')" :placeholder="`${t('filter.approval')}: ${t('all')}`" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                <MultiSelectFilter v-model="activityFilter" data-help="users-filter-activity" collapse-all :options="activityOptions" :label="t('filter.activity')" :placeholder="`${t('filter.activity')}: ${t('all')}`" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                <MultiSelectFilter v-model="roleFilter" :options="roleOptions" :label="t('role')" :placeholder="`${t('role')}: ${t('all')}`" class="min-w-0 flex-1 sm:w-48 sm:flex-none" />
                </FilterBar>
            </div>

            <!-- Table -->
            <div :class="{ 'opacity-60': filtering }" :aria-busy="filtering" class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 transition-opacity dark:ring-slate-800">
                <!-- Phones: one card per user (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare :items="users.data">
                    <template #leading="{ item }">
                        <img v-if="item.picture_url" :src="item.picture_url" :alt="item.name" class="h-9 w-9 shrink-0 rounded-full object-cover" />
                        <span v-else class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary-100 text-sm font-bold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">{{ initial(item) }}</span>
                    </template>
                    <template #title="{ item }">{{ item.fullname || item.name }}</template>
                    <template #meta="{ item }">
                        <span dir="ltr">{{ item.username || '-' }}</span>
                        <Badge v-if="item.is_superadmin" :label="t('super_admin')" color="primary" />
                        <Badge v-else-if="item.role" :label="roleName(item.role)" color="blue" />
                        <Badge v-else :label="t('no_role')" color="slate" />
                        <Badge v-if="item.approved" :label="t('approved')" color="emerald" />
                        <Badge v-else :label="t('pending')" color="amber" />
                        <Badge v-if="!item.is_active" :label="t('inactive')" color="rose" />
                    </template>
                    <template #below="{ item }">
                        <p v-if="item.phones?.[0]" class="inline-flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400"><WhatsAppLink :phone="item.phones[0]" /><span dir="ltr">{{ item.phones[0] }}</span></p>
                        <p class="text-xs text-slate-400 dark:text-slate-400">
                            {{ t('last_login') }}: {{ item.logged_in_at ? new Date(item.logged_in_at).toLocaleString(locale) : t('never') }}
                        </p>
                        <!-- Same seven actions and the same checks as the table's actions column. -->
                        <div class="mt-1 flex flex-wrap items-center gap-0.5">
                            <IconButton v-if="!item.approved" icon="check" :label="t('approve')" variant="success" plain size="sm" icon-only @click="approve(item.id)" />
                            <IconButton v-if="canImpersonate && !item.is_superadmin && item.id !== currentUserId && item.approved && item.is_active"
                                icon="login" :label="t('impersonate.action')" variant="primary" plain size="sm" icon-only @click="impersonate(item.id)" />
                            <IconButton :href="route('users.edit', item.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only />
                            <IconButton v-if="canManageAccess && item.id !== currentUserId" icon="key" :label="t('reset_password')" plain size="sm" icon-only @click="openReset(item)" />
                            <IconButton v-if="twoFactorOn && can('users', 'edit') && item.id !== currentUserId" icon="refresh" :label="t('two_factor.reset_action')" plain size="sm" icon-only @click="resetTwoFactorId = item.id" />
                            <IconButton v-if="item.id !== currentUserId"
                                :icon="item.is_active ? 'xcircle' : 'check'" :label="item.is_active ? t('disable') : t('enable')"
                                :variant="item.is_active ? 'neutral' : 'success'" plain size="sm" icon-only @click="toggleActive(item.id)" />
                            <IconButton v-if="item.id !== currentUserId" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleteId = item.id" />
                        </div>
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('name') }}</th>
                                <!-- Phone gets its own column from xl (the sidebar opens at lg); below, it rides under the username. -->
                                <th class="hidden px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400 xl:table-cell">{{ t('phone') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('role') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('status') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{{ t('actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="user in users.data" :key="user.id" :data-help="'users-row-' + user.username" class="hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors">
                                <td class="whitespace-nowrap px-4 py-3">
                                    <div class="flex items-center gap-3">
                                        <img v-if="user.picture_url" :src="user.picture_url" :alt="user.name" class="h-9 w-9 rounded-full object-cover" />
                                        <span v-else class="flex h-9 w-9 items-center justify-center rounded-full bg-primary-100 text-sm font-bold text-primary-700 dark:bg-primary-500/15 dark:text-primary-300">{{ initial(user) }}</span>
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-medium text-slate-900 dark:text-slate-100">{{ user.fullname || user.name }}</p>
                                            <p class="truncate text-xs text-slate-500 dark:text-slate-400">{{ user.username || '-' }}</p>
                                            <p v-if="user.phones?.[0]" class="inline-flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400 xl:hidden"><WhatsAppLink :phone="user.phones[0]" /><span dir="ltr">{{ user.phones[0] }}</span></p>
                                        </div>
                                    </div>
                                </td>
                                <td class="hidden whitespace-nowrap px-4 py-3 text-sm text-slate-600 dark:text-slate-300 xl:table-cell">
                                    <span v-if="user.phones?.[0]" class="inline-flex items-center gap-1.5"><WhatsAppLink :phone="user.phones[0]" /><span dir="ltr">{{ user.phones[0] }}</span></span>
                                    <template v-else>-</template>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        <Badge v-if="user.is_superadmin" :label="t('super_admin')" color="primary" />
                                        <!-- Access comes from the role; a superadmin has everything anyway. -->
                                        <Badge v-else-if="user.role" :label="roleName(user.role)" color="blue" />
                                        <Badge v-else :label="t('no_role')" color="slate" />
                                    </div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        <Badge v-if="user.approved" :label="t('approved')" color="emerald" />
                                        <Badge v-else :label="t('pending')" color="amber" />
                                        <Badge v-if="!user.is_active" :label="t('inactive')" color="rose" />
                                    </div>
                                    <p class="mt-1 text-xs text-slate-400 dark:text-slate-400">
                                        {{ t('last_login') }}: {{ user.logged_in_at ? new Date(user.logged_in_at).toLocaleString(locale) : t('never') }}
                                    </p>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-end">
                                    <div class="flex items-center justify-end gap-0.5">
                                        <IconButton v-if="!user.approved" icon="check" :label="t('approve')" variant="success" plain size="sm" icon-only @click="approve(user.id)" />
                                        <!-- Log in as: admins only, never a superadmin, yourself or a blocked account. -->
                                        <IconButton v-if="canImpersonate && !user.is_superadmin && user.id !== currentUserId && user.approved && user.is_active"
                                            icon="login" :label="t('impersonate.action')" variant="primary" plain size="sm" icon-only :data-help="'users-impersonate-' + user.username" @click="impersonate(user.id)" />
                                        <IconButton :href="route('users.edit', user.id)" icon="pencil" :label="t('edit')" plain size="sm" icon-only :data-help="'users-edit-' + user.username" />
                                        <!-- Reset password: superadmin only, never on yourself (use your profile). -->
                                        <IconButton v-if="canManageAccess && user.id !== currentUserId" icon="key" :label="t('reset_password')" plain size="sm" icon-only :data-help="'users-reset-' + user.username" @click="openReset(user)" />
                                        <IconButton v-if="twoFactorOn && can('users', 'edit') && user.id !== currentUserId" icon="refresh" :label="t('two_factor.reset_action')" plain size="sm" icon-only :data-help="'users-2fa-reset-' + user.username" @click="resetTwoFactorId = user.id" />
                                        <!-- Disable / enable sign-in. -->
                                        <IconButton v-if="user.id !== currentUserId"
                                            :icon="user.is_active ? 'xcircle' : 'check'" :label="user.is_active ? t('disable') : t('enable')"
                                            :variant="user.is_active ? 'neutral' : 'success'" plain size="sm" icon-only :data-help="'users-toggle-' + user.username" @click="toggleActive(user.id)" />
                                        <!-- Delete: the backend refuses the last superadmin and self. -->
                                        <IconButton v-if="user.id !== currentUserId" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only :data-help="'users-delete-' + user.username" @click="deleteId = user.id" />
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!users.data.length">
                                <td colspan="5" class="px-4 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_results') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-4">
                    <Pagination :links="users" />
                </div>
            </div>
        </div>

        <ConfirmModal :show="!!deleteId" :message="t('are_you_sure')" @confirm="destroy" @cancel="deleteId = null" />
        <ConfirmModal :show="!!resetTwoFactorId" :message="t('two_factor.reset_confirm')" @confirm="resetTwoFactor" @cancel="resetTwoFactorId = null" />

        <!-- Reset password -->
        <Teleport to="body">
            <div v-if="pwUser" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="pwUser = null">
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-xl" data-help="users-reset-modal">
                    <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('reset_password') }}</h3>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ pwUser.fullname || pwUser.name }} — {{ pwUser.username }}</p>
                    <form @submit.prevent="submitReset" class="mt-4 space-y-3">
                        <div>
                            <InputLabel :value="t('new_password')" />
                            <PasswordInput v-model="pwForm.password" data-help="users-reset-new" class="mt-1 w-full" autocomplete="new-password" required />
                            <InputError :message="pwForm.errors.password" class="mt-1" />
                        </div>
                        <div>
                            <InputLabel :value="t('confirm_password')" />
                            <PasswordInput v-model="pwForm.password_confirmation" data-help="users-reset-confirm" class="mt-1 w-full" autocomplete="new-password" required />
                        </div>
                        <p class="rounded-lg bg-amber-50 dark:bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">{{ t('reset_password_hint') }}</p>
                        <div class="flex justify-end gap-3 pt-2">
                            <button type="button" @click="pwUser = null" class="rounded-lg border border-slate-300 dark:border-slate-700 px-4 py-2 text-sm text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800">{{ t('cancel') }}</button>
                            <PrimaryButton :disabled="pwForm.processing" data-help="users-reset-save">{{ t('save') }}</PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </Teleport>
    </AuthenticatedLayout>
</template>
