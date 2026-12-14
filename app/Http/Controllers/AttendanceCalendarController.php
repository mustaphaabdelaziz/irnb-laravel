<?php

namespace App\Http\Controllers;

use App\Enums\SessionKind;
use App\Models\Category;
use App\Models\Coach;
use App\Models\PlayerStatus;
use App\Models\TrainingGroup;
use App\Models\TrainingSchedule;
use App\Services\Attendance\AttendanceStatusCatalog;
use App\Services\Attendance\BranchChoice;
use App\Services\Attendance\CalendarFeed;
use App\Services\Attendance\PreseasonProgress;
use App\Services\Attendance\SessionGenerator;
use App\Support\AttendanceSettings;
use App\Support\CategoryOwnership;
use App\Support\UiLang;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The attendance calendar: one route (`attendance.index`, gated as view by
 * its name) with a `view` query parameter. Month shows one category; the
 * other views show every category and first generate the shown range for
 * all of them (the generator is idempotent, and skips months already
 * generated from the current inputs). Every view shows one branch (see BranchChoice).
 */
class AttendanceCalendarController extends Controller
{
    public const VIEWS = ['month', 'week', 'agenda', 'timeline'];

    /** The timeline grows one month at a time up to this many months. */
    public const TIMELINE_MAX_MONTHS = 12;

    /**
     * The props each view method returns, besides `view` (Index.vue's
     * VIEW_PROPS lists the same keys).
     */
    private const VIEW_PROPS = [
        'month' => ['categoryId', 'month', 'sessions', 'preseason', 'hasSchedule', 'branchId'],
        'week' => ['categoryId', 'month', 'week', 'sessions', 'branchId'],
        'agenda' => ['categoryId', 'month', 'sessions', 'branchId'],
        'timeline' => ['categoryId', 'kind', 'month', 'from', 'to', 'events', 'branchId'],
    ];

    public function __construct(
        private readonly SessionGenerator $generator,
        private readonly CalendarFeed $feed,
        private readonly PreseasonProgress $preseason,
    ) {}

