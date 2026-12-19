<?php

namespace App\Services\Player\Merge;

use App\Models\BoardMember;
use App\Models\Coach;
use App\Models\Player;
use App\Models\PlayerDuplicateDecision;
use App\Models\PlayerSubscription;
use App\Models\User;
use App\Services\Finance\RecalculatePlayerDebtService;
use App\Services\Player\Duplicates\DuplicateFinder;
use App\Services\Player\RegistrationService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Merges a duplicate player into the kept one (owner 2026-11-26): every
 * record moves, once-only records follow MergeClashes, the duplicate is
 * deleted, all in one transaction. Rows move with the query builder so no
 * registration or document hook fires halfway through.
 */
class PlayerMerger
{
    /** Rows repointed as they are once clashes are settled: table => player column. */
    private const REPOINT = [
        ['player_emergency_contacts', 'player_id'],
        ['player_achievements', 'player_id'],
        ['player_subscriptions', 'player_id'],
        ['board_members', 'player_id'],
        ['suspensions', 'player_id'],
        ['game_events', 'player_id'],
        ['game_events', 'related_player_id'],
        ['training_group_members', 'player_id'],
        ['injury_notes', 'player_id'],
        ['attendances', 'player_id'],
        ['team_players', 'player_id'],
        ['competition_players', 'player_id'],
        ['game_players', 'player_id'],
        ['player_academic_years', 'player_id'],
        ['branch_player', 'player_id'],
        ['player_documents', 'player_id'],
        ['player_handouts', 'player_id'],
        ['player_change_owed', 'player_id'],
    ];

    /** Pivots: the duplicate's row goes when the keeper already has the same one. */
    private const PIVOTS = [
        'player_other_positions' => 'position_id',
        'activity_player' => 'activity_id',
    ];

    public function __construct(
        private FieldMerge $fields,
        private MergeClashes $clashes,
        private DuplicateFinder $finder,
        private RecalculatePlayerDebtService $debts,
        private RegistrationService $registrations,
    ) {}

    /** @param  array<string, string>  $choices  field => 'keeper' | 'duplicate' */
    public function merge(Player $keeper, Player $duplicate, array $choices, ?User $by): PlayerDuplicateDecision
    {
        if ($keeper->is($duplicate)) {
            throw new InvalidArgumentException('A player cannot be merged into itself.');
        }

        $k = $keeper->id;
        $d = $duplicate->id;
        [$a, $b] = PlayerDuplicateDecision::orderedPair($k, $d);
        $pair = $this->finder->scorePair($a, $b);
        $snapshots = [$k => PlayerDuplicateDecision::snapshot($keeper), $d => PlayerDuplicateDecision::snapshot($duplicate)];
        $attributes = $this->fields->resolve($keeper, $duplicate, $choices);

        return DB::transaction(function () use ($keeper, $k, $d, $a, $b, $pair, $snapshots, $attributes, $by) {
            $paidAgain = $this->settleClashes($this->clashes->find($k, $d));
            $this->movePivots($k, $d);
            $this->dropSameGroupSpells($k, $d);
            $this->settleHandouts($k, $d);
            foreach (self::REPOINT as [$table, $column]) {
                DB::table($table)->where($column, $d)->update([$column => $k]);
            }
            $this->repointMorphs($k, $d);
            $this->moveCoach($k, $d);
            // A kept subscription that took the other one's payments: its paid total is summed again.
            foreach (PlayerSubscription::whereKey($paidAgain)->get() as $subscription) {
                $this->debts->forSubscription($subscription);
            }

            PlayerDuplicateDecision::query()
                ->where('status', PlayerDuplicateDecision::DISMISSED)
                ->where(fn ($q) => $q->where('player_a_id', $d)->orWhere('player_b_id', $d))
                // Every other pair, null-safe: a side blanked by a deleted player must not make the row look like this pair.
                ->whereNot(fn ($q) => $q->whereNotNull('player_a_id')->whereNotNull('player_b_id')->where('player_a_id', $a)->where('player_b_id', $b))
                ->delete();
            // An earlier merge that kept the duplicate now names the player it lives on in.
            DB::table('player_duplicate_decisions')->where('kept_player_id', $d)->update(['kept_player_id' => $k]);
            $decision = PlayerDuplicateDecision::updateOrCreate(
                ['player_a_id' => $a, 'player_b_id' => $b],
                [
                    'status' => PlayerDuplicateDecision::MERGED,
                    'player_a_snapshot' => $snapshots[$a],
                    'player_b_snapshot' => $snapshots[$b],
                    'kept_player_id' => $k,
                    'score' => $pair['score'],
                    'reasons' => $pair['reasons'],
                    'decided_by' => $by?->id,
                    'decided_at' => now(),
                ],
            );

            DB::table('players')->where('id', $d)->delete();

            $keeper->forceFill($attributes)->save();
            // players.* copies the primary registration, which may now be one that moved over.
            $this->registrations->refreshMirror($keeper);
            $keeper->refresh();
            BoardMember::where('player_id', $k)->update(['name' => $keeper->fullname]);
            Coach::syncPlayerName($keeper);
            $this->debts->forPlayer($keeper);

            return $decision->fresh();
        });
    }

