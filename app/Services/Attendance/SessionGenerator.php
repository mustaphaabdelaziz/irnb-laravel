<?php

namespace App\Services\Attendance;

use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\ClubClosure;
use App\Models\TrainingSchedule;
use App\Models\TrainingSession;
use App\Services\Coaches\SlotCoaches;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns a category's weekly schedule into planned sessions, one month at a
 * time. Each session takes its schedule's branch and training group; moved,
 * joint and deleted slots only block the same branch. Called whenever a month
 * is opened (the desktop app has no reliable scheduler), so it must be
 * idempotent: the unique (branch, category, date, start) key ignores slots
 * that already exist, including cancelled ones, and dates whose sessions were
 * moved away from are never regenerated. A slot the category already attends
 * through another category's joint pre-season session is left free too, and
 * so is a regular slot deleted for good (deleted_session_slots). A session it
 * inserts gets its slot's coaches (SlotCoaches::copy); sessions that already
 * exist are left alone.
 *
 * A generated month is marked (GenerationMarks) and skipped until one of its
 * inputs changes, so opening the calendar again only reads.
 */
final class SessionGenerator
{
    public function __construct(private readonly SlotCoaches $slotCoaches = new SlotCoaches) {}

    /**
     * Tries for a generation transaction that hits a deadlock (two requests
     * generating overlapping months on MySQL). Laravel retries only at the
     * outermost transaction: a nested one rethrows the deadlock to it.
     */
    private const DEADLOCK_ATTEMPTS = 3;

    /** Generates one category's month, unless it is marked as generated from the current inputs. */
    public function forMonth(int $categoryId, int $year, int $month): int
    {
        $first = CarbonImmutable::create($year, $month, 1);
        if (GenerationMarks::has($categoryId, $first->format('Y-m'))) {
            return 0;
        }

        $version = GenerationMarks::version(); // before reading any input
        $from = $first->toDateString();
        $to = $first->endOfMonth()->toDateString();

        $schedules = TrainingSchedule::where('category_id', $categoryId)
            ->where('valid_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))
            ->orderBy('id')
            ->get();

        if ($schedules->isEmpty()) {
            return 0;
        }

        $closures = ClubClosure::where('start_date', '<=', $to)->where('end_date', '>=', $from)->get(['start_date', 'end_date']);

        return $this->generate($categoryId, $first, $schedules, $closures, $version);
    }

    /**
     * Generates every category's months touched by [from, to] ('Y-m-d') that
     * are not marked yet. Schedules, marks and closures are read once for the
     * whole range; with every month marked this only reads.
     */
    public function forRange(string $from, string $to): void
    {
        $months = GenerationMarks::months($from, $to);
        $firstMonth = $months[0];
        $lastMonth = $months[count($months) - 1];
        $rangeFrom = $firstMonth.'-01';
        $rangeTo = CarbonImmutable::createFromFormat('!Y-m-d', $lastMonth.'-01')->endOfMonth()->toDateString();

        $version = GenerationMarks::version(); // before reading any input
        $schedules = TrainingSchedule::where('valid_from', '<=', $rangeTo)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $rangeFrom))
            ->orderBy('category_id')->orderBy('id')
            ->get()
            ->groupBy('category_id');

        if ($schedules->isEmpty()) {
            return;
        }

        $marked = GenerationMarks::marked($schedules->keys()->map(fn ($id) => (int) $id)->all(), $firstMonth, $lastMonth);
        $pending = [];
        foreach ($months as $month) {
            $first = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01');
            $monthFrom = $first->toDateString();
            $monthTo = $first->endOfMonth()->toDateString();

            foreach ($schedules as $categoryId => $categorySchedules) {
                if (isset($marked["{$categoryId}:{$month}"])) {
                    continue;
                }
                $active = $categorySchedules
                    ->filter(fn (TrainingSchedule $s) => $s->valid_from <= $monthTo && ($s->valid_to === null || $s->valid_to >= $monthFrom))
                    ->values();
                if ($active->isNotEmpty()) {
                    $pending[] = [(int) $categoryId, $first, $active];
                }
            }
        }

        if ($pending === []) {
            return;
        }

        $closures = ClubClosure::where('start_date', '<=', $rangeTo)->where('end_date', '>=', $rangeFrom)->get(['start_date', 'end_date']);

