<?php

namespace App\Http\Controllers;

use App\Models\BoardCommittee;
use App\Models\BoardMeeting;
use App\Models\BoardMember;
use App\Models\BoardRole;
use App\Models\BoardTask;
use App\Models\BoardTerm;
use App\Models\MeetingAttendance;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Support\Export;
use App\Support\Money;
use App\Support\UiLang;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class BoardController extends Controller
{
    public function index(): Response
    {
        $tasks = BoardTask::query();
        $currentTerm = BoardTerm::current();

        // Meetings/tasks scoped to the current term's date window when it has one.
        $termMeetings = BoardMeeting::query();
        if ($currentTerm?->start_date) {
            $termMeetings->where('meeting_date', '>=', $currentTerm->start_date);
            if ($currentTerm->end_date) {
                $termMeetings->where('meeting_date', '<=', $currentTerm->end_date->copy()->endOfDay());
            }
        }

        return Inertia::render('Board/Index', [
            'roleLabels' => $this->roleLabels(),
            'stats' => [
                'members' => BoardMember::inCurrentTerm()->where('status', 'active')->count(),
                'meetings_held' => BoardMeeting::where('status', 'held')->count(),
                // A cancelled meeting never took place, so it is not part of the term's total.
                'meetings_total' => (clone $termMeetings)->where('status', '!=', 'cancelled')->count(),
                'tasks_open' => (clone $tasks)->whereIn('status', ['not_started', 'in_progress'])->count(),
                'tasks_completed' => (clone $tasks)->where('status', 'completed')->count(),
                'tasks_total' => (clone $tasks)->count(),
                'tasks_overdue' => (clone $tasks)->whereIn('status', ['not_started', 'in_progress'])
                    ->whereNotNull('due_date')->whereDate('due_date', '<', now())->count(),
            ],
            'currentTerm' => $currentTerm,
            'upcomingMeetings' => BoardMeeting::where('status', 'scheduled')
                ->where('meeting_date', '>=', now()->startOfDay())
                ->orderBy('meeting_date')->limit(5)->get(),
            'recentTasks' => BoardTask::with('member:id,name')
                ->whereIn('status', ['not_started', 'in_progress'])
                ->orderByRaw('due_date is null, due_date asc')->limit(6)->get(),
            'membersByRole' => BoardMember::inCurrentTerm()->where('status', 'active')
                ->withPlayer()
                ->with('roleModel:id,name,sort_order')
                ->get()
                ->sortBy(fn (BoardMember $m) => [$m->roleModel?->sort_order ?? 99, $m->sort_order])
                ->values(),
        ]);
    }

    /**
     * Month calendar of board meetings (clickable + createable), plus read-only
     * markers for board-task due dates and unpaid subscription due dates (money:
     * only with Finance → view, else none are sent at all). The
     * grid shows the queried month padded by a week each side so leading/trailing
     * cells are populated; `?month=YYYY-MM` drives prev/next navigation.
     */
    public function calendar(Request $request): Response
    {
        $anchor = $request->query('month')
            ? Carbon::createFromFormat('Y-m', $request->query('month'))->startOfMonth()
            : Carbon::now()->startOfMonth();

        $from = $anchor->copy()->subDays(7)->startOfDay();
        $to = $anchor->copy()->endOfMonth()->addDays(7)->endOfDay();

        $meetings = BoardMeeting::whereBetween('meeting_date', [$from, $to])
            ->orderBy('meeting_date')
            ->get(['id', 'title', 'meeting_date', 'type', 'status'])
            ->map(fn (BoardMeeting $m) => [
                'kind' => 'meeting',
                'id' => $m->id,
                'title' => $m->title,
                'date' => $m->meeting_date->toDateString(),
                'time' => $m->meeting_date->format('H:i'),
                'status' => $m->status,
                'type' => $m->type,
            ]);

        $tasks = BoardTask::whereNotNull('due_date')
            ->whereBetween('due_date', [$from->toDateString(), $to->toDateString()])
            ->with('member:id,name')
            ->get(['id', 'title', 'due_date', 'status', 'board_member_id'])
            ->map(fn (BoardTask $t) => [
                'kind' => 'task',
                'id' => $t->id,
                'title' => $t->title,
                'date' => $t->due_date->toDateString(),
                'status' => $t->status,
                'assignee' => $t->member?->name,
            ]);

        $money = Money::canSee($request->user());
        $subscriptions = ! $money ? collect() : PlayerSubscription::whereNotNull('due_date')
            ->whereBetween('due_date', [$from->toDateString(), $to->toDateString()])
            ->with('player:id,'.implode(',', Player::NAME_COLUMNS))
            ->get()
            ->filter(fn (PlayerSubscription $s) => $s->payment_status !== 'paid')
            ->map(fn (PlayerSubscription $s) => [
                'kind' => 'subscription',
                'id' => $s->id,
                'title' => $s->player?->fullname ?: 'Subscription',
                'date' => $s->due_date->toDateString(),
                'amount' => (float) $s->remaining_amount,
            ])->values();

        return Inertia::render('Board/Calendar', [
            'month' => $anchor->format('Y-m'),
            'events' => $meetings->concat($tasks)->concat($subscriptions)->values(),
            'showSubscriptions' => $money,
        ]);
    }

    public function members(Request $request): Response
    {
        $terms = BoardTerm::orderByDesc('is_current')->orderByDesc('start_date')->orderByDesc('id')->get();
        $currentTerm = $terms->firstWhere('is_current', true) ?? $terms->first();

        // Selected term (?term=id) drives which members show; default = current.
        $selectedTermId = $request->integer('term') ?: $currentTerm?->id;

        $members = BoardMember::withCount('tasks')
            ->withPlayer()
            ->with(['roleModel:id,name,level,sort_order', 'committees:id'])
            ->when($selectedTermId, fn ($q) => $q->where('board_term_id', $selectedTermId))
            ->orderBy('status')
            ->get()
            ->sortBy(fn (BoardMember $m) => [$m->status === 'active' ? 0 : 1, $m->roleModel?->sort_order ?? 99, $m->sort_order])
            ->values();

        $selectedTerm = $terms->firstWhere('id', $selectedTermId);
        $previous = $selectedTerm && $members->isEmpty() ? $selectedTerm->previous() : null;
        $previousCount = $previous?->members()->where('status', 'active')->count() ?? 0;

        return Inertia::render('Board/Members', [
            'members' => $members,
            'terms' => $terms,
            'roles' => BoardRole::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'label', 'level']),
            'committees' => BoardCommittee::orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'selectedTermId' => $selectedTermId,
            'previousTerm' => $previousCount ? ['id' => $previous->id, 'name' => $previous->name, 'count' => $previousCount] : null,
            'players' => Player::where('archived', false)
                ->orderBy('lastname')->orderBy('firstname')
                ->get(['id', ...Player::NAME_COLUMNS, 'membership_id'])
                ->map(fn (Player $p) => [
                    'id' => $p->id,
                    'name' => $p->fullname,
                    'membership_id' => $p->membership_id,
                ]),
        ]);
    }

    public function meetings(Request $request): Response
    {
        $status = in_array($request->query('status'), ['scheduled', 'held', 'cancelled'], true)
            ? $request->query('status')
            : null;

        return Inertia::render('Board/Meetings', [
            'meetings' => BoardMeeting::withCount(['attendances as present_count' => fn ($q) => $q->where('status', 'present')])
                ->withCount('tasks')
                ->when($status, fn ($q) => $q->where('status', $status))
                ->orderByDesc('meeting_date')->get(),
            'filters' => ['status' => $status],
        ]);
    }

    public function meeting(BoardMeeting $meeting): Response
    {
        $meeting->load(['attendances.member', 'tasks.member', 'createdBy:id,name', 'cancelledBy:id,name']);
        $present = $meeting->attendances->whereNotNull('board_member_id')->keyBy('board_member_id');
        $recorded = $meeting->attendances->pluck('board_member_id')->filter()->all();
        $assigned = $meeting->tasks->pluck('board_member_id')->filter()->all();
        $current = fn ($q) => $q->inCurrentTerm()->where('status', 'active');
        // Attendance: someone in two terms has two rows; the recorded row wins.
        $leaveOut = fn (array $playerIds) => fn ($q) => $playerIds === [] ? $q : $q->where(
            fn ($w) => $w->whereNull('player_id')->orWhereNotIn('player_id', $playerIds)
        );
        $recordedPlayers = BoardMember::whereIn('id', $recorded)->whereNotNull('player_id')->pluck('player_id')->all();

        return Inertia::render('Board/Meeting', [
            'roleLabels' => $this->roleLabels(),
            'meeting' => $meeting,
            'members' => BoardMember::where(fn ($q) => $q->where($current)->where($leaveOut($recordedPlayers))->orWhereIn('id', $recorded))->orderBy('sort_order')->get()
                ->map(fn (BoardMember $m) => [
                    'id' => $m->id, 'name' => $m->name, 'role' => $m->role,
                    'attendance' => $present[$m->id]->status ?? null,
                ]),
            'allMembers' => BoardMember::where(fn ($q) => $q->where($current)->orWhere(fn ($w) => $this->assignedOnly($w, $assigned)))->orderBy('sort_order')->get(['id', 'name', 'role']),
            'removedAttendances' => $meeting->attendances->whereNull('board_member_id')->values()
                ->map(fn (MeetingAttendance $a) => ['id' => $a->id, 'name' => $a->member_name, 'role' => $a->member_role, 'status' => $a->status]),
        ]);
    }

    /**
     * Assigned rows kept in an assignee list: the current-term row of a person
     * wins, so an assigned row stays only when its player has no active
     * current-term row (rows without a player always stay).
     *
     * @param  array<int, int>  $assigned
     */
    private function assignedOnly($q, array $assigned)
    {
        return $q->whereIn('id', $assigned)->where(fn ($w) => $w->whereNull('player_id')->orWhereNotIn(
            'player_id',
            BoardMember::query()->inCurrentTerm()->where('status', 'active')->whereNotNull('player_id')->select('player_id')
        ));
    }

    public function tasks(): Response
    {
        $columns = ['not_started', 'in_progress', 'completed', 'cancelled'];
        $all = BoardTask::with(['member:id,name', 'meeting:id,title'])
            ->orderByRaw('due_date is null, due_date asc')->get();
        $assigned = $all->pluck('board_member_id')->filter()->unique();

        return Inertia::render('Board/Tasks', [
            'columns' => collect($columns)->mapWithKeys(fn ($c) => [$c => $all->where('status', $c)->values()]),
            'members' => BoardMember::where(fn ($q) => $q->where(fn ($w) => $w->inCurrentTerm()->where('status', 'active'))
                ->orWhere(fn ($w) => $this->assignedOnly($w, $assigned->all())))
                ->orderBy('sort_order')->get(['id', 'name', 'role']),
            'meetings' => BoardMeeting::orderByDesc('meeting_date')->limit(50)->get(['id', 'title', 'meeting_date']),
            'stats' => $this->taskStats($all),
        ]);
    }

    /**
     * Task evaluation metrics for the board Tasks page (Stats view).
     *
     * @param  Collection<int, BoardTask>  $all
     * @return array<string, mixed>
     */
    private function taskStats(Collection $all): array
    {
        $total = $all->count();
        $completed = $all->where('status', 'completed')->count();
        $active = $all->whereIn('status', ['not_started', 'in_progress']);
        $overdue = $active->filter(fn (BoardTask $t) => $t->due_date && $t->due_date->isPast())->count();

        // Per-member evaluation: assigned / completed / completion rate. Top 3 by completed.
        $memberEval = $all->whereNotNull('board_member_id')
            ->groupBy('board_member_id')
            ->map(function ($tasks) {
                $assigned = $tasks->count();
                $done = $tasks->where('status', 'completed')->count();

                return [
                    'name' => $tasks->first()->member?->name ?? '—',
                    'assigned' => $assigned,
                    'completed' => $done,
                    'in_progress' => $tasks->where('status', 'in_progress')->count(),
                    'rate' => $assigned ? (int) round($done / $assigned * 100) : 0,
                ];
            })
            ->sortByDesc('completed')
            ->sortByDesc('rate')
            ->values();

        // Completed-per-month for the current year, and completed-per-year (evaluation).
        $year = Carbon::now()->year;
        $monthly = array_fill(1, 12, 0);
        $yearly = [];
        foreach ($all->where('status', 'completed')->whereNotNull('completed_at') as $task) {
            $yr = (int) $task->completed_at->year;
            $yearly[$yr] = ($yearly[$yr] ?? 0) + 1;
            if ($yr === $year) {
                $monthly[(int) $task->completed_at->month]++;
            }
        }
        ksort($yearly);

        return [
            'total' => $total,
            'completed' => $completed,
            'inProgress' => $all->where('status', 'in_progress')->count(),
            'notStarted' => $all->where('status', 'not_started')->count(),
            'cancelled' => $all->where('status', 'cancelled')->count(),
            'overdue' => $overdue,
            'completionRate' => $total ? (int) round($completed / $total * 100) : 0,
            'avgProgress' => $total ? (int) round($all->avg('progress')) : 0,
            'byPriority' => collect(['high', 'medium', 'low'])
                ->map(fn ($p) => ['priority' => $p, 'count' => $all->where('priority', $p)->count()])
                ->filter(fn ($r) => $r['count'] > 0)->values(),
            'topMembers' => $memberEval->take(3),
            'memberCount' => $memberEval->count(),
            'monthly' => array_values($monthly),
            'currentYear' => $year,
            'yearly' => collect($yearly)->map(fn ($count, $yr) => ['year' => $yr, 'count' => $count])->values(),
        ];
    }

    /**
     * Role name => the label typed for it in settings. Pages show it before the
     * built-in translation, so a custom or relabelled role never shows its raw name.
     *
     * @return array<string, string>
     */
    private function roleLabels(): array
    {
        return BoardRole::whereNotNull('label')->where('label', '!=', '')->pluck('label', 'name')->all();
    }

    public function exportMembers(Request $request): SymfonyResponse
    {
        // Role mirrors roleLabel() in Board/Members.vue: the role's own label
        // when it has one (custom roles), else t(name). Status renders as t(code).
        $roleLabels = BoardRole::pluck('label', 'name');
        // Committees: "Finance (Head), Media (Member)".
        $committees = fn (BoardMember $m) => $m->committees
            ->map(fn (BoardCommittee $c) => $c->name.' ('.UiLang::get('board.position_short.'.$c->pivot->position).')')
            ->implode(', ') ?: null;
        $rows = BoardMember::withPlayer()->with('committees:id,name')->orderBy('sort_order')->get()->map(fn (BoardMember $m) => [
            $m->name, ($roleLabels[$m->role] ?? null) ?: self::codeLabel($m->role), $committees($m), $m->email, $m->phone !== null ? (string) $m->phone : null,
            $m->term_start, $m->term_end, self::codeLabel($m->status),
        ])->all();

        $headers = array_map(fn (string $key) => UiLang::get($key), [
            'col.name', 'col.role', 'col.committees', 'col.email', 'col.phone', 'col.term_start', 'col.term_end', 'col.status',
        ]);

        return Export::download(Export::format($request), 'board-members', $headers, $rows, UiLang::get('board_members', 'Board Members'));
    }

    public function exportTasks(Request $request): SymfonyResponse
    {
        // Priority and status render on the page as t(code) (Board/Tasks.vue).
        $rows = BoardTask::with(['member:id,name', 'meeting:id,title'])->orderByDesc('id')->get()->map(fn (BoardTask $t) => [
            $t->title, $t->member?->name, $t->meeting?->title, self::codeLabel($t->priority), self::codeLabel($t->status),
            (int) $t->progress, $t->due_date,
        ])->all();

        $headers = array_map(fn (string $key) => UiLang::get($key), [
            'col.title', 'col.assignee', 'col.meeting', 'col.priority', 'col.status', 'col.progress', 'col.due_date',
        ]);

        return Export::download(Export::format($request), 'board-tasks', $headers, $rows, UiLang::get('tasks', 'Board Tasks'));
    }

    private static function codeLabel(?string $code): ?string
    {
        return $code === null || $code === '' ? null : UiLang::get($code, $code);
    }
}