    public function index(Request $request): Response
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m'],
            'to' => ['nullable', 'date_format:Y-m'],
            'kind' => ['nullable', Rule::enum(SessionKind::class)],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $data['branch_id'] = BranchChoice::resolve($request, $data['branch_id'] ?? null);
        // A category left in the URL from another branch would show an empty month.
        if (CategoryOwnership::outside($data['category_id'] ?? null, array_filter([$data['branch_id']]))) {
            unset($data['category_id']);
        }
        $view = $data['view'] ?? 'month';
        // Lazy, so a partial reload while navigating a view skips them (see Index.vue).
        $list = null;
        $categories = function () use (&$list): Collection {
            return $list ??= Category::orderBy('id')->get()
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->localized_name, 'branch_id' => $c->branch_id, 'is_active' => $c->is_active])->values();
        };

        // The view's props are computed together (generation first) on the
        // first one resolved, and only if one is asked for: a partial reload
        // of other props (the add-session dialog's roster) generates nothing.
        $computed = null;
        $compute = function () use (&$computed, $view, $data, $categories): array {
            return $computed ??= match ($view) {
                'week' => $this->week($data),
                'agenda' => $this->agenda($data),
                'timeline' => $this->timeline($data),
                default => $this->month($data, $categories),
            };
        };
        $props = [];
        foreach (self::VIEW_PROPS[$view] as $key) {
            $props[$key] = fn () => $compute()[$key];
        }

        return Inertia::render('Attendance/Index', [
            'view' => $view,
            'categories' => $categories,
            // The branch switch; lazy like `categories`.
            'branches' => fn () => BranchChoice::options(),
            'attendanceCodes' => fn () => app(AttendanceStatusCatalog::class)->codes(),
            // The add-session dialog's roster checkboxes, pre-checked with the settings' default
            // set: optional, fetched only when the dialog first opens (see Index.vue openCreate()).
            'playerStatuses' => Inertia::optional(fn () => PlayerStatus::options()),
            'rosterStatusIds' => Inertia::optional(fn () => AttendanceSettings::rosterStatusIds()),
            // The add-session dialog's Group select: optional too, fetched with the two above.
            'groups' => Inertia::optional(fn () => TrainingGroup::options()),
            // The add-session dialog's coaches picker: optional too, fetched with the three above.
            'coachOptions' => Inertia::optional(fn () => Coach::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'kind'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => UiLang::get('coach.kind.'.$c->kind->value)])->values()),
            ...$props,
        ]);
    }

    /** One category's month. Opening it generates its planned sessions. */
    private function month(array $data, Closure $categories): array
    {
        $categoryId = isset($data['category_id']) ? (int) $data['category_id'] : $this->firstOfBranch($categories(), $data['branch_id']);
        $anchor = $this->monthAnchor($data);
        $props = ['categoryId' => $categoryId, 'month' => $anchor->format('Y-m'), 'sessions' => [], 'preseason' => null, 'hasSchedule' => false, 'branchId' => $data['branch_id']];

        if ($categoryId === null) {
            return $props;
        }

        $this->generator->forMonth($categoryId, $anchor->year, $anchor->month);

        return [
            ...$props,
            'sessions' => $this->feed->sessions($anchor->toDateString(), $anchor->endOfMonth()->toDateString(), $categoryId, null, $data['branch_id']),
            'preseason' => $this->preseason->forCategory($categoryId, $anchor, $data['branch_id']),
            'hasSchedule' => TrainingSchedule::where('category_id', $categoryId)->when($data['branch_id'] !== null, fn ($q) => $q->where('branch_id', $data['branch_id']))->exists(),
        ];
    }

    /** Monday to Sunday around `date`, every category. */
    private function week(array $data): array
    {
        $day = isset($data['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $data['date']) : $this->defaultDay($data);
        $start = $day->subDays($day->dayOfWeekIso - 1);
        $end = $start->addDays(6);
        $this->feed->generateAll($start->toDateString(), $end->toDateString());

        return [
            'categoryId' => $this->categoryFilter($data),
            'month' => $start->format('Y-m'),
            'week' => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'sessions' => $this->feed->sessions($start->toDateString(), $end->toDateString(), branchId: $data['branch_id']),
            'branchId' => $data['branch_id'],
        ];
    }

    /** The month as a chronological list, every category or those including the filter. */
    private function agenda(array $data): array
    {
        $anchor = $this->monthAnchor($data);
        $from = $anchor->toDateString();
        $to = $anchor->endOfMonth()->toDateString();
        $this->feed->generateAll($from, $to);
        $categoryId = $this->categoryFilter($data);

        return [
            'categoryId' => $categoryId,
            'month' => $anchor->format('Y-m'),
            'sessions' => $this->feed->sessions($from, $to, $categoryId, branchId: $data['branch_id']),
            'branchId' => $data['branch_id'],
        ];
    }

    /**
     * Months `from`..`to` (default: `month`, else the current one) as one
     * chronological list of sessions, closures and pre-season milestones.
     */
    private function timeline(array $data): array
    {
        $to = CarbonImmutable::createFromFormat('!Y-m', $data['to'] ?? $data['month'] ?? now()->format('Y-m'));
        $from = isset($data['from']) ? CarbonImmutable::createFromFormat('!Y-m', $data['from']) : $to;
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        if (($to->year - $from->year) * 12 + $to->month - $from->month >= self::TIMELINE_MAX_MONTHS) {
            $from = $to->subMonths(self::TIMELINE_MAX_MONTHS - 1);
        }

        $fromDate = $from->toDateString();
        $toDate = $to->endOfMonth()->toDateString();
        $this->feed->generateAll($fromDate, $toDate);
        $categoryId = $this->categoryFilter($data);
        $kind = $data['kind'] ?? null;

        return [
            'categoryId' => $categoryId,
            'kind' => $kind,
            'month' => $to->format('Y-m'),
            'from' => $from->format('Y-m'),
            'to' => $to->format('Y-m'),
            'events' => $this->feed->timeline($fromDate, $toDate, $categoryId, $kind, $data['branch_id']),
            'branchId' => $data['branch_id'],
        ];
    }

    /** The default: the branch's first active category. A club with no branches takes the first of all. */
    private function firstOfBranch(Collection $categories, ?int $branchId): ?int
    {
        return $categories->first(fn (array $c) => $c['is_active']
            && ($branchId === null || $c['branch_id'] === null || (int) $c['branch_id'] === $branchId))['id'] ?? null;
    }

    private function monthAnchor(array $data): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $data['month'] ?? now()->format('Y-m'));
    }

    /** Today when no month is given or it is the current one, else that month's first day. */
    private function defaultDay(array $data): CarbonImmutable
    {
        $month = $data['month'] ?? null;

        return $month === null || $month === now()->format('Y-m')
            ? CarbonImmutable::createFromFormat('!Y-m-d', now()->toDateString())
            : CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01');
    }

    /** Views other than month show every category unless one is picked. */
    private function categoryFilter(array $data): ?int
    {
        return isset($data['category_id']) ? (int) $data['category_id'] : null;
    }
}
