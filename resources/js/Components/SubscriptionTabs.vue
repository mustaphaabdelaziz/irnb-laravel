<script setup>
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';

// The Subscriptions page's two tabs, each shown with its own right.
defineProps({ current: { type: String, required: true } }); // 'subscriptions' | 'handouts'

const { t } = useI18n();
const { can } = useCan();

const tabs = computed(() => [
    { key: 'subscriptions', href: route('subscriptions.index') },
    { key: 'handouts', href: route('handouts.index') },
].filter((tab) => can(tab.key, 'view')));
</script>

<template>
    <nav v-if="tabs.length > 1" class="mb-4 flex gap-1 border-b border-slate-200 dark:border-slate-800" :aria-label="t('subscriptions')">
        <Link v-for="tab in tabs" :key="tab.key" :href="tab.href" data-help="subscription-tabs"
            :aria-current="current === tab.key ? 'page' : undefined"
            class="relative -mb-px px-4 py-2 text-sm font-medium transition-colors"
            :class="current === tab.key
                ? 'border-b-2 border-primary-600 text-primary-700 dark:border-primary-300 dark:text-primary-300'
                : 'text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'">
            {{ t(tab.key) }}
        </Link>
    </nav>
</template>
