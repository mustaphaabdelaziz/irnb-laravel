<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useFormatDate } from '@/Composables/useFormatDate';
import { bandLabel } from '@/lib/categoryBand';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { computed, reactive, ref, watch } from 'vue';

const { t } = useI18n();
const { formatDate } = useFormatDate();
const page = usePage();
const isPhone = useIsPhone();

const props = defineProps({
    filters: Object,
    seasons: Array,
    seasonStart: String,
    branches: Array,
    categories: Array,
    rows: Object,
});

const selectClass = 'rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100';

// Per registration: the chosen target and the tick. Proposals start ticked; choose rows start empty.
const picks = reactive({});
function resetPicks() {
    // Keep the choices of registrations still listed; default only the new ones; drop the rest.
    const next = {};
    for (const row of props.rows.proposals) next[row.registration_id] = picks[row.registration_id] ?? { to: row.target_category_id, on: true };
    for (const row of props.rows.choose) next[row.registration_id] = picks[row.registration_id] ?? { to: null, on: false };
    Object.keys(picks).forEach((k) => delete picks[k]);
    Object.assign(picks, next);
}
resetPicks();
watch(() => props.rows, resetPicks);

const byId = computed(() => Object.fromEntries(props.categories.map((c) => [c.id, c])));
const branchName = (id) => props.branches.find((b) => b.id === id)?.localized_name ?? '';
const categoryName = (id) => byId.value[id]?.localized_name ?? '—';
const optionsFor = (row) => props.categories.filter((c) => c.branch_id === null || c.branch_id === row.branch_id);
const optionLabel = (c) => `${c.localized_name} (${bandLabel(c.min_age, c.max_age)})`;

const movable = computed(() => [...props.rows.proposals, ...props.rows.choose]);
const ticked = computed(() => movable.value.filter((r) => picks[r.registration_id]?.on && picks[r.registration_id]?.to));
const allTicked = computed(() => movable.value.length > 0 && ticked.value.length === movable.value.length);
function tickAll(on) {
    for (const row of movable.value) if (picks[row.registration_id].to) picks[row.registration_id].on = on;
}
function choose(row, value) {
    picks[row.registration_id].to = value ? Number(value) : null;
    picks[row.registration_id].on = !!value;
}

function filter(changes) {
    router.get(route('players.category-moves.index'), { ...props.filters, ...changes }, { preserveState: false, preserveScroll: true });
}

const confirming = ref(false);
const busy = ref(false);
const startLabel = computed(() => formatDate(props.seasonStart));
function apply() {
    busy.value = true;
    router.post(route('players.category-moves.apply'), {
        season: props.filters.season,
        moves: ticked.value.map((r) => ({ registration_id: r.registration_id, from_category_id: r.current_category_id, category_id: picks[r.registration_id].to })),
    }, {
        preserveScroll: true,
        onFinish: () => { busy.value = false; confirming.value = false; },
    });
}

function lock(row) {
    router.post(route('players.category-lock', row.registration_id), {}, { preserveScroll: true });
}

const arrow = (row) => (row.direction === 'up' ? '↑' : row.direction === 'down' ? '↓' : '');
const reasonText = (row) => (row.reason === 'no_birthdate' ? t('category_moves.no_birthdate') : t('category_moves.no_fit', { age: row.age }));
const sections = computed(() => [
    { key: 'proposals', title: t('category_moves.proposals'), rows: props.rows.proposals },
    { key: 'choose', title: t('category_moves.choose'), rows: props.rows.choose },
]);
</script>

