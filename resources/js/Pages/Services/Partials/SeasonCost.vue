<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFormatMoney } from '@/Composables/useFormatMoney';

// The season's cost by branch and by category (spec 2026-12-25, D12). Finance → view only: the page sends `season` only then.
const props = defineProps({ season: { type: Object, required: true } });
const { t } = useI18n();
const { formatMoney } = useFormatMoney();
const blocks = computed(() => [['by_branch', props.season.by_branch], ['by_category', props.season.by_category]]);
</script>

<template>
    <section data-help="svc-season" class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="font-bold text-slate-900 dark:text-slate-100">{{ t('svc.season.title', { season: season.label }) }}</h2>
            <span class="text-sm text-slate-600 dark:text-slate-300">
                {{ t('svc.trip_count') }}: <b class="tabular-nums">{{ season.trips }}</b>
                · {{ t('svc.season.total') }}: <b class="tabular-nums"><bdi dir="ltr">{{ formatMoney(season.total) }}</bdi></b>
            </span>
        </div>
        <p v-if="!season.trips" class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ t('svc.season.empty') }}</p>
        <div v-else class="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2">
            <div v-for="[key, rows] in blocks" :key="key" class="min-w-0">
                <h3 class="mb-1 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t(`svc.season.${key}`) }}</h3>
                <ul class="divide-y divide-slate-100 text-sm dark:divide-slate-800">
                    <li v-for="row in rows" :key="row.id ?? 'none'" class="flex items-center justify-between gap-3 py-1.5">
                        <span class="min-w-0 truncate" :class="row.id === null ? 'text-slate-500 dark:text-slate-400' : 'text-slate-800 dark:text-slate-200'">{{ row.name ?? t('svc.season.untagged') }}</span>
                        <span class="shrink-0 tabular-nums text-slate-700 dark:text-slate-200">
                            <span class="text-xs text-slate-500 dark:text-slate-400">{{ row.trips }} ·</span>
                            <bdi dir="ltr">{{ formatMoney(row.total) }}</bdi>
                        </span>
                    </li>
                </ul>
            </div>
        </div>
    </section>
</template>
