<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import CategoryManager from '@/Components/CategoryManager.vue';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useCan } from '@/Composables/useCan';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const props = defineProps({
    categories: { type: Array, default: () => [] },
    years: { type: Array, default: () => [] },
    budgets: { type: Object, default: () => ({}) },
    seasonOptions: { type: Array, default: () => [] },
});

const { t } = useI18n();
const { formatMoney } = useFormatMoney();
const isPhone = useIsPhone();

/* ----- Fiscal years ----- */
const yearForm = useForm({ year: props.seasonOptions[1]?.value ?? null, opening_balance: 0, label: '' });
function addYear() {
    yearForm.post(route('finance.years.store'), { preserveScroll: true, onSuccess: () => yearForm.reset() });
}
const openingEdits = reactive({});
function saveOpening(y) {
    router.put(route('finance.years.update', y.id), { opening_balance: openingEdits[y.id] ?? y.opening_balance, label: y.label }, { preserveScroll: true });
}

// The newest open season and the newest closed one, marked for the Help Center screenshots.
const currentOpenKey = computed(() => props.years.find((y) => y.status === 'open')?.year);
const previousClosedKey = computed(() => props.years.find((y) => y.status === 'closed')?.year);

/* ----- Confirmation (one modal for every destructive action on this page) ----- */
// pending = { action: 'close' | 'reopen' | 'delete-year', item }
const pending = ref(null);
const askClose = (y) => { pending.value = { action: 'close', item: y }; };
const askReopen = (y) => { pending.value = { action: 'reopen', item: y }; };
const askDeleteYear = (y) => { pending.value = { action: 'delete-year', item: y }; };

const pendingCopy = computed(() => {
    const p = pending.value;
    if (!p) return { title: '', message: '', label: '', variant: 'danger' };
    switch (p.action) {
        case 'close': return { title: t('close_year'), message: t('close_year_confirm'), label: t('close_year'), variant: 'primary' };
        case 'reopen': return { title: t('reopen_year'), message: t('reopen_year_confirm'), label: t('reopen_year'), variant: 'primary' };
        case 'delete-year': return { title: t('delete_year'), message: t('delete_fiscal_year_confirm', { year: p.item.season_label }), label: t('delete_year'), variant: 'danger' };
        default: return { title: '', message: '', label: '', variant: 'danger' };
    }
});

function runPending() {
    const p = pending.value;
    if (!p) return;
    pending.value = null;
    const opts = { preserveScroll: true };
    if (p.action === 'close') router.post(route('finance.years.close', p.item.id), {}, opts);
    else if (p.action === 'reopen') router.post(route('finance.years.reopen', p.item.id), {}, opts);
    else if (p.action === 'delete-year') router.delete(route('finance.years.destroy', p.item.id), opts);
}

/* ----- Budgets ----- */
const budgetYearId = ref(props.years[0]?.id ?? null);
// Deleting the year being budgeted must not leave the picker on a missing id.
watch(() => props.years, (years) => {
    if (!years.some((y) => y.id === budgetYearId.value)) budgetYearId.value = years[0]?.id ?? null;
});
const budgetDraft = reactive({});
function plannedFor(catId) {
    if (budgetDraft[catId] !== undefined) return budgetDraft[catId];
    return props.budgets?.[budgetYearId.value]?.[catId] ?? 0;
}
function saveBudget() {
    const rows = props.categories.map((c) => ({ finance_category_id: c.id, planned_amount: Number(plannedFor(c.id)) || 0 }));
    router.put(route('finance.budget.update', budgetYearId.value), { budgets: rows }, { preserveScroll: true });
}

/* ----- Categories: one manager, shared with the Transactions page ----- */
const showCategories = ref(false);

/* ----- Reset (superadmin) ----- */
const { isSuperadmin } = useCan();
// Typed word, not a click: this wipes every financial record.
// Inline field, not window.prompt(): Electron (desktop build) does not support prompt().
const resetTyped = ref('');
const resetMismatch = ref(false);
function resetFinance() {
    if (resetTyped.value.trim() !== 'RESET') { resetMismatch.value = true; return; }
    resetMismatch.value = false;
    router.post(route('finance.reset'), { confirm: 'RESET' }, { preserveScroll: true, onSuccess: () => { resetTyped.value = ''; } });
}
</script>

