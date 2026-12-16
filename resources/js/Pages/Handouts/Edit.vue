<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import HandoutForm from './Partials/HandoutForm.vue';
import { Head, Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

defineProps({
    handout: { type: Object, required: true },
    categories: Array,
    branches: { type: Array, default: () => [] },
    playerStatuses: { type: Array, default: () => [] },
});
</script>

<template>
    <Head :title="t('handout.edit')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <Link :href="route('handouts.show', handout.id)" class="text-slate-400 hover:text-slate-600 dark:text-slate-400 dark:hover:text-slate-300">
                    <svg class="h-5 w-5 rtl:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('handout.edit') }}</h1>
            </div>
        </template>

        <HandoutForm :categories="categories" :branches="branches" :player-statuses="playerStatuses" :handout="handout" />
    </AuthenticatedLayout>
</template>