<template>
    <Head :title="t('category_moves.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-lg font-bold text-slate-900 dark:text-slate-100 sm:text-xl">{{ t('category_moves.title') }}</h1>
        </template>

        <div class="space-y-6 p-4 sm:p-6">
            <div class="flex flex-wrap items-end gap-3" data-help="category-moves-filters">
                <label class="text-sm text-slate-700 dark:text-slate-200">
                    {{ t('category_moves.season') }}
                    <select :class="selectClass" class="ms-2" :value="filters.season" @change="filter({ season: Number($event.target.value) })">
                        <option v-for="s in seasons" :key="s.start_year" :value="s.start_year">{{ s.label }}</option>
                    </select>
                </label>
                <label v-if="branches.length > 1" class="text-sm text-slate-700 dark:text-slate-200">
                    {{ t('branch') }}
                    <select :class="selectClass" class="ms-2" :value="filters.branch_id ?? ''" @change="filter({ branch_id: $event.target.value || null })">
                        <option value="">{{ t('all') }}</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.localized_name }}</option>
                    </select>
                </label>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ t('category_moves.move_date', { date: startLabel }) }}</p>
            </div>

            <p v-if="!movable.length && !rows.cantDecide.length" class="rounded-2xl bg-white p-8 text-center text-sm text-slate-500 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-400 dark:ring-slate-800">
                {{ t('category_moves.empty') }}
            </p>

            <template v-for="section in sections" :key="section.key">
                <section v-if="section.rows.length" class="space-y-2" :data-help="`category-moves-${section.key}`">
                    <h2 class="text-sm font-semibold text-slate-700 dark:text-slate-200">{{ section.title }} ({{ section.rows.length }})</h2>

                    <PhoneCardList v-if="isPhone" :items="section.rows" item-key="registration_id">
                        <template #leading="{ item }">
                            <input type="checkbox" class="rounded" :checked="picks[item.registration_id].on" :disabled="!picks[item.registration_id].to" :aria-label="t('category_moves.tick_player', { name: item.name })" @change="picks[item.registration_id].on = $event.target.checked" />
                        </template>
                        <template #title="{ item }"><Link :href="route('players.show', { player: item.player_id, tab: 'profile' })">{{ item.name }}</Link></template>
                        <template #meta="{ item }">
                            <span>{{ item.birth_year }} · {{ t('category_moves.age', { age: item.age }) }}</span>
                            <span>{{ categoryName(item.current_category_id) }} <span v-if="item.direction" :title="t(`category_moves.${item.direction}`)">{{ arrow(item) }}</span></span>
                            <span v-if="branches.length > 1">{{ branchName(item.branch_id) }}</span>
                        </template>
                        <template #below="{ item }">
                            <select :class="selectClass" class="w-full" :aria-label="t('category_moves.target_for', { name: item.name })" :value="picks[item.registration_id].to ?? ''" @change="choose(item, $event.target.value)">
                                <option value="">{{ t('category_moves.pick') }}</option>
                                <option v-for="c in optionsFor(item)" :key="c.id" :value="c.id">{{ optionLabel(c) }}</option>
                            </select>
                        </template>
                        <template #actions="{ item }">
                            <IconButton icon="lock" :label="t('category_moves.lock')" plain size="sm" icon-only @click="lock(item)" />
                        </template>
                    </PhoneCardList>

                    <div v-else class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                        <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                            <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500 dark:bg-slate-950 dark:text-slate-400">
                                <tr>
                                    <th class="w-10 px-3 py-3"></th>
                                    <th class="px-3 py-3 text-start">{{ t('name') }}</th>
                                    <th v-if="branches.length > 1" class="px-3 py-3 text-start">{{ t('branch') }}</th>
                                    <th class="px-3 py-3 text-start">{{ t('category_moves.birth_year') }}</th>
                                    <th class="px-3 py-3 text-start">{{ t('category_moves.current') }}</th>
                                    <th class="px-3 py-3 text-start">{{ t('category_moves.target') }}</th>
                                    <th class="px-3 py-3 text-end">{{ t('actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                                <tr v-for="row in section.rows" :key="row.registration_id">
                                    <td class="px-3 py-2"><input type="checkbox" class="rounded" :checked="picks[row.registration_id].on" :disabled="!picks[row.registration_id].to" :aria-label="t('category_moves.tick_player', { name: row.name })" @change="picks[row.registration_id].on = $event.target.checked" /></td>
                                    <td class="px-3 py-2"><Link :href="route('players.show', { player: row.player_id, tab: 'profile' })" class="font-medium text-slate-900 hover:underline dark:text-slate-100">{{ row.name }}</Link></td>
                                    <td v-if="branches.length > 1" class="px-3 py-2 text-slate-600 dark:text-slate-300">{{ branchName(row.branch_id) }}</td>
                                    <td class="px-3 py-2 tabular-nums text-slate-600 dark:text-slate-300">{{ row.birth_year }} · {{ t('category_moves.age', { age: row.age }) }}</td>
                                    <td class="px-3 py-2 text-slate-600 dark:text-slate-300">{{ categoryName(row.current_category_id) }} <span v-if="row.direction" class="font-bold" :title="t(`category_moves.${row.direction}`)">{{ arrow(row) }}</span></td>
                                    <td class="px-3 py-2">
                                        <select :class="selectClass" :aria-label="t('category_moves.target_for', { name: row.name })" :value="picks[row.registration_id].to ?? ''" @change="choose(row, $event.target.value)">
                                            <option value="">{{ t('category_moves.pick') }}</option>
                                            <option v-for="c in optionsFor(row)" :key="c.id" :value="c.id">{{ optionLabel(c) }}</option>
                                        </select>
                                    </td>
                                    <td class="px-3 py-2 text-end"><IconButton icon="lock" :label="t('category_moves.lock')" plain size="sm" @click="lock(row)" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>

            <p v-if="page.props.errors?.moves" class="rounded-xl bg-red-50 p-3 text-sm text-red-700 ring-1 ring-red-200 dark:bg-red-950/40 dark:text-red-300 dark:ring-red-900" role="alert">{{ page.props.errors.moves }}</p>

            <div v-if="movable.length" class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-3 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                    <input type="checkbox" class="rounded" :aria-label="t('category_moves.select_all')" :checked="allTicked" @change="tickAll($event.target.checked)" />
                    {{ t('category_moves.ticked', { count: ticked.length }, ticked.length) }}
                </label>
                <PrimaryButton data-help="category-moves-apply" :disabled="!ticked.length || busy" @click="confirming = true">{{ t('category_moves.apply') }}</PrimaryButton>
            </div>

            <section v-if="rows.cantDecide.length" class="space-y-2" data-help="category-moves-cant-decide">
                <h2 class="text-sm font-semibold text-slate-700 dark:text-slate-200">{{ t('category_moves.cant_decide') }} ({{ rows.cantDecide.length }})</h2>
                <ul class="divide-y divide-slate-100 rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:divide-slate-800 dark:bg-slate-900 dark:ring-slate-800">
                    <li v-for="row in rows.cantDecide" :key="row.registration_id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
                        <span>
                            <Link :href="route('players.show', { player: row.player_id, tab: 'profile' })" class="font-medium text-slate-900 hover:underline dark:text-slate-100">{{ row.name }}</Link>
                            <span class="ms-2 text-slate-500 dark:text-slate-400">{{ categoryName(row.current_category_id) }} · {{ reasonText(row) }}</span>
                        </span>
                        <IconButton icon="lock" :label="t('category_moves.lock')" plain size="sm" icon-only @click="lock(row)" />
                    </li>
                </ul>
            </section>
        </div>

        <ConfirmModal
            :show="confirming"
            :title="t('category_moves.apply')"
            :message="t('category_moves.confirm', { count: ticked.length, date: startLabel }, ticked.length)"
            variant="primary"
            :confirm-label="t('category_moves.apply')"
            :busy="busy"
            @confirm="apply"
            @cancel="confirming = false"
        />
    </AuthenticatedLayout>
</template>
