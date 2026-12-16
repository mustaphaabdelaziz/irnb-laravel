<script setup>
import IconButton from '@/Components/IconButton.vue';
import HandoutRowModal from '@/Components/Handouts/HandoutRowModal.vue';
import HandoutStateBadge from '@/Components/Handouts/HandoutStateBadge.vue';
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';

// Free items (uniform, gift) this player is listed for. Hidden when there is none.
const props = defineProps({
    player: { type: Object, required: true },
    handouts: { type: Array, default: () => [] },
});

const { t } = useI18n();
const { can } = useCan();

const editing = ref(null);
const editAction = computed(() => editing.value ? route('players.handouts.update', [props.player.id, editing.value.id]) : '');
</script>

<template>
    <div v-if="handouts.length" data-help="player-handouts" class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <div class="border-b border-slate-100 px-5 py-4 dark:border-slate-800">
            <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('handouts') }}</h3>
        </div>
        <ul class="divide-y divide-slate-100 dark:divide-slate-800">
            <li v-for="row in handouts" :key="row.id" class="flex flex-wrap items-start justify-between gap-3 px-5 py-3">
                <div class="min-w-0">
                    <Link :href="route('handouts.show', row.handout.id)" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-300">{{ row.handout.name }}</Link>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        <template v-for="(p, i) in row.handout.pieces" :key="p.id">
                            <span v-if="i"> · </span>
                            <span v-if="row.piece_ids.includes(p.id)">{{ p.name }}</span>
                            <span v-else class="text-slate-400 line-through dark:text-slate-500">{{ p.name }}</span>
                        </template>
                        <span v-if="row.taken_at"> · <bdi dir="ltr">{{ row.taken_at }}</bdi></span>
                        <span v-if="row.size"> · {{ t('handout.size') }} {{ row.size }}</span>
                        <span v-if="row.shirt_number"> · #{{ row.shirt_number }}</span>
                        <span v-if="row.handed_by_name"> · {{ t('handout.handed_by') }}: {{ row.handed_by_name }}</span>
                    </p>
                    <p v-if="row.note" class="text-xs text-slate-500 dark:text-slate-400">{{ row.note }}</p>
                </div>
                <div class="flex items-center gap-2">
                    <HandoutStateBadge :state="row.state" />
                    <IconButton v-if="can('handouts', 'edit')" icon="pencil" :label="t('handout.edit_row')" plain size="sm" icon-only @click="editing = row" />
                </div>
            </li>
        </ul>

        <HandoutRowModal :show="editing !== null" :row="editing" :pieces="editing?.handout.pieces ?? []" :title="editing?.handout.name || ''"
            :action="editAction" @close="editing = null" />
    </div>
</template>
