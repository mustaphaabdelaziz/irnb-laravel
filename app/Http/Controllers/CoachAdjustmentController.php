<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachAdjustment;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Support\CoachMoney;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** A paid coach's bonuses (+) and deductions (−): finance → add / delete by override, and coaches → view. */
class CoachAdjustmentController extends Controller
{
    public function store(Request $request, Coach $coach): RedirectResponse
    {
        $this->guard($request, $coach);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'between:-9999999999,9999999999', function (string $attribute, mixed $value, Closure $fail) {
                if (round((float) $value, 2) == 0.0) {
                    $fail(__('validation.not_in', ['attribute' => $attribute]));
                }
            }],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $adjustment = $coach->adjustments()->create([
            'date' => $data['date'], 'amount' => round((float) $data['amount'], 2), 'reason' => trim($data['reason']),
            'created_by' => $request->user()->id,
        ]);
        ActivityRecorder::record($request->user(), ActivityAction::COACH_ADJUSTMENT_ADDED, $coach, [
            'amount' => (float) $adjustment->amount, 'date' => $adjustment->date,
        ]);

        return back()->with('success', 'flash.coach_adjustment_added');
    }

    public function destroy(Request $request, Coach $coach, CoachAdjustment $adjustment): RedirectResponse
    {
        $this->guard($request, $coach);
        abort_unless($adjustment->coach_id === $coach->id, 404);

        $adjustment->delete();
        ActivityRecorder::record($request->user(), ActivityAction::COACH_ADJUSTMENT_DELETED, $coach, [
            'amount' => (float) $adjustment->amount, 'date' => $adjustment->date,
        ]);

        return back()->with('success', 'flash.coach_adjustment_deleted');
    }

    private function guard(Request $request, Coach $coach): void
    {
        abort_unless($request->user()->hasPermission('coaches', 'view'), 403);
        // Permissions are per action: finance add or delete alone must not reach coach money.
        abort_unless(CoachMoney::canSee($request->user()), 403);
        abort_unless($coach->is_paid, 404);
    }
}
