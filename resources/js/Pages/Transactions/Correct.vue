<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TransactionForm from '@/Pages/Transactions/Partials/TransactionForm.vue';
import Icon from '@/Components/Icon.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
defineProps({
    transaction: { type: Object, required: true },
    reason: { type: String, default: '' },
    financeCategories: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    players: { type: Array, default: () => [] },
    clubCcp: { type: Object, default: null },
    defaultFinanceAccountId: { type: Number, default: null },
    lockedAccount: { type: Object, default: null },
    suppliers: { type: Array, default: () => [] },
    boardMeetings: { type: Array, default: () => [] },
});
</script>

<template>
    <Head :title="t('tx.correct_title', { id: transaction.id })" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-2">
                <Link :href="route('transactions.show', transaction.id)" :aria-label="t('back')" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-300"><Icon name="back" class="rtl:rotate-180" /></Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('tx.correct_title', { id: transaction.id }) }}</h1>
            </div>
        </template>
        <p class="mx-auto mb-4 max-w-2xl rounded-xl bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/30">{{ t('tx.correct_hint') }}</p>
        <TransactionForm :transaction="transaction" :cancel-reason="reason" :finance-categories="financeCategories" :finance-accounts="financeAccounts" :players="players" :club-ccp="clubCcp" :default-finance-account-id="defaultFinanceAccountId" :locked-account="lockedAccount" :suppliers="suppliers" :board-meetings="boardMeetings" />
    </AuthenticatedLayout>
</template>
