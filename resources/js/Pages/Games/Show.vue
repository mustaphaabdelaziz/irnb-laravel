<script setup>
import PlayerBadges from '@/Components/Competitions/PlayerBadges.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import MailPrintButton from '@/Components/MailPrintButton.vue';
import LineupBoard from '@/Components/Competitions/LineupBoard.vue';
import MatchReport from '@/Components/Competitions/MatchReport.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { computed, ref, watch } from 'vue';
import { useCan } from '@/Composables/useCan.js';
import { losingCallUpRows } from '@/lib/callUpLoss.js';

const { t } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const props = defineProps({ game: Object, candidates: Array, lineup: Object, report: Object, opponents: Array, venues: Array, canManage: Boolean, inScope: Boolean });

// Inertia v2 keeps component state across visits (preserveState: false is not an
// option: it would remount the page and drop the open tab). So every save rebuilds
// its local edit state from the server's answer in onSuccess (the page props
// passed to it), the same way here, in LineupBoard and in MatchReport.
const fromCandidates = (list) => list.map((c) => ({ ...c, not_called_reason: c.not_called_reason ?? '' }));
const callRows = ref(fromCandidates(props.candidates));
const calledCount = computed(() => callRows.value.filter((r) => r.called_up).length);
// Phone cards: the call-up checkbox is the card's selection checkbox.
const calledIds = computed(() => callRows.value.filter((r) => r.called_up).map((r) => r.player_id));
function toggleCalled(playerId) {
    const row = callRows.value.find((r) => r.player_id === playerId);
    if (row && props.canManage) row.called_up = !row.called_up;
}
const callForm = useForm({ players: [] });

// Un-calling a player deletes what the report holds about them: ask first.
const confirmCallUp = ref(false);
// Flags come from the fresh props (see callUpLoss.js), not from the rows.
const losingRows = computed(() => losingCallUpRows(callRows.value, props.candidates));
const losingNames = computed(() => losingRows.value.map((r) => r.name).join('، '));

function saveCallUp() {
    if (losingRows.value.length && !confirmCallUp.value) {
        confirmCallUp.value = true;
        return;
    }
    confirmCallUp.value = false;
    callForm.players = callRows.value.map((r) => ({ player_id: r.player_id, called_up: r.called_up, not_called_reason: r.not_called_reason }));
    callForm.put(route('games.call-up.update', props.game.id), {
        preserveScroll: true,
        onSuccess: (page) => { callRows.value = fromCandidates(page.props.candidates); },
    });
}

const tab = ref('info');
const confirmDelete = ref(false);
const confirmErase = ref(false);
const eraseScore = computed(() => `${props.game.our_score} – ${props.game.their_score}`);

const fromGame = (g) => ({
    opponent_id: g.opponent_id, venue_id: g.venue_id ?? '', side: g.side,
    round_label: g.round_label ?? '', date: g.date, kickoff_time: g.kickoff_time ?? '',
    meeting_time: g.meeting_time ?? '', meeting_place: g.meeting_place ?? '', notes: g.notes ?? '',
    status: g.status, our_score: g.our_score ?? '', their_score: g.their_score ?? '',
});
let saved = fromGame(props.game);
const form = useForm({ ...saved });

// Another tab's save (the report sets status, scores and notes) brings a fresh game:
// every Info field the user has not touched follows it, so saving Info afterwards
// never writes the old values back over a saved result. Fields being edited keep
// what was typed (a failed save must not wipe them).
watch(() => props.game, (game) => {
    const next = fromGame(game);
    const untouched = Object.keys(next).filter((key) => form[key] === saved[key]);
    saved = next;
    form.defaults(next);
    if (untouched.length) form.reset(...untouched);
});

// Leaving «played» clears the score on the server: say so before saving.
// `saved` is a plain `let` (not reactive), so this is a function, not a computed.
const erasesScore = () => saved.status === 'played' && form.status !== 'played';

function save() {
    if (erasesScore() && !confirmErase.value) {
        confirmErase.value = true;
        return;
    }
    confirmErase.value = false;
    form.transform((d) => ({
        ...d,
        venue_id: d.venue_id || null, kickoff_time: d.kickoff_time || null, meeting_time: d.meeting_time || null,
        our_score: d.our_score === '' ? null : d.our_score, their_score: d.their_score === '' ? null : d.their_score,
    })).put(route('games.update', props.game.id), {
        preserveScroll: true,
        onSuccess: (page) => {
            saved = fromGame(page.props.game);
            form.defaults(saved);
            form.reset();
        },
    });
}

function destroy() {
    router.delete(route('games.destroy', props.game.id));
}
</script>