    /**
     * Losers go; documents first (they follow registrations), then registrations, then the rest.
     *
     * @return list<int> kept player_subscriptions whose paid total must be summed again
     */
    private function settleClashes(array $clashes): array
    {
        $paidAgain = [];

        foreach ($clashes as $clash) {
            if ($clash['kind'] !== 'document') {
                continue;
            }
            [$winner, $loser] = $this->sides($clash);
            DB::table('player_document_files')->where('player_document_id', $loser)->update(['player_document_id' => $winner]);
            DB::table('player_documents')->where('id', $loser)->delete();
        }

        foreach ($this->clashes->registrationMap($clashes) as $loser => $winner) {
            $this->keepLosingDetails($loser, $winner);
            DB::table('registration_status_changes')->where('branch_registration_id', $loser)->update(['branch_registration_id' => $winner]);
            DB::table('registration_category_changes')->where('branch_registration_id', $loser)->update(['branch_registration_id' => $winner]);
            DB::table('player_documents')->where('branch_registration_id', $loser)->update(['branch_registration_id' => $winner]);
            DB::table('branch_player')->where('id', $loser)->delete();
        }

        foreach ($clashes as $clash) {
            if (in_array($clash['kind'], ['document', 'registration'], true)) {
                continue;
            }
            [$winner, $loser] = $this->sides($clash);
            if ($clash['kind'] === 'academic_year') {
                $held = DB::table('player_academic_records')->where('player_academic_year_id', $winner)->pluck('period');
                DB::table('player_academic_records')->where('player_academic_year_id', $loser)->whereNotIn('period', $held)
                    ->update(['player_academic_year_id' => $winner]);
                DB::table('player_academic_records')->where('player_academic_year_id', $loser)->delete();
            }
            if ($clash['kind'] === 'subscription') {
                $this->movePayments($loser, $winner);
                $paidAgain[] = $winner;
            }
            DB::table(MergeClashes::TABLES[$clash['kind']])->where('id', $loser)->delete();
        }

        return $paidAgain;
    }

    /** transactions is the only table pointing at player_subscriptions: payments, and the row's last-payment link. */
    private function movePayments(int $loser, int $winner): void
    {
        DB::table('transactions')->where('player_subscription_id', $loser)->update(['player_subscription_id' => $winner]);

        $lastPayment = DB::table('player_subscriptions')->where('id', $loser)->value('transaction_id');
        if ($lastPayment !== null) {
            DB::table('player_subscriptions')->where('id', $winner)->whereNull('transaction_id')->update(['transaction_id' => $lastPayment]);
        }
    }

    /**
     * A losing registration (keeper's or duplicate's) leaves what the winner
     * lacks. Its membership ID: like RegistrationService::removeMistake, the
     * winner keeps it as its old ID so it stays searchable; a winner that
     * already holds an old ID keeps its own. Its licence number, when the
     * winner has none.
     */
    private function keepLosingDetails(int $loser, int $winner): void
    {
        $lost = DB::table('branch_player')->where('id', $loser)->first(['membership_id', 'licence_number']);
        if ($lost === null) {
            return;
        }

        if (filled($lost->membership_id)) {
            DB::table('branch_player')->where('id', $winner)
                ->where(fn ($q) => $q->whereNull('legacy_membership_id')->orWhere('legacy_membership_id', ''))
                ->where(fn ($q) => $q->whereNull('membership_id')->orWhere('membership_id', '!=', $lost->membership_id))
                ->update(['legacy_membership_id' => $lost->membership_id]);
        }
        if (filled($lost->licence_number)) {
            DB::table('branch_player')->where('id', $winner)
                ->where(fn ($q) => $q->whereNull('licence_number')->orWhere('licence_number', ''))
                ->update(['licence_number' => $lost->licence_number]);
        }
    }

