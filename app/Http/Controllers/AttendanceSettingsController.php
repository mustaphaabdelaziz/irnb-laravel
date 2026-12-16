<?php

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Enums\CoachRole;
use App\Enums\SessionKind;
use App\Models\Attendance;
use App\Models\AttendanceCustomStatus;
use App\Models\Branch;
use App\Models\Category;
use App\Models\ClubClosure;
use App\Models\Coach;
use App\Models\PlayerStatus;
use App\Models\PreseasonTarget;
use App\Models\TrainingGroup;
use App\Models\TrainingSchedule;
use App\Models\TrainingSession;
use App\Services\Attendance\AttendanceCode;
use App\Services\Attendance\GroupBoard;
use App\Services\Coaches\SlotCoaches;
use App\Support\AttendanceSettings;
use App\Support\CategoryOwnership;
use App\Support\CoachMoney;
use App\Support\Season;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceSettingsController extends Controller
{
    public function index(Request $request, GroupBoard $board): Response
    {
        $money = CoachMoney::canSee($request->user());
        $current = Season::current();
        $groups = $board->build(now()->toDateString());

        return Inertia::render('Attendance/Settings', [
            'categories' => Category::orderBy('id')->get()
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->localized_name, 'branch_id' => $c->branch_id, 'is_active' => $c->is_active])->values(),
            'branches' => Branch::orderBy('id')->get()->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->localized_name])->values(),
            'schedules' => TrainingSchedule::with('coaches:id,name')
                ->orderBy('branch_id')->orderBy('category_id')->orderBy('weekday')->orderBy('start_time')
                ->get(['id', 'branch_id', 'category_id', 'group_id', 'weekday', 'start_time', 'end_time', 'valid_from', 'valid_to'])
                ->map(fn (TrainingSchedule $s) => $s->only(['id', 'branch_id', 'category_id', 'group_id', 'weekday', 'start_time', 'end_time', 'valid_from', 'valid_to']) + [
                    'coaches' => $s->coaches->map(fn (Coach $c) => [
                        'coach_id' => $c->id,
                        'role' => $c->pivot->role,
                        ...($money ? ['rate' => $c->pivot->rate === null ? null : number_format((float) $c->pivot->rate, 2, '.', '')] : []),
                    ])->values()->all(),
                ])->values(),
            // The slot coaches picker: active coaches, plus any coach already on a slot (for its name).
            'coachOptions' => Coach::query()->where('is_active', true)
                ->orWhereIn('id', DB::table('schedule_coaches')->select('coach_id'))
                ->orderBy('name')->withPickerBranches()->get(['id', 'name', 'kind', 'is_active'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => $c->pickerDescription(), 'active' => $c->is_active])
                ->values(),
            'canSeeMoney' => $money,
            'canEditMoney' => CoachMoney::canEdit($request->user()),
            'groups' => $groups['groups'],
            // Keyed by GroupBoard::key(). Empty, it reaches the page as [] (the Vue prop accepts both).
            'groupRosters' => $groups['rosters'],
            'closures' => ClubClosure::orderByDesc('start_date')->get(['id', 'start_date', 'end_date', 'reason']),
            'targets' => PreseasonTarget::get(['branch_id', 'category_id', 'season_start_year', 'target_count']),
            'seasons' => collect([$current, Season::forStartYear($current->startYear + 1)])
                ->map(fn (Season $s) => ['start_year' => $s->startYear, 'label' => $s->label()])->values(),
            // The roster set shows resolved: never set = the status coded `registered`.
            'settings' => ['roster_status_ids' => AttendanceSettings::rosterStatusIds()] + AttendanceSettings::get(),
            'playerStatuses' => PlayerStatus::options(),
            'statuses' => AttendanceStatus::values(),
            'customStatuses' => $this->customStatuses(),
            'behaviours' => AttendanceCustomStatus::BEHAVIOURS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = [
            'rules.lates_per_unexcused' => ['required', 'integer', 'between:0,20'],
            'rules.late_minutes_as_absent' => ['required', 'integer', 'between:0,240'],
            'alerts.min_score_pct' => ['required', 'integer', 'between:0,100'],
            'alerts.unexcused_streak' => ['required', 'integer', 'between:0,20'],
            // Left out (null) or empty with no status defined at all: unchanged. Otherwise at least one status.
            'roster_status_ids' => ['nullable', 'array', Rule::when(PlayerStatus::exists(), 'min:1')],
            'roster_status_ids.*' => ['integer', 'distinct', 'exists:player_statuses,id'],
        ];
        foreach (AttendanceStatus::values() as $status) {
            $rules["points.$status"] = ['required', 'numeric', 'between:-5,5'];
            $rules["codes.$status.code"] = ['required', 'string', 'regex:/^\p{L}{1,3}$/u'];
            $rules["codes.$status.color"] = ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
            $rules["codes.$status.label"] = ['nullable', 'array'];
            foreach (AttendanceSettings::LOCALES as $locale) {
                $rules["codes.$status.label.$locale"] = ['nullable', 'string', 'max:40'];
            }
        }
        $data = $request->validate($rules, [
            'codes.*.code.required' => 'att.error.code_format',
            'codes.*.code.regex' => 'att.error.code_format',
            'codes.*.color.required' => 'att.error.color_format',
            'codes.*.color.regex' => 'att.error.color_format',
            'roster_status_ids.min' => 'att.error.roster_statuses_required',
        ]);

        AttendanceSettings::save([
            'points' => array_map('floatval', $data['points']),
            'rules' => array_map('intval', $data['rules']),
            'alerts' => array_map('intval', $data['alerts']),
            'codes' => $this->normaliseCodes($data['codes']),
            ...(! empty($data['roster_status_ids']) ? ['roster_status_ids' => array_values(array_map('intval', $data['roster_status_ids']))] : []),
        ]);

        return back()->with('success', 'flash.attendance_settings_saved');
    }

    /**
     * The parent letter's subject and body per language, saved on their own
     * (a card of their own on the page). Trimmed, with Windows line breaks
     * made plain; an empty text is stored as null, so the built-in one is used.
     */
    public function updateLetter(Request $request): RedirectResponse
    {
        $rules = ['letter' => ['required', 'array']];
        foreach (AttendanceSettings::LOCALES as $locale) {
            $rules["letter.subject.$locale"] = ['nullable', 'string', 'max:150'];
            $rules["letter.body.$locale"] = ['nullable', 'string', 'max:3000'];
        }
        $data = $request->validate($rules);

        $letter = [];
        foreach (['subject', 'body'] as $part) {
            foreach (AttendanceSettings::LOCALES as $locale) {
                $text = trim(str_replace("\r\n", "\n", (string) ($data['letter'][$part][$locale] ?? '')));
                $letter[$part][$locale] = $text === '' ? null : $text;
            }
        }
        AttendanceSettings::save(['letter' => $letter]);

        return back()->with('success', 'flash.attendance_settings_saved');
    }

    public function storeSchedule(Request $request, SlotCoaches $slotCoaches): RedirectResponse
    {
        [$data, $days] = $this->validateSchedule($request);
        $coaches = $this->scheduleCoaches($request, null);
        // Several days ticked: one line per day, each with the same times and coaches.
        DB::transaction(function () use ($data, $days, $coaches, $slotCoaches, $request) {
            $this->createScheduleLines($data, $days, $coaches, $slotCoaches, CoachMoney::canEdit($request->user()));
        });

        return back()->with('success', 'flash.training_schedule_saved');
    }

    public function updateSchedule(Request $request, TrainingSchedule $schedule, SlotCoaches $slotCoaches): RedirectResponse
    {
        [$data, $days] = $this->validateSchedule($request, $schedule);
        $coaches = $this->scheduleCoaches($request, $schedule);
        // The line keeps its own day while it is still ticked; every other ticked day becomes a new line.
        $data['weekday'] = in_array($schedule->weekday, $days, true) ? $schedule->weekday : $days[0];
        $extraDays = array_values(array_diff($days, [$data['weekday']]));
        // One transaction: see purgeFuturePlanned().
        DB::transaction(function () use ($schedule, $data, $extraDays, $coaches, $slotCoaches, $request) {
            $schedule->update($data);
            // Sessions of this line nobody marked follow its group: past ones, and moved ones
            // the purge leaves alone. Saved sessions keep their group; their list is their marks.
            TrainingSession::where('schedule_id', $schedule->id)
                ->where('category_id', $schedule->category_id)
                ->whereDoesntHave('attendances')
                ->update(['group_id' => $schedule->group_id]);
            $this->purgeFuturePlanned($schedule);
            // Moved future sessions the purge keeps get the new coaches; purged ones are regenerated with them.
            if ($coaches !== null) {
                $slotCoaches->save($schedule, $coaches, CoachMoney::canEdit($request->user()));
            }
            if ($extraDays !== []) {
                // The new lines copy the saved line: its coaches (active ones) with their prices.
                $copy = $schedule->coaches()->where('coaches.is_active', true)->get()->map(fn (Coach $c) => [
                    'coach_id' => $c->id, 'role' => $c->pivot->role, 'rate' => $c->pivot->rate,
                ])->all();
                $this->createScheduleLines($data, $extraDays, $copy, $slotCoaches, true);
            }
        });

        return back()->with('success', 'flash.training_schedule_saved');
    }

    /**
     * One weekly line per day, the same times, group and coaches on each.
     *
     * @param  list<int>  $days
     * @param  list<array{coach_id: int|string, role: string, rate?: mixed}>|null  $coaches  null = none
     */
    private function createScheduleLines(array $data, array $days, ?array $coaches, SlotCoaches $slotCoaches, bool $editsMoney): void
    {
        foreach ($days as $day) {
            $line = TrainingSchedule::create(['weekday' => $day] + $data);
            if ($coaches !== null && $coaches !== []) {
                $slotCoaches->save($line, $coaches, $editsMoney);
            }
        }
    }

    public function destroySchedule(TrainingSchedule $schedule): RedirectResponse
    {
        // One transaction: see purgeFuturePlanned().
        DB::transaction(function () use ($schedule) {
            $this->purgeFuturePlanned($schedule);
            $schedule->delete();
        });

        return back()->with('success', 'flash.training_schedule_deleted');
    }

    public function storeClosure(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:100'],
        ]);

        ClubClosure::create($data);
        // A query-builder delete fires no model events: the generation marks
        // of these months are forgotten only by ClubClosure's saved event
        // above. Keep the two together.
        TrainingSession::unmarkedPlanned()
            ->where('kind', SessionKind::Regular->value)
            ->whereNull('moved_from')
            ->whereBetween('date', [$data['start_date'], $data['end_date']])
            ->delete();

        return back()->with('success', 'flash.club_closure_saved');
    }

    public function destroyClosure(ClubClosure $closure): RedirectResponse
    {
        $closure->delete(); // the next month view regenerates the freed dates

        return back()->with('success', 'flash.club_closure_deleted');
    }

    public function storeTarget(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => [Rule::requiredIf(fn () => Branch::exists()), 'nullable', 'integer', 'exists:branches,id'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'season_start_year' => ['required', 'integer', 'between:2000,2100'],
            'target_count' => ['required', 'integer', 'between:0,200'],
        ]);
        CategoryOwnership::assertIn('category_id', $data['category_id'], isset($data['branch_id']) ? (int) $data['branch_id'] : null);

        PreseasonTarget::updateOrCreate(
            ['branch_id' => $data['branch_id'] ?? null, 'category_id' => $data['category_id'], 'season_start_year' => $data['season_start_year']],
            ['target_count' => $data['target_count']],
        );

        return back()->with('success', 'flash.preseason_target_saved');
    }

    /**
     * Codes are stored upper-cased and must differ from each other ignoring
     * case (the grid compares them that way), and from every custom code;
     * the later status in the list gets the error. Colours are stored lower-cased, empty names as null.
     */
    private function normaliseCodes(array $input): array
    {
        $codes = [];
        $seen = array_fill_keys(AttendanceCustomStatus::pluck('code')->map(fn (string $code) => AttendanceCode::normalise($code))->all(), true);
        $errors = [];

        foreach (AttendanceStatus::values() as $status) {
            $row = $input[$status];
            $code = AttendanceCode::normalise($row['code']);
            if (isset($seen[$code])) {
                $errors["codes.$status.code"] = 'att.error.code_taken';
            }
            $seen[$code] = true;

            $labels = [];
            foreach (AttendanceSettings::LOCALES as $locale) {
                $label = $row['label'][$locale] ?? null;
                $labels[$locale] = $label === null || $label === '' ? null : $label;
            }

            $codes[$status] = ['code' => $code, 'color' => strtolower($row['color']), 'label' => $labels];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $codes;
    }

    /** @return list<array<string, mixed>> the custom codes as the settings page edits them, with whether any mark uses each */
    private function customStatuses(): array
    {
        $customs = AttendanceCustomStatus::orderBy('sort_order')->orderBy('id')->get();
        $used = Attendance::whereIn('status', $customs->pluck('key'))->distinct()->pluck('status')->flip();

        return $customs->map(fn (AttendanceCustomStatus $s) => [
            'id' => $s->id, 'key' => $s->key, 'code' => $s->code, 'color' => $s->color,
            'label_ar' => $s->label_ar, 'label_fr' => $s->label_fr, 'label_en' => $s->label_en,
            'behaviour' => $s->behaviour, 'is_active' => $s->is_active, 'used' => $used->has($s->key),
        ])->values()->all();
    }

    /**
     * The slot's coaches as sent, or null when the request leaves them out
     * (they stay as they are). A coach new to the slot must be active.
     *
     * @return list<array{coach_id: int|string, role: string, rate?: mixed}>|null
     */
    private function scheduleCoaches(Request $request, ?TrainingSchedule $schedule): ?array
    {
        if (! $request->has('coaches')) {
            return null;
        }
        $rows = $request->validate([
            'coaches' => ['array'],
            'coaches.*.coach_id' => ['required', 'integer', 'distinct', 'exists:coaches,id'],
            'coaches.*.role' => ['required', Rule::enum(CoachRole::class)],
            'coaches.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ])['coaches'] ?? [];

        $kept = $schedule === null ? [] : $schedule->coaches()->pluck('coaches.id')->map(fn ($id) => (int) $id)->all();
        $new = array_diff(array_map(fn (array $row) => (int) $row['coach_id'], $rows), $kept);
        if ($new !== [] && Coach::whereIn('id', $new)->where('is_active', false)->exists()) {
            throw ValidationException::withMessages(['coaches' => 'att.error.coach_inactive']);
        }

        return $rows;
    }

    /**
     * The line's fields, without its day, and the ticked days (ISO 1..7,
     * ascending): `weekdays` from the page, or one `weekday`.
     *
     * @return array{0: array<string, mixed>, 1: list<int>}
     */
    private function validateSchedule(Request $request, ?TrainingSchedule $schedule = null): array
    {
        $data = $request->validate([
            'branch_id' => [Rule::requiredIf(fn () => Branch::exists()), 'nullable', 'integer', 'exists:branches,id'],
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'group_id' => ['nullable', 'integer'],
            'weekdays' => ['required_without:weekday', 'array'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'weekday' => ['required_without:weekdays', 'integer', 'between:1,7'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ], [
            'weekdays.required_without' => 'att.error.weekday_required',
            'weekday.required_without' => 'att.error.weekday_required',
        ]);
        $days = array_map('intval', $data['weekdays'] ?? [$data['weekday']]);
        if ($days === []) {
            throw ValidationException::withMessages(['weekdays' => 'att.error.weekday_required']);
        }
        sort($days);
        unset($data['weekdays'], $data['weekday']);
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        CategoryOwnership::assertIn('category_id', $data['category_id'], $branchId, $schedule !== null && $schedule->branch_id === $branchId ? $schedule->category_id : null);

        // Always present, so an edit that drops the group clears it. A group belongs to one branch + category.
        $data['group_id'] = isset($data['group_id']) ? (int) $data['group_id'] : null;
        if ($data['group_id'] !== null && ! TrainingGroup::whereKey($data['group_id'])
            ->where('branch_id', $branchId) // null → whereNull
            ->where('category_id', $data['category_id'])
            ->exists()) {
            throw ValidationException::withMessages(['group_id' => 'att.error.group_other_category']);
        }

        return [$data, $days];
    }

    /**
     * Upcoming generated sessions nobody marked are rebuilt from the new
     * schedule on the next month view. Moved ones are left alone: move()
     * keeps the schedule's `schedule_id`, and purging one here would drop
     * its `moved_from` guard, so the generator would recreate the original
     * date right back.
     */
    private function purgeFuturePlanned(TrainingSchedule $schedule): void
    {
        // A query-builder delete fires no model events: the generation marks
        // of the schedule's category are forgotten only by TrainingSchedule's
        // saved/deleted event, which updateSchedule() and destroySchedule()
        // fire next to this call. Do not call it without one, and keep both
        // in one DB::transaction: the event's version bump then holds the
        // version row lock that GenerationMarks::mark() takes, until the
        // purge is committed too, so a concurrent calendar generation cannot
        // mark a month whose sessions this purge then deletes.
        TrainingSession::unmarkedPlanned()
            ->where('schedule_id', $schedule->id)
            ->whereNull('moved_from')
            ->where('date', '>=', now()->toDateString())
            ->delete();
    }
}
