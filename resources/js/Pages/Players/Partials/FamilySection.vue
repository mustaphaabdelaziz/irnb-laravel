<script setup>
import Badge from '@/Components/Badge.vue';
import IconButton from '@/Components/IconButton.vue';
import PlayerFieldRow from '@/Components/PlayerFieldRow.vue';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { fatherStatusKey, hasFamilySituation, isOrphan, motherStatusKey, orphanKey, parentsStatusKey } from '@/lib/familySituation';

// Parents status (owner 2026-12-18): father, mother, the parents together.
// Not filled in: a short line, and a link to the form for whoever may edit.
const props = defineProps({
    player: { type: Object, required: true },
});

const { t } = useI18n();
const { can } = useCan();

const filled = computed(() => hasFamilySituation(props.player));
const orphan = computed(() => isOrphan(props.player));
const label = (key) => (key ? t(key) : '');
</script>

<template>
    <div data-help="player-family" class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('family.title') }}</h3>
                <Badge v-if="orphan" :label="t(orphanKey(player))" color="amber" />
            </div>
            <IconButton v-if="filled && can('players', 'edit')" :href="route('players.edit', player.id)" icon="pencil" :label="t('edit')" plain size="sm" />
        </div>

        <dl v-if="filled" class="mt-4 grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-3">
            <PlayerFieldRow icon="user" :label="t('family.father_status')" :value="label(fatherStatusKey(player.father_status))" />
            <PlayerFieldRow icon="user" :label="t('family.mother_status')" :value="label(motherStatusKey(player.mother_status))" />
            <PlayerFieldRow icon="home" :label="t('family.parents_status')" :value="label(parentsStatusKey(player.parents_status))" />
        </dl>

        <div v-else class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
            <p class="text-slate-500 dark:text-slate-400">{{ t('family.empty') }}</p>
            <Link v-if="can('players', 'edit')" :href="route('players.edit', player.id)" class="font-medium text-primary-600 hover:underline dark:text-primary-300">{{ t('family.fill') }}</Link>
        </div>
    </div>
</template>
