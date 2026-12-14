<?php

namespace App\Reports\Attendance;

use App\Enums\CoachPresence;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Reports\Column;
use App\Reports\Filter;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Support\CategoryLabels;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Training sessions of a period: held, cancelled or still planned, with the
 * coaches of the session (its coach lines; for an old session without lines,
 * the name typed on it) and how many players were marked. A
 * scheduled session says nothing about attendance until it is marked.
 */
class SessionsOverview extends Report
{
    public function key(): string
    {
        return 'sessions';
    }

    public function category(): string
    {
        return 'attendance';
    }

    public function module(): string
    {
        return 'attendance';
    }

    public function icon(): string
    {
        return 'calendar';
    }

    public function filters(): array
    {
        return [
            Filter::date('from', 'reports.filter.from'),
            Filter::date('to', 'reports.filter.to'),
            Filter::select('branch_id', 'reports.filter.branch', Branch::orderBy('name')->get()
                ->map(fn (Branch $b) => ['value' => $b->id, 'label' => $b->localized_name])->all()),
            Filter::multi('category_id', 'col.category', CategoryLabels::make()->options()),
            Filter::multi('state', 'col.status', array_map(
                fn (string $s) => ['value' => $s, 'label' => UiLang::get('att.state.'.$s)], SessionState::values())),
            Filter::multi('kind', 'col.type', array_map(
                fn (string $k) => ['value' => $k, 'label' => UiLang::get('att.kind.'.$k)], SessionKind::values())),
            Filter::multi('coach', 'reports.col.coach', $this->coachOptions()),
        ];
    }

    public function columns(): array
    {
        return [
            new Column('date', 'col.date', Column::DATE),
            new Column('time', 'reports.col.time'),
            new Column('branch', 'reports.filter.branch'),
            new Column('category', 'col.category'),
            new Column('kind', 'col.type'),
            new Column('state', 'col.status'),
            new Column('coach', 'reports.col.coach'),
            new Column('marked', 'reports.col.players_marked', Column::NUMBER),
        ];
    }

    public function sortable(): array
    {
        return ['date' => 'training_sessions.date', 'marked' => 'attendances_count'];
    }

    public function defaultSort(): array
    {
        return ['date', 'desc'];
    }

    public function rows(ReportFilters $filters): Builder
    {
        return $this->base($filters)->with(['branch', 'category', 'categories', 'coachLines.coach:id,name'])->withCount('attendances');
    }

    /** @param TrainingSession $record */
    public function row(mixed $record): array
    {
        $categories = $record->categories->isNotEmpty() ? $record->categories : collect([$record->category])->filter();

        return [
            'date' => substr((string) $record->date, 0, 10),
            'time' => trim(substr((string) $record->start_time, 0, 5).'–'.substr((string) $record->end_time, 0, 5), '–'),
            'branch' => $record->branch?->localized_name,
            'category' => $categories->map(fn (Category $c) => $c->localized_name)->implode(', '),
            'kind' => $record->kind ? UiLang::get('att.kind.'.$record->kind->value) : null,
            'state' => $record->state ? UiLang::get('att.state.'.$record->state->value) : null,
            'coach' => $record->coachLines->isNotEmpty()
                ? $record->coachLines->reject(fn (SessionCoach $l) => $l->presence === CoachPresence::Absent)
                    ->map(fn (SessionCoach $l) => $l->coach?->name)->filter()->implode(', ')
                : $record->coach,
            'marked' => (int) $record->attendances_count,
        ];
    }

    public function summary(ReportFilters $filters): array
    {
        $byState = $this->base($filters)->toBase()->groupBy('training_sessions.state')
            ->selectRaw('training_sessions.state as s, COUNT(*) as c')->pluck('c', 's');

        return [
            ['label' => 'att.stats.held_sessions', 'value' => (int) ($byState['held'] ?? 0), 'format' => 'number'],
            ['label' => 'att.stats.cancelled_sessions', 'value' => (int) ($byState['cancelled'] ?? 0), 'format' => 'number'],
            ['label' => 'reports.kpi.planned_sessions', 'value' => (int) ($byState['planned'] ?? 0), 'format' => 'number'],
        ];
    }