        // The outermost transaction here: a deadlock inside generate()'s own
        // (nested) transaction is rethrown up to this one, which retries the
        // whole range. Each retry is idempotent (insertOrIgnore, link only
        // what is unlinked, mark only at the captured version).
        DB::transaction(function () use ($pending, $closures, $version) {
            foreach ($pending as [$categoryId, $first, $active]) {
                $this->generate($categoryId, $first, $active, $closures, $version);
            }
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * @param  Collection<int, TrainingSchedule>  $schedules  the category's schedules valid in the month
     * @param  Collection<int, ClubClosure>  $closures  at least every closure overlapping the month
     * @param  int  $version  GenerationMarks::version() read before the inputs
     */
    private function generate(int $categoryId, CarbonImmutable $first, Collection $schedules, Collection $closures, int $version): int
    {
        $from = $first->toDateString();
        $to = $first->endOfMonth()->toDateString();

        // Only a moved regular session stands for its old slot; a hand-added one never held it.
        $moved = TrainingSession::where('category_id', $categoryId)
            ->where('kind', SessionKind::Regular->value)
            ->whereNotNull('moved_from')
            ->whereBetween('moved_from', [$from, $to])
            ->get(['branch_id', 'moved_from'])
            ->mapWithKeys(fn (TrainingSession $s) => [self::slotKey($s->branch_id, $s->moved_from) => true]);

        $joint = DB::table('training_sessions')
            ->join('training_session_category', 'training_session_category.training_session_id', '=', 'training_sessions.id')
            ->where('training_session_category.category_id', $categoryId)
            ->where('training_sessions.category_id', '!=', $categoryId)
            ->whereBetween('training_sessions.date', [$from, $to])
            ->get(['training_sessions.branch_id', 'training_sessions.date', 'training_sessions.start_time'])
            ->mapWithKeys(fn ($s) => [self::slotKey($s->branch_id, "{$s->date} {$s->start_time}") => true]);

        $deleted = DB::table('deleted_session_slots')
            ->where('category_id', $categoryId)
            ->whereBetween('date', [$from, $to])
            ->get(['branch_id', 'date', 'start_time'])
            ->mapWithKeys(fn ($s) => [self::slotKey($s->branch_id, "{$s->date} {$s->start_time}") => true]);

        $now = now();
        $rows = [];

        for ($day = $first; $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();

            if ($closures->contains(fn (ClubClosure $c) => $c->start_date <= $date && $c->end_date >= $date)) {
                continue;
            }

            foreach ($schedules as $schedule) {
                $slot = "{$date} {$schedule->start_time}";
                if ($schedule->weekday !== $day->dayOfWeekIso
                    || $schedule->valid_from > $date
                    || ($schedule->valid_to !== null && $schedule->valid_to < $date)
                    || isset($moved[self::slotKey($schedule->branch_id, $date)])
                    || isset($joint[self::slotKey($schedule->branch_id, $slot)])
                    || isset($deleted[self::slotKey($schedule->branch_id, $slot)])) {
                    continue;
                }

                $rows[] = [
                    'branch_id' => $schedule->branch_id,
                    'category_id' => $categoryId,
                    'group_id' => $schedule->group_id,
                    'schedule_id' => $schedule->id,
                    'date' => $date,
                    'start_time' => $schedule->start_time,
                    'end_time' => $schedule->end_time,
                    'kind' => SessionKind::Regular->value,
                    'state' => SessionState::Planned->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return DB::transaction(function () use ($rows, $categoryId, $first, $from, $to, $version) {
            // insertOrIgnore returns no ids: the sessions it created are this category's
            // generated sessions of the month above the highest id read before it.
            $lastId = (int) DB::table('training_sessions')->max('id');
            $inserted = $rows === [] ? 0 : DB::table('training_sessions')->insertOrIgnore($rows);
            if ($inserted > 0) {
                $this->slotCoaches->copy(DB::table('training_sessions')
                    ->where('id', '>', $lastId)
                    ->where('category_id', $categoryId)
                    ->whereBetween('date', [$from, $to])
                    ->whereNotNull('schedule_id')
                    ->pluck('id')->map(fn ($id) => (int) $id)->all());
            }

            // insertOrIgnore returns no ids, and a prior call may have inserted
            // sessions but been interrupted before linking them: link every
            // session of this category and month that has no pivot row yet, in
            // one insert-select. insertOrIgnoreUsing tolerates a concurrent
            // request linking the same session first.
            DB::table('training_session_category')->insertOrIgnoreUsing(
                ['training_session_id', 'category_id'],
                DB::table('training_sessions as s')
                    ->select('s.id', 's.category_id')
                    ->where('s.category_id', $categoryId)
                    ->whereBetween('s.date', [$from, $to])
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                        ->from('training_session_category as p')
                        ->whereColumn('p.training_session_id', 's.id')
                        ->whereColumn('p.category_id', 's.category_id')),
            );

            // Not marked if an input changed since $version: the next view generates again.
            GenerationMarks::mark($categoryId, $first->format('Y-m'), $version);

            return $inserted;
        }, self::DEADLOCK_ATTEMPTS); // outermost when called from forMonth(); nested (attempts unused) from forRange()
    }

    /** A slot of one branch (0 = the whole club), the way the unique key's branch_key sees it. */
    private static function slotKey(int|string|null $branchId, string $slot): string
    {
        return ((int) $branchId).'|'.$slot;
    }
}