    /** @return array{0:int, 1:int} [winner row, loser row] */
    private function sides(array $clash): array
    {
        return $clash['winner'] === 'keeper'
            ? [$clash['keeper_row'], $clash['duplicate_row']]
            : [$clash['duplicate_row'], $clash['keeper_row']];
    }

    private function movePivots(int $k, int $d): void
    {
        foreach (self::PIVOTS as $table => $other) {
            $held = DB::table($table)->where('player_id', $k)->pluck($other);
            DB::table($table)->where('player_id', $d)->whereIn($other, $held)->delete();
            DB::table($table)->where('player_id', $d)->update(['player_id' => $k]);
        }
    }

    /**
     * A player is on a handout once. When both are on it, the row with more
     * pieces taken stays (the keeper's on a tie); the other goes, pieces with it.
     */
    private function settleHandouts(int $k, int $d): void
    {
        $taken = fn (int $row) => DB::table('player_handout_pieces')->where('player_handout_id', $row)->count();
        $mine = DB::table('player_handouts')->where('player_id', $k)->pluck('id', 'handout_id');
        foreach (DB::table('player_handouts')->where('player_id', $d)->whereIn('handout_id', $mine->keys())->get(['id', 'handout_id']) as $theirs) {
            $keep = $mine[$theirs->handout_id];
            DB::table('player_handouts')->where('id', $taken($theirs->id) > $taken($keep) ? $keep : $theirs->id)->delete();
        }
    }

    /** The same group spell recorded twice (same group, same start) is one spell. */
    private function dropSameGroupSpells(int $k, int $d): void
    {
        $mine = DB::table('training_group_members')->where('player_id', $k)->get(['training_group_id', 'from_date']);
        foreach ($mine as $spell) {
            DB::table('training_group_members')->where('player_id', $d)
                ->where('training_group_id', $spell->training_group_id)
                ->where('from_date', $spell->from_date)
                ->delete();
        }
    }

    /** A coach file follows its player. When both had one, the duplicate's keeps its name and loses the link (deleted with the player). */
    private function moveCoach(int $k, int $d): void
    {
        if (! DB::table('coaches')->where('player_id', $k)->exists()) {
            DB::table('coaches')->where('player_id', $d)->update(['player_id' => $k]);
        }
    }

    private function repointMorphs(int $k, int $d): void
    {
        DB::table('equipment_rentals')->where('rentable_type', Player::class)->where('rentable_id', $d)->update(['rentable_id' => $k]);

        $sessions = DB::table('inventory_session_participants')->where('participant_type', Player::class)->where('participant_id', $k)->pluck('inventory_session_id');
        DB::table('inventory_session_participants')->where('participant_type', Player::class)->where('participant_id', $d)->whereIn('inventory_session_id', $sessions)->delete();
        DB::table('inventory_session_participants')->where('participant_type', Player::class)->where('participant_id', $d)->update(['participant_id' => $k]);

        // A person is on a mission order once: the duplicate's row goes where the keeper already travels.
        $orders = DB::table('mission_order_travelers')->where('traveler_type', 'player')->where('traveler_id', $k)->pluck('mission_order_id');
        DB::table('mission_order_travelers')->where('traveler_type', 'player')->where('traveler_id', $d)->whereIn('mission_order_id', $orders)->delete();
        DB::table('mission_order_travelers')->where('traveler_type', 'player')->where('traveler_id', $d)->update(['traveler_id' => $k]);

        DB::table('transactions')->whereIn('related_entity_type', ['Player', Player::class])->where('related_entity_id', $d)->update(['related_entity_id' => $k]);
        DB::table('activity_logs')->where('subject_type', Player::class)->where('subject_id', $d)->update(['subject_id' => $k]);
    }
}