<template>
    <Head :title="t('finance_settings')" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-2">
                <Link :href="route('finance.index')" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 dark:hover:text-slate-300"><Icon name="back" class="rtl:rotate-180" /></Link>
                <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100">{{ t('finance_settings') }}</h1>
            </div>
        </template>

        <div class="space-y-6">
            <!-- Fiscal years -->
            <section data-help="fy-table" class="card overflow-hidden">
                <p class="border-b border-slate-100 px-5 py-3 text-sm font-bold text-slate-700 dark:border-slate-800 dark:text-slate-200">{{ t('fiscal_year') }}</p>
                <!-- Phones: one card per fiscal year (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare :items="years">
                    <template #title="{ item: y }">{{ y.season_label }}</template>
                    <template #meta="{ item: y }">
                        <span class="inline-flex rounded-full px-2.5 py-0.5 font-bold" :class="y.status === 'closed' ? 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300'">{{ y.status === 'closed' ? t('closed') : t('open') }}</span>
                        <span>{{ t('net') }}: <span class="tabular-nums">{{ formatMoney((Number(y.total_income) || 0) - (Number(y.total_expense) || 0)) }}</span></span>
                        <span v-if="y.status === 'closed'">{{ t('finance.opening_balance') }}: <span class="tabular-nums">{{ formatMoney(y.opening_balance) }}</span></span>
                    </template>
                    <template #below="{ item: y }">
                        <label v-if="y.status !== 'closed'" class="flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400">
                            {{ t('finance.opening_balance') }}
                            <input
                                type="number" step="0.01"
                                :value="openingEdits[y.id] ?? y.opening_balance"
                                @input="openingEdits[y.id] = $event.target.value"
                                @blur="saveOpening(y)"
                                class="w-32 rounded-lg border-slate-200 bg-slate-50 py-1 text-end text-sm dark:border-slate-700 dark:bg-slate-800"
                            />
                        </label>
                    </template>
                    <template #actions="{ item: y }">
                        <IconButton v-if="y.status !== 'closed'" icon="archive" :label="t('close_year')" plain size="sm" icon-only @click="askClose(y)" />
                        <IconButton v-else icon="refresh" :label="t('reopen_year')" variant="primary" plain size="sm" icon-only @click="askReopen(y)" />
                        <IconButton v-if="y.can_delete" icon="trash" :label="t('delete_year')" variant="danger" plain size="sm" icon-only @click="askDeleteYear(y)" />
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs uppercase tracking-wide text-slate-400">
                            <tr class="border-b border-slate-100 dark:border-slate-800">
                                <th class="px-5 py-2.5 text-start font-semibold">{{ t('fiscal_year') }}</th>
                                <th class="px-5 py-2.5 text-end font-semibold">{{ t('finance.opening_balance') }}</th>
                                <th class="px-5 py-2.5 text-end font-semibold">{{ t('net') }}</th>
                                <th class="px-5 py-2.5 text-center font-semibold">{{ t('status') }}</th>
                                <th class="px-5 py-2.5 text-end font-semibold">{{ t('actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="y in years" :key="y.id" class="border-b border-slate-50 dark:border-slate-800/50">
                                <td class="px-5 py-2.5 font-bold text-slate-900 dark:text-slate-100">{{ y.season_label }}</td>
                                <td class="px-5 py-2.5 text-end">
                                    <input
                                        v-if="y.status !== 'closed'" type="number" step="0.01"
                                        :value="openingEdits[y.id] ?? y.opening_balance"
                                        @input="openingEdits[y.id] = $event.target.value"
                                        @blur="saveOpening(y)"
                                        class="w-32 rounded-lg border-slate-200 bg-slate-50 py-1 text-end text-sm dark:border-slate-700 dark:bg-slate-800"
                                    />
                                    <span v-else>{{ formatMoney(y.opening_balance) }}</span>
                                </td>
                                <td class="px-5 py-2.5 text-end text-slate-600 dark:text-slate-300">{{ formatMoney((Number(y.total_income) || 0) - (Number(y.total_expense) || 0)) }}</td>
                                <td class="px-5 py-2.5 text-center">
                                    <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold" :class="y.status === 'closed' ? 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300' : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300'">{{ y.status === 'closed' ? t('closed') : t('open') }}</span>
                                </td>
                                <td class="px-5 py-2.5 text-end">
                                    <div class="flex items-center justify-end gap-1">
                                        <IconButton v-if="y.status !== 'closed'" icon="archive" :label="t('close_year')" plain size="sm" :data-help="y.year === currentOpenKey ? 'fy-close-current' : undefined" @click="askClose(y)" />
                                        <IconButton v-else icon="refresh" :label="t('reopen_year')" variant="primary" plain size="sm" :data-help="y.year === previousClosedKey ? 'fy-reopen-previous' : undefined" @click="askReopen(y)" />
                                        <!-- Only an open year with no active transaction can go. -->
                                        <IconButton v-if="y.can_delete" icon="trash" :label="t('delete_year')" variant="danger" plain size="sm" @click="askDeleteYear(y)" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <form @submit.prevent="addYear" data-help="fy-add-form" class="flex flex-wrap items-end gap-3 border-t border-slate-100 px-5 py-4 dark:border-slate-800">
                    <label class="text-sm"><span class="mb-1 block text-xs font-medium text-slate-500 dark:text-slate-400">{{ t('fiscal_year') }}</span>
                        <select v-model="yearForm.year" class="w-36 rounded-lg border-slate-200 bg-white py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800">
                            <option v-for="s in seasonOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
                        </select></label>
                    <label class="text-sm"><span class="mb-1 block text-xs font-medium text-slate-500 dark:text-slate-400">{{ t('finance.opening_balance') }}</span>
                        <input v-model="yearForm.opening_balance" type="number" step="0.01" class="w-36 rounded-lg border-slate-200 bg-white py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800" /></label>
                    <button class="inline-flex items-center gap-1.5 rounded-xl bg-primary-600 px-3.5 py-2 text-sm font-bold text-white hover:bg-primary-700"><Icon name="plus" /> {{ t('add_year') }}</button>
                </form>
            </section>

            <!-- Budgets -->
            <section data-help="budget-card" class="card p-5">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm font-bold text-slate-700 dark:text-slate-200">{{ t('budget') }}</p>
                    <div class="flex items-center gap-2">
                        <select v-model="budgetYearId" data-help="budget-season" class="rounded-lg border-slate-200 bg-white py-1.5 text-sm dark:border-slate-700 dark:bg-slate-800">
                            <option v-for="y in years" :key="y.id" :value="y.id">{{ y.season_label }}</option>
                        </select>
                        <button @click="saveBudget" data-help="budget-save" class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 px-3.5 py-2 text-sm font-bold text-white hover:bg-slate-800 dark:bg-slate-100 dark:text-slate-900">{{ t('save_budget') }}</button>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-x-8 gap-y-2 sm:grid-cols-2">
                    <div v-for="c in categories" :key="c.id" class="flex items-center justify-between gap-2">
                        <span class="flex min-w-0 items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                            <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ background: c.color || '#94a3b8' }"></span>
                            <span class="truncate">{{ c.localized_name || c.name }}</span>
                            <span class="text-xs text-slate-400">({{ c.type === 'income' ? t('income') : t('expense') }})</span>
                        </span>
                        <input
                            type="number" step="0.01" min="0"
                            :data-help="c.code === 'EQP' ? 'budget-line-eqp' : undefined"
                            :value="plannedFor(c.id)" @input="budgetDraft[c.id] = $event.target.value"
                            class="w-28 rounded-lg border-slate-200 bg-slate-50 py-1 text-end text-sm dark:border-slate-700 dark:bg-slate-800"
                        />
                    </div>
                </div>
            </section>

            <!-- Finance categories: one manager, shared with the Transactions page -->
            <section class="card flex flex-wrap items-center justify-between gap-3 p-5">
                <div class="min-w-0">
                    <p class="text-sm font-bold text-slate-700 dark:text-slate-200">{{ t('fincat.title') }}</p>
                    <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">{{ t('fincat.settings_hint') }}</p>
                </div>
                <IconButton icon="categories" :label="t('fincat.manage')" @click="showCategories = true" />
            </section>

            <!-- Caisses live on their own page -->
            <section class="card flex flex-wrap items-center justify-between gap-3 p-5">
                <div class="min-w-0">
                    <p class="text-sm font-bold text-slate-700 dark:text-slate-200">{{ t('cash_registers') }}</p>
                    <p class="mt-0.5 text-sm text-slate-500 dark:text-slate-400">{{ t('caisses.subtitle') }}</p>
                </div>
                <IconButton :href="route('finance.registers.index')" icon="wallet" :label="t('caisses.manage')" />
            </section>

            <!-- Danger zone: start the books fresh -->
            <section v-if="isSuperadmin" class="card p-5 ring-1 ring-rose-200 dark:ring-rose-900/60">
                <p class="text-sm font-bold text-rose-700 dark:text-rose-400">{{ t('finance_reset_title') }}</p>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ t('finance_reset_desc') }}</p>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ t('finance_reset_coach_note') }}</p>
                <form @submit.prevent="resetFinance" class="mt-4 flex flex-wrap items-end gap-3">
                    <label class="text-sm"><span class="mb-1 block text-xs font-medium text-slate-500 dark:text-slate-400">{{ t('finance_reset_prompt') }}</span>
                        <input v-model="resetTyped" @input="resetMismatch = false" placeholder="RESET" autocomplete="off" dir="ltr"
                            class="w-40 rounded-lg border-slate-200 bg-white py-1.5 font-mono text-sm dark:border-slate-700 dark:bg-slate-800" /></label>
                    <button type="submit" :disabled="!resetTyped.trim()" class="inline-flex items-center gap-1.5 rounded-xl bg-rose-600 px-3.5 py-2 text-sm font-bold text-white hover:bg-rose-700 disabled:cursor-not-allowed disabled:opacity-50">
                        <Icon name="xcircle" /> {{ t('finance_reset_button') }}
                    </button>
                </form>
                <p v-if="resetMismatch" class="mt-2 text-sm font-semibold text-rose-600 dark:text-rose-400">{{ t('finance_reset_mismatch') }}</p>
            </section>
        </div>

        <ConfirmModal
            :show="pending !== null"
            :title="pendingCopy.title"
            :message="pendingCopy.message"
            :confirm-label="pendingCopy.label"
            :variant="pendingCopy.variant"
            @confirm="runPending"
            @cancel="pending = null"
        />

        <CategoryManager :show="showCategories" :categories="categories" @close="showCategories = false" />
    </AuthenticatedLayout>
</template>