<template>
    <Head :title="`${game.team.name} — ${game.opponent.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <Link :href="route('games.index')" class="text-sm text-primary-600 hover:underline dark:text-primary-300">{{ t('games') }}</Link>
            <div class="flex items-center gap-3">
                <img v-if="game.opponent.logo_url" :src="game.opponent.logo_url" alt="" class="h-9 w-9 rounded object-contain" />
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">
                    {{ game.team.name }} — {{ game.opponent.name }}
                    <bdi v-if="game.status === 'played'" dir="ltr" class="ms-2 font-mono">{{ game.our_score }} – {{ game.their_score }}</bdi>
                </h1>
            </div>
            <div class="text-sm text-slate-500 dark:text-slate-400">
                <bdi dir="ltr">{{ game.date }} {{ game.kickoff_time }}</bdi> · {{ t(`comp.side_${game.side}`) }}
                · <Link v-if="game.competition" :href="route('competitions.show', game.competition.id)" class="hover:underline">{{ game.competition.name }}</Link><span v-else>{{ t('comp.type_friendly') }}</span>
                <span v-if="game.round_label"> · {{ game.round_label }}</span> · {{ game.format.name }}
            </div>
        </template>

        <div class="mx-auto max-w-5xl space-y-4">
            <nav class="flex flex-wrap gap-1 border-b border-slate-200 dark:border-slate-800">
                <button v-for="key in ['info', 'callup', 'lineup', 'report']" :key="key" type="button" :data-help="`game-tab-${key}`" @click="tab = key" class="-mb-px border-b-2 px-3 py-2 text-sm"
                    :class="tab === key ? 'border-primary-600 font-semibold text-primary-700 dark:text-primary-300' : 'border-transparent text-slate-500 dark:text-slate-400'">
                    {{ t(`comp.tab_${key}`) }}
                </button>
            </nav>

            <section v-if="tab === 'info'" class="space-y-4 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="grid gap-3 sm:grid-cols-4">
                    <label class="text-sm">{{ t('comp.opponent') }}
                        <SearchableSelect v-model="form.opponent_id" :options="opponents" :disabled="!canManage" class="mt-1" />
                    </label>
                    <label class="text-sm">{{ t('comp.side') }}
                        <select v-model="form.side" :disabled="!canManage" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                            <option v-for="s in ['home', 'away', 'neutral']" :key="s" :value="s">{{ t(`comp.side_${s}`) }}</option>
                        </select>
                    </label>
                    <label class="text-sm">{{ t('date') }} <TextInput v-model="form.date" :disabled="!canManage" type="date" class="mt-1 w-full" /></label>
                    <label class="text-sm">{{ t('comp.kickoff') }} <TextInput v-model="form.kickoff_time" :disabled="!canManage" type="time" class="mt-1 w-full" /></label>
                    <label class="text-sm">{{ t('comp.venue') }}
                        <select v-model="form.venue_id" :disabled="!canManage" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                            <option value="">—</option>
                            <option v-for="v in venues" :key="v.id" :value="v.id">{{ v.name }}</option>
                        </select>
                    </label>
                    <label class="text-sm">{{ t('comp.round_label') }} <TextInput v-model="form.round_label" :disabled="!canManage" class="mt-1 w-full" /></label>
                    <label class="text-sm">{{ t('comp.meeting_time') }} <TextInput v-model="form.meeting_time" :disabled="!canManage" type="time" class="mt-1 w-full" /></label>
                    <label class="text-sm">{{ t('comp.meeting_place') }} <TextInput v-model="form.meeting_place" :disabled="!canManage" class="mt-1 w-full" /></label>
                </div>
                <div class="grid gap-3 sm:grid-cols-4">
                    <label class="text-sm">{{ t('status') }}
                        <select v-model="form.status" data-help="game-status" :disabled="!canManage" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800">
                            <option v-for="s in ['scheduled', 'played', 'postponed', 'cancelled']" :key="s" :value="s">{{ t(`comp.status_${s}`) }}</option>
                        </select>
                    </label>
                    <template v-if="form.status === 'played'">
                        <label class="text-sm">{{ t('comp.our_score') }}
                            <TextInput v-model.number="form.our_score" :disabled="!canManage" type="number" min="0" class="mt-1 w-full" />
                            <InputError :message="form.errors.our_score" />
                        </label>
                        <label class="text-sm">{{ t('comp.their_score') }}
                            <TextInput v-model.number="form.their_score" :disabled="!canManage" type="number" min="0" class="mt-1 w-full" />
                            <InputError :message="form.errors.their_score" />
                        </label>
                    </template>
                </div>
                <label class="block text-sm">{{ t('notes') }}
                    <textarea v-model="form.notes" :disabled="!canManage" rows="3" class="mt-1 w-full rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800"></textarea>
                </label>
                <div class="flex justify-between">
                    <PrimaryButton v-if="canManage" data-help="game-info-save" :disabled="form.processing" @click="save">{{ t('save') }}</PrimaryButton>
                    <SecondaryButton v-if="inScope && can('games', 'delete')" data-help="game-delete" @click="confirmDelete = true">{{ t('delete') }}</SecondaryButton>
                </div>
            </section>

            <section v-if="tab === 'callup'" class="space-y-3 rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span data-help="game-callup-count" class="text-sm" :class="calledCount > game.format.max_called_up ? 'font-semibold text-rose-600 dark:text-rose-400' : 'text-slate-600 dark:text-slate-300'">
                        {{ t('comp.called_count', { n: calledCount, max: game.format.max_called_up }) }}
                    </span>
                    <MailPrintButton :href="route('games.convocation', game.id)" :source="{ type: 'game', id: game.id }" ticked data-help="game-callup-pdf" icon="print" :label="t('comp.convocation_pdf')" size="sm" />
                </div>
                <!-- Phones: one card per row (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare class="-mx-5" :items="callRows" item-key="player_id"
                    :selected="calledIds" :selectable="() => canManage" :select-label="(row) => row.name" @toggle="toggleCalled"
                    :empty-text="t(game.competition ? 'comp.callup_empty_squad' : 'comp.roster_empty')">
                    <template #title="{ item }"><span v-if="item.shirt_number" class="me-1 font-mono text-slate-500 dark:text-slate-400">{{ item.shirt_number }}</span>{{ item.name }}</template>
                    <template #meta="{ item }">
                        <span>{{ item.category }}</span>
                        <PlayerBadges :flags="item.flags" />
                    </template>
                    <template #below="{ item }">
                        <TextInput v-if="!item.called_up" v-model="item.not_called_reason" :disabled="!canManage" class="w-full" :placeholder="t('comp.not_called_reason_hint')" />
                    </template>
                </PhoneCardList>
                <table v-else data-help="game-callup-table" class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="text-xs uppercase text-slate-500 dark:text-slate-400">
                        <tr>
                            <th class="w-10 py-2"></th>
                            <th class="w-12 py-2 text-start">{{ t('comp.shirt') }}</th>
                            <th class="py-2 text-start">{{ t('comp.player') }}</th>
                            <th class="py-2 text-start">{{ t('comp.not_called_reason') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="row in callRows" :key="row.player_id" :class="{ 'bg-primary-50/50 dark:bg-primary-900/10': row.called_up }">
                            <td class="py-2 text-center"><input v-model="row.called_up" :disabled="!canManage" type="checkbox" class="rounded" /></td>
                            <td class="py-2 font-mono text-slate-500 dark:text-slate-400">{{ row.shirt_number }}</td>
                            <td class="py-2">
                                <span class="font-medium text-slate-900 dark:text-slate-100">{{ row.name }}</span>
                                <span class="ms-2 text-xs text-slate-400">{{ row.category }}</span>
                                <PlayerBadges :flags="row.flags" :data-help="`game-callup-badges-${row.player_id}`" class="ms-2" />
                            </td>
                            <td class="py-2">
                                <TextInput v-if="!row.called_up" v-model="row.not_called_reason" :data-help="`game-callup-reason-${row.player_id}`" :disabled="!canManage" class="w-full" :placeholder="t('comp.not_called_reason_hint')" />
                            </td>
                        </tr>
                        <tr v-if="!callRows.length"><td colspan="4" class="py-6 text-center text-slate-500 dark:text-slate-400">{{ t(game.competition ? 'comp.callup_empty_squad' : 'comp.roster_empty') }}</td></tr>
                    </tbody>
                </table>
                <InputError :message="callForm.errors.players ? t(callForm.errors.players) : ''" />
                <PrimaryButton v-if="canManage" :disabled="callForm.processing" data-help="game-callup-save" @click="saveCallUp">{{ t('save') }}</PrimaryButton>
            </section>
            <section v-if="tab === 'lineup'" class="rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <p v-if="!lineup.players.length" class="text-sm text-slate-500 dark:text-slate-400">
                    {{ t('comp.do_callup_first') }}
                    <button type="button" class="text-primary-600 hover:underline dark:text-primary-300" @click="tab = 'callup'">{{ t('comp.tab_callup') }}</button>
                </p>
                <LineupBoard v-else :game-id="game.id" :lineup="lineup" :can-manage="canManage" />
            </section>
            <section v-if="tab === 'report'" class="rounded-2xl bg-white dark:bg-slate-900 p-5 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <p v-if="!report.players.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('comp.do_callup_first') }}</p>
                <MatchReport v-else :game-id="game.id" :report="report" :can-manage="canManage" />
            </section>
        </div>

        <ConfirmModal :show="confirmDelete" :message="t('are_you_sure')" @confirm="destroy" @cancel="confirmDelete = false" />
        <ConfirmModal :show="confirmErase" :title="t('comp.score_erase_title')"
            :message="t('comp.score_erase_confirm', { score: eraseScore, status: t(`comp.status_${form.status}`) })" :isolate="eraseScore"
            :confirm-label="t('comp.score_erase_button')" @confirm="save" @cancel="confirmErase = false" />
        <ConfirmModal :show="confirmCallUp" :title="t('comp.callup_loss_title')" :message="t('comp.callup_loss_confirm', { names: losingNames })"
            :confirm-label="t('save')" @confirm="saveCallUp" @cancel="confirmCallUp = false" />
    </AuthenticatedLayout>
</template>
