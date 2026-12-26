<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PaymentOrderForm from './Partials/PaymentOrderForm.vue';
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
defineProps({
    order: Object, serviceLocked: { type: Boolean, default: false },
    financeCategories: Array, financeAccounts: Array, suppliers: Array,
    users: Array, boardMembers: Array, coaches: Array, boardMeetings: Array, purchaseOrders: Array,
});
</script>

<template>
    <Head :title="t('po.title') + ' ' + order.reference" />
    <AuthenticatedLayout>
        <template #header><h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('po.title') }} <bdi dir="ltr">{{ order.reference }}</bdi></h1></template>
        <PaymentOrderForm :order="order" :service-locked="serviceLocked" :finance-categories="financeCategories" :finance-accounts="financeAccounts" :suppliers="suppliers"
            :users="users" :board-members="boardMembers" :coaches="coaches" :board-meetings="boardMeetings" :purchase-orders="purchaseOrders" />
    </AuthenticatedLayout>
</template>
