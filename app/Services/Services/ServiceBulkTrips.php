<?php

namespace App\Services\Services;

use App\Enums\SessionState;
use App\Models\Game;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Bulk trip entry (spec 2026-12-25, P2, D9). Two helpers build preview rows:
 * the scope's held sessions and away / neutral matches in a period, or one
 * unlinked row per ticked weekday. The save (Task 2) re-checks with the same
 * rules on the server, so the preview and the save always agree.
 */
final class ServiceBulkTrips
{
    /** At most this many rows per save, as for serial stock receipts. */
    public const MAX_ROWS = 200;

    /** A linked preview lists at most this many rows; the page then asks to narrow the scope. */
    public const MAX_PREVIEW = 500;

    /** A preview period spans at most this many days, from and to included. */
    public const MAX_DAYS = 366;

    public const MODES = ['linked', 'weekdays'];

    /** What the "from sessions and matches" helper links to; activities stay one by one. */
    public const LINK_TYPES = ['training_session', 'game'];

    /** The bus goes to these matches: home matches are left out. */
    public const GAME_SIDES = ['away', 'neutral'];

    /** A match that did not take place needs no trip. */
    public const GAME_LEFT_OUT = ['cancelled', 'postponed'];

    public function __construct(private readonly ServiceLinks $links) {}

    /**
     * @param  array{mode: ?string, from: string, to: string, branch_id: ?int, category_id: ?int, group_id: ?int, weekdays: list<int>}  $query
     * @return array{rows: list<array<string, mixed>>, truncated: bool}
     */
    public function preview(Service $service, array $query, bool $money): array
    {
        $rows = match ($query['mode']) {
            'linked' => $this->linkedRows($service, $query['from'], $query['to'], $query['branch_id'], $query['category_id'], $query['group_id']),
            'weekdays' => $this->weekdayRows($service, $query['from'], $query['to'], $query['weekdays']),
            default => [],
        };

        // linkedRows hands over one row more than the cap, to tell "exactly the cap" from "more".
        $truncated = count($rows) > self::MAX_PREVIEW;
        $rows = array_slice($rows, 0, self::MAX_PREVIEW);

        // The default price is money: only Finance → view gets it.
        return [
            'rows' => $money ? array_map(fn (array $row) => $row + ['price' => $service->default_price], $rows) : $rows,
            'truncated' => $truncated,
        ];
    }

