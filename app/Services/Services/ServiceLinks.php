<?php

namespace App\Services\Services;

use App\Enums\GameStatus;
use App\Enums\SessionState;
use App\Models\Activity;
use App\Models\Game;
use App\Models\ServiceTrip;
use App\Models\TrainingSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What a trip can point at, for information only (spec 2026-12-25, D2):
 * the day's training sessions, matches and activities, with the tags the
 * trip form fills in from them; and, for saved trips, whether the linked
 * item was cancelled or no longer exists.
 */
final class ServiceLinks
{
    public const TABLES = ['training_session' => 'training_sessions', 'game' => 'games', 'activity' => 'activities'];

    /** @return list<array{type: string, id: int, label: string, cancelled: bool, branch_id: ?int, category_id: ?int, group_id: ?int}> */
    public function options(string $date): array
    {
        return [
            ...$this->sessions(fn (Builder $q) => $q->where('date', $date))->all(),
            ...$this->games(fn (Builder $q) => $q->whereDate('date', $date))->all(),
            ...$this->activities(fn (Builder $q) => $q->whereDate('starts_on', '<=', $date)
                ->where(fn (Builder $w) => $w->whereDate('ends_on', '>=', $date)
                    ->orWhere(fn (Builder $n) => $n->whereNull('ends_on')->whereDate('starts_on', $date))))->all(),
        ];
    }

    /**
     * @param  Collection<int, ServiceTrip>  $trips
     * @return array<int, array{label: ?string, state: ?string}> keyed by trip id
     */
    public function describe(Collection $trips): array
    {
        $found = [];
        foreach (array_keys(self::TABLES) as $type) {
            $ids = $trips->where('linked_type', $type)->pluck('linked_id')->filter()->unique()->values()->all();
            if ($ids === []) {
                continue;
            }
            $scope = fn (Builder $q) => $q->whereIn('id', $ids);
            $items = match ($type) {
                'training_session' => $this->sessions($scope),
                'game' => $this->games($scope),
                'activity' => $this->activities($scope),
            };
            $found[$type] = $items->keyBy('id')->all();
        }

        $described = [];
        foreach ($trips as $trip) {
            if ($trip->linked_type === null) {
                $described[$trip->id] = ['label' => null, 'state' => null];

                continue;
            }
            $item = $found[$trip->linked_type][$trip->linked_id] ?? null;
            $described[$trip->id] = $item === null
                ? ['label' => null, 'state' => 'removed']
                : ['label' => $item['label'], 'state' => $item['cancelled'] ? 'cancelled' : 'ok'];
        }

        return $described;
    }

    /** Sessions the scope selects, as link items. Public for bulk entry (P2), which applies its own filters. */
    public function sessions(callable $scope): Collection
    {
        return TrainingSession::query()->tap($scope)->with(['branch', 'category', 'group'])
            ->orderBy('date')->orderBy('start_time')->orderBy('id')->get()
            ->toBase()->map(fn (TrainingSession $s) => [
                'type' => 'training_session',
                'id' => $s->id,
                'date' => $s->date,
                'label' => implode(' · ', array_filter([
                    $s->branch?->localized_name, $s->category?->localized_name, $s->group?->name,
                    $s->start_time ? substr((string) $s->start_time, 0, 5) : null,
                ])),
                'cancelled' => $s->state === SessionState::Cancelled,
                'branch_id' => $s->branch_id,
                'category_id' => $s->category_id,
                'group_id' => $s->group_id,
            ]);
    }

    /** Matches the scope selects, as link items. Public for bulk entry (P2), which applies its own filters. */
    public function games(callable $scope): Collection
    {
        return Game::query()->tap($scope)->with(['team.categories', 'opponent'])
            ->orderBy('date')->orderBy('kickoff_time')->orderBy('id')->get()
            ->toBase()->map(function (Game $g) {
                $categories = $g->team?->categories ?? collect();
                $label = implode(' – ', array_filter([$g->team?->name, $g->opponent?->name]));

                return [
                    'type' => 'game',
                    'id' => $g->id,
                    'date' => $g->date,
                    'label' => $g->kickoff_time ? $label.' · '.substr((string) $g->kickoff_time, 0, 5) : $label,
                    'cancelled' => in_array($g->status, [GameStatus::Cancelled, GameStatus::Postponed], true),
                    'branch_id' => $g->team?->branch_id,
                    // A team with several categories leaves the category for the user to choose.
                    'category_id' => $categories->count() === 1 ? $categories->first()->id : null,
                    'group_id' => null,
                ];
            });
    }

    private function activities(callable $scope): Collection
    {
        return Activity::query()->tap($scope)->orderBy('starts_on')->orderBy('title')->get()
            ->toBase()->map(fn (Activity $a) => [
                'type' => 'activity',
                'id' => $a->id,
                'label' => (string) $a->title,
                'cancelled' => false,
                'branch_id' => $a->branch_id,
                'category_id' => null,
                'group_id' => null,
            ]);
    }
}