    public function charts(ReportFilters $filters): array
    {
        $held = $this->base($filters)->where('training_sessions.state', SessionState::Held->value);
        $byCoach = DB::table('session_coaches')
            ->join('coaches', 'coaches.id', '=', 'session_coaches.coach_id')
            ->whereIn('session_coaches.training_session_id', (clone $held)->select('training_sessions.id'))
            ->where('session_coaches.presence', CoachPresence::Present->value)
            ->groupBy('coaches.id', 'coaches.name')
            ->selectRaw('coaches.id as id, coaches.name as c, COUNT(*) as n')->get()
            ->map(fn ($r) => ['key' => 'c'.$r->id, 'label' => $r->c, 'count' => (int) $r->n]);
        // Old sessions with no coach line: counted under the typed name.
        $byName = (clone $held)->toBase()
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('session_coaches')->whereColumn('session_coaches.training_session_id', 'training_sessions.id'))
            ->groupBy('training_sessions.coach')->selectRaw('training_sessions.coach as c, COUNT(*) as n')->get()
            ->map(fn ($r) => ['key' => 'n:'.($r->c ?? 'none'), 'label' => $r->c ?: UiLang::get('reports.none'), 'count' => (int) $r->n]);

        return [
            ['type' => 'bar', 'title' => 'reports.chart.held_by_coach', 'unit' => 'reports.kpi.sessions',
                'stats' => $byCoach->concat($byName)->sortByDesc('count')->values()->all()],
        ];
    }

    /** @return Builder<TrainingSession> */
    private function base(ReportFilters $filters): Builder
    {
        // Without a start date the overview opens with the current season.
        $from = $filters->get('from') ?? Season::current()->start()->toDateString();
        $query = TrainingSession::query()->whereDate('training_sessions.date', '>=', $from);

        if ($filters->filled('to')) {
            $query->whereDate('training_sessions.date', '<=', $filters->get('to'));
        }
        if ($filters->filled('branch_id')) {
            $query->where('training_sessions.branch_id', $filters->get('branch_id'));
        }
        // A pre-season session can take several categories (training_session_category).
        if ($filters->filled('category_id')) {
            $ids = $filters->get('category_id');
            $query->where(fn (Builder $q) => $q->whereIn('training_sessions.category_id', $ids)
                ->orWhereIn('training_sessions.id', DB::table('training_session_category')->whereIn('category_id', $ids)->select('training_session_id')));
        }
        foreach (['state', 'kind'] as $column) {
            if ($filters->filled($column)) {
                $query->whereIn('training_sessions.'.$column, $filters->get($column));
            }
        }
        // A coach (c{id}: any line of the session) or a typed name (n:{name}: sessions without coach lines).
        if ($filters->filled('coach')) {
            $values = array_map('strval', (array) $filters->get('coach'));
            $ids = array_values(array_map(fn (string $v) => (int) substr($v, 1), array_filter($values, fn (string $v) => str_starts_with($v, 'c'))));
            $names = array_values(array_map(fn (string $v) => substr($v, 2), array_filter($values, fn (string $v) => str_starts_with($v, 'n:'))));
            $query->where(function (Builder $q) use ($ids, $names) {
                if ($ids !== []) {
                    $q->orWhereIn('training_sessions.id', DB::table('session_coaches')->whereIn('coach_id', $ids)->select('training_session_id'));
                }
                if ($names !== []) {
                    $q->orWhere(fn (Builder $n) => $n->whereIn('training_sessions.coach', $names)->whereDoesntHave('coachLines'));
                }
            });
        }

        return $query;
    }

    /** @return list<array{value: string, label: string}> coaches with any session line, then names typed on sessions without lines */
    private function coachOptions(): array
    {
        $coaches = Coach::query()->whereIn('id', DB::table('session_coaches')->select('coach_id'))->orderBy('name')->get(['id', 'name'])
            ->map(fn (Coach $c) => ['value' => 'c'.$c->id, 'label' => $c->name]);
        $names = TrainingSession::query()->whereNotNull('coach')->where('coach', '!=', '')->whereDoesntHave('coachLines')
            ->distinct()->orderBy('coach')->pluck('coach')
            ->map(fn (string $n) => ['value' => 'n:'.$n, 'label' => $n]);

        return $coaches->concat($names)->values()->all();
    }
}