    /** @return list<array<string, mixed>> held sessions, then away / neutral matches, by date; at most MAX_PREVIEW + 1 rows */
    public function linkedRows(Service $service, string $from, string $to, ?int $branchId, ?int $categoryId, ?int $groupId): array
    {
        $sessions = $this->links->sessions(fn (Builder $q) => self::eligibleSessions($q)
            ->whereBetween('date', [$from, $to])
            ->when($branchId, fn (Builder $q, int $id) => $q->where('branch_id', $id))
            ->when($categoryId, fn (Builder $q, int $id) => $q->includingCategory($id))
            ->when($groupId, fn (Builder $q, int $id) => $q->where('group_id', $id)));

        // Matches have no group: the group narrows sessions only.
        $games = $this->links->games(fn (Builder $q) => self::eligibleGames($q)
            ->whereBetween('date', [$from, $to])
            ->when($branchId, fn (Builder $q, int $id) => $q->whereHas('team', fn (Builder $team) => $team->where('branch_id', $id)))
            ->when($categoryId, fn (Builder $q, int $id) => $q->whereHas('team.categories', fn (Builder $c) => $c->where('categories.id', $id))));

        $items = [
            // A session of several categories (pivot) and a team of several categories
            // both get the scope's category when there is one.
            ...$sessions->map(fn (array $session) => $categoryId ? array_replace($session, ['category_id' => $categoryId]) : $session)->all(),
            ...$games->map(fn (array $game) => $categoryId ? array_replace($game, ['category_id' => $categoryId]) : $game)->all(),
        ];
        // Stable sort: on a shared day, sessions stay before matches.
        usort($items, fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        $logged = $this->loggedLinks($service);

        return array_map(fn (array $item) => [
            'key' => $item['type'].':'.$item['id'],
            'date' => $item['date'],
            'linked_type' => $item['type'],
            'linked_id' => $item['id'],
            'label' => $item['label'],
            'branch_id' => $item['branch_id'],
            'category_id' => $item['category_id'],
            'group_id' => $item['group_id'],
            'logged' => isset($logged[$item['type'].':'.$item['id']]),
        ], array_slice($items, 0, self::MAX_PREVIEW + 1));
    }

    /** @return list<array<string, mixed>> one unlinked row per ticked weekday, tagged as a new trip is (Service::prefillTags) */
    public function weekdayRows(Service $service, string $from, string $to, array $weekdays): array
    {
        $logged = $this->loggedDates($service);
        $tags = $service->prefillTags();

        return array_map(fn (string $date) => [
            'key' => 'date:'.$date,
            'date' => $date,
            'linked_type' => null,
            'linked_id' => null,
            'label' => '',
            'branch_id' => $tags['branch_id'],
            'category_id' => $tags['category_id'],
            'group_id' => $tags['group_id'],
            'logged' => isset($logged[$date]),
        ], self::dates($from, $to, $weekdays));
    }

    /**
     * Saves the ticked rows in one transaction. Every row is re-checked:
     * - a linked row needs a still-eligible session or match, and takes its date;
     * - an unlinked row must fall inside [$from, $to];
     * - a row already logged, or repeated in the request, is skipped.
     * The unique index service_trips_link_unique is the last guard: a clash throws
     * UniqueConstraintViolationException and nothing is saved.
     *
     * @param  list<array<string, mixed>>  $rows  validated rows (linked_type, linked_id, date, tags, note, price)
     * @return array{created: int, skipped: int}
     */
    public function save(Service $service, array $rows, User $by, bool $money, ?string $from = null, ?string $to = null): array
    {
        return DB::transaction(function () use ($service, $rows, $by, $money, $from, $to) {
            // Two bulk saves on one service queue up (MySQL); SQLite ignores the lock.
            Service::query()->whereKey($service->id)->lockForUpdate()->first();

            $ids = fn (string $type) => collect($rows)->where('linked_type', $type)->pluck('linked_id')
                ->map(fn ($id) => (int) $id)->unique()->values()->all();
            // The real dates of the items still eligible; the row's own date is not trusted.
            $itemDates = [
                'training_session' => self::eligibleSessions(TrainingSession::query())->whereIn('id', $ids('training_session'))->pluck('date', 'id')->all(),
                'game' => self::eligibleGames(Game::query())->whereIn('id', $ids('game'))->pluck('date', 'id')->all(),
            ];
            $takenLinks = $this->loggedLinks($service);
            $takenDates = $this->loggedDates($service);
            $created = 0;

            foreach ($rows as $row) {
                $type = $row['linked_type'] ?? null;
                if ($type !== null) {
                    $id = (int) $row['linked_id'];
                    $date = $itemDates[$type][$id] ?? null;
                    if ($date === null || isset($takenLinks["{$type}:{$id}"])) {
                        continue;
                    }
                    $takenLinks["{$type}:{$id}"] = true;
                } else {
                    $id = null;
                    $date = (string) $row['date'];
                    // An unlinked row outside the listed period is not one the user was shown.
                    if (($from !== null && $date < $from) || ($to !== null && $date > $to) || isset($takenDates[$date])) {
                        continue;
                    }
                    $takenDates[$date] = true;
                }

                $service->trips()->create([
                    'date' => $date,
                    // Money gate: without Finance → view the sent price is ignored.
                    'price' => $money ? $row['price'] : $service->default_price,
                    'linked_type' => $type,
                    'linked_id' => $id,
                    'branch_id' => $row['branch_id'] ?? null,
                    'category_id' => $row['category_id'] ?? null,
                    'group_id' => $row['group_id'] ?? null,
                    'note' => $row['note'] ?? null,
                    'created_by' => $by->id,
                ]);
                $created++;
            }

            return ['created' => $created, 'skipped' => count($rows) - $created];
        });
    }

    /**
     * The days from $from to $to (both included) whose ISO weekday
     * (1 = Monday … 7 = Sunday) is ticked. Never walks more than MAX_DAYS.
     *
     * @param  list<int|string>  $weekdays
     * @return list<string>
     */
    public static function dates(string $from, string $to, array $weekdays): array
    {
        $ticked = array_flip(array_map('intval', $weekdays));
        $dates = [];
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');

        for ($i = 0; $i < self::MAX_DAYS && $day->toDateString() <= $to; $i++, $day = $day->addDay()) {
            if (isset($ticked[$day->dayOfWeekIso])) {
                $dates[] = $day->toDateString();
            }
        }

        return $dates;
    }

    private static function eligibleSessions(Builder $query): Builder
    {
        return $query->where('state', SessionState::Held->value);
    }

    private static function eligibleGames(Builder $query): Builder
    {
        return $query->whereIn('side', self::GAME_SIDES)->whereNotIn('status', self::GAME_LEFT_OUT);
    }

    /** @return array<string, true> "type:id" of every session or match this service already logged */
    private function loggedLinks(Service $service): array
    {
        return $service->trips()->whereIn('linked_type', self::LINK_TYPES)->get(['linked_type', 'linked_id'])
            ->mapWithKeys(fn (ServiceTrip $trip) => [$trip->linked_type.':'.$trip->linked_id => true])
            ->all();
    }

    /** @return array<string, true> dates that already have an unlinked trip of this service */
    private function loggedDates(Service $service): array
    {
        return $service->trips()->whereNull('linked_type')->pluck('date')
            ->mapWithKeys(fn (string $date) => [$date => true])
            ->all();
    }
}
