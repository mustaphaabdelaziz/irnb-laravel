<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFormatDate } from '@/Composables/useFormatDate';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { percent, todoMessage } from '@/lib/playerTabs';

// The Overview tab (spec 2026-12-20 §3): what needs doing, each line opening its
// tab, then up to four tiles. Everything comes from the server's `overview` prop,
// already filtered by the viewer's rights.
const props = defineProps({
    overview: { type: Object, required: true },
    tabLabels: { type: Object, required: true }, // { [tabKey]: label }
});
const emit = defineEmits(['open']);

const { t, locale } = useI18n();
const { formatDate } = useFormatDate();
const { formatMoney } = useFormatMoney();

const TONE = {
    red: 'bg-rose-50 dark:bg-rose-500/10',
    amber: 'bg-amber-50 dark:bg-amber-500/10',
    slate: 'bg-slate-100 dark:bg-slate-800',
};
const DOT = { red: 'bg-rose-500', amber: 'bg-amber-500', slate: 'bg-slate-400' };

function format(params) {
    const out = { ...params };
    if ('amount' in out) out.amount = formatMoney(out.amount);
    if ('since' in out) out.since = formatDate(out.since);
    if ('rate' in out) out.rate = percent(out.rate);
    if (Array.isArray(out.names)) out.names = out.names.join(locale.value === 'ar' ? '، ' : ', ');
    return out;
}

const lines = computed(() => (props.overview.todo ?? []).map((item, index) => {
    const message = todoMessage(item);
    return message ? { id: `${item.type}-${index}`, item, text: t(message.key, format(message.params)) } : null;
}).filter(Boolean));

const tiles = computed(() => props.overview.tiles ?? {});
const tileCount = computed(() => Object.keys(tiles.value).length);
const docsShare = computed(() => {
    const d = tiles.value.documents;
    return d && d.required > 0 ? Math.round((d.received / d.required) * 100) : 100;
});
const TILE = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
</script>

<template>
    <div class="space-y-4">
        <section v-if="lines.length" data-help="player-todo" class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800 sm:p-5">
            <h2 class="mb-3 text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('player_page.todo_title') }}</h2>
            <ul class="space-y-2">
                <li v-for="line in lines" :key="line.id" class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm" :class="TONE[line.item.tone] ?? TONE.slate">
                    <span class="h-2 w-2 shrink-0 rounded-full" :class="DOT[line.item.tone] ?? DOT.slate" aria-hidden="true" />
                    <span class="min-w-0 flex-1 text-slate-800 dark:text-slate-200">{{ line.text }}</span>
                    <button type="button" :aria-label="`${line.text} — ${tabLabels[line.item.tab]}`" class="shrink-0 font-semibold text-primary-700 hover:underline dark:text-primary-300" @click="emit('open', line.item.tab)">
                        {{ tabLabels[line.item.tab] }}
                    </button>
                </li>
            </ul>
        </section>

        <div v-if="tileCount" data-help="player-tiles" class="grid grid-cols-2 gap-3" :class="tileCount >= 4 ? 'xl:grid-cols-4' : (tileCount === 3 ? 'xl:grid-cols-3' : '')">
            <div v-if="tiles.debt" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.debt') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums" :class="tiles.debt.amount > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">{{ formatMoney(tiles.debt.amount) }}</p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ tiles.debt.last_payment ? t('player_page.tile.last_payment', { date: formatDate(tiles.debt.last_payment) }) : t('player_page.tile.no_payment') }}</p>
            </div>
            <div v-if="tiles.attendance" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.attendance') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums" :class="tiles.attendance.at_risk ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300'">{{ percent(tiles.attendance.rate) }}</p>
                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full bg-primary-600" :style="{ width: `${Math.round(tiles.attendance.rate ?? 0)}%` }" /></div>
            </div>
            <div v-if="tiles.documents" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.documents') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100" dir="ltr">{{ tiles.documents.received }} / {{ tiles.documents.required }}</p>
                <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-full rounded-full" :class="docsShare === 100 ? 'bg-primary-600' : 'bg-amber-500'" :style="{ width: `${docsShare}%` }" /></div>
            </div>
            <div v-if="tiles.matches" :class="TILE">
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.matches') }}</p>
                <p class="mt-1 text-xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ tiles.matches.appearances }}</p>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('player_page.tile.goals', { count: tiles.matches.goals }) }}</p>
            </div>
        </div>
    </div>
</template>
