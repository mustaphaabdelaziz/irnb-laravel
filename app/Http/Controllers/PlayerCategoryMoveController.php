<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApplyCategoryMovesRequest;
use App\Models\Branch;
use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Models\RegistrationCategoryChange;
use App\Services\Player\CategoryHistory;
use App\Services\Player\CategoryPlacement;
use App\Services\Player\RegistrationService;
use App\Support\Season;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** «تغيير الفئات»: players outside their category's age band, moved only on the owner's Apply. */
class PlayerCategoryMoveController extends Controller
{
    public function index(Request $request, CategoryPlacement $placement): Response
    {
        $current = Season::current()->startYear;
        $filters = $request->validate([
            'season' => ['nullable', 'integer', Rule::in([$current, $current + 1])],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $season = Season::forStartYear((int) ($filters['season'] ?? $current));
        $branchId = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;

        return Inertia::render('Players/CategoryMoves', [
            'filters' => ['season' => $season->startYear, 'branch_id' => $branchId],
            'seasons' => collect([$current, $current + 1])->map(fn (int $y) => ['start_year' => $y, 'label' => $y.'-'.substr((string) ($y + 1), 2)])->all(),
            'seasonStart' => $season->start()->toDateString(),
            'branches' => Branch::query()->orderBy('id')->get()->map(fn (Branch $b) => ['id' => $b->id, 'localized_name' => $b->localized_name])->all(),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Category $c) => $c->only(['id', 'branch_id', 'localized_name', 'min_age', 'max_age']))->all(),
            'rows' => $placement->review($season, $branchId),
        ]);
    }

    public function apply(ApplyCategoryMovesRequest $request, CategoryHistory $history, RegistrationService $registrations): RedirectResponse
    {
        $season = Season::forStartYear((int) $request->validated('season'));
        $on = $season->start()->toDateString();
        $moves = collect($request->validated('moves'));

        $rows = BranchRegistration::query()->active()->whereKey($moves->pluck('registration_id'))->get()->keyBy('id');
        $targets = Category::query()->where('is_active', true)->whereKey($moves->pluck('category_id'))->get()->keyBy('id');

        // A target must be an active category of the registration's branch (or a branch-less one).
        foreach ($moves as $move) {
            $registration = $rows[$move['registration_id']] ?? null;
            $target = $targets[$move['category_id']] ?? null;
            if ($registration !== null && ($target === null || ! in_array($target->branch_id, [null, $registration->branch_id], false))) {
                throw ValidationException::withMessages(['moves' => __('validation.in', ['attribute' => 'category'])]);
            }
        }

        $moved = 0;
        $skipped = 0;
        DB::transaction(function () use ($history, $on, $moves, $rows, $registrations, &$moved, &$skipped) {
            $history->during(RegistrationCategoryChange::ORIGIN_REVIEW, $on, function () use ($moves, $rows, $registrations, &$moved, &$skipped) {
                $players = [];
                foreach ($moves as $move) {
                    $registration = $rows[$move['registration_id']] ?? null;
                    // Left, deleted, locked, or moved by someone else since the page loaded.
                    if ($registration === null || $registration->category_locked || (int) $registration->category_id !== (int) $move['from_category_id']) {
                        $skipped++;

                        continue;
                    }
                    if ((int) $move['category_id'] === (int) $registration->category_id) {
                        continue;
                    }
                    $registration->category_id = (int) $move['category_id'];
                    $registration->save();
                    $players[$registration->player_id] = true;
                    $moved++;
                }
                Player::query()->whereKey(array_keys($players))->get()->each(fn (Player $p) => $registrations->refreshMirror($p));
            });
        });

        // The skipped part only shows when something was skipped.
        return back()->with('success', $skipped > 0
            ? ['key' => 'flash.category_moves_applied_skipped', 'params' => ['count' => $moved, 'skipped' => $skipped]]
            : ['key' => 'flash.category_moves_applied', 'params' => ['count' => $moved]]);
    }

    public function lock(BranchRegistration $registration): RedirectResponse
    {
        $registration->forceFill(['category_locked' => ! $registration->category_locked])->save();

        return back()->with('success', $registration->category_locked ? 'flash.category_locked' : 'flash.category_unlocked');
    }
}
