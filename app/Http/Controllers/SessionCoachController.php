<?php

namespace App\Http\Controllers;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Models\TrainingSession;
use App\Services\Coaches\PresenceRecorder;
use App\Support\CoachMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The session page's coaches block (attendance → edit, like player marks). */
class SessionCoachController extends Controller
{
    public function update(Request $request, TrainingSession $session, PresenceRecorder $recorder): RedirectResponse
    {
        $data = $request->validate([
            'lines' => ['present', 'array'],
            'lines.*.coach_id' => ['required', 'integer', 'distinct', 'exists:coaches,id'],
            'lines.*.role' => ['required', Rule::enum(CoachRole::class)],
            'lines.*.presence' => ['nullable', Rule::enum(CoachPresence::class)],
            'lines.*.replaces_coach_id' => ['nullable', 'integer'],
            'lines.*.rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'confirm_paid' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $recorder->save($session, $data['lines'] ?? [], $user, CoachMoney::canEdit($user), $request->boolean('confirm_paid'), CoachMoney::canSee($user));

        return back()->with('success', 'flash.coach_presence_saved');
    }
}
