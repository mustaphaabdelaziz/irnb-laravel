<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachNameLink;
use App\Services\Coaches\CoachNameLinker;
use App\Services\Competitions\TeamAccess;
use App\Support\CoachMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The one-time tool that links old typed coach names to coaches (coaches → view to read, add to link). */
class CoachLegacyNameController extends Controller
{
    public function index(Request $request, CoachNameLinker $linker): Response
    {
        // Paid / volunteer is a money status (D3): sent only with Finance → view.
        $money = CoachMoney::canSee($request->user());

        return Inertia::render('Coaches/LegacyNames', [
            'names' => $linker->names(),
            'coachOptions' => Coach::query()->orderBy('name')->withPickerBranches()->get(['id', 'name', 'kind', 'is_paid'])
                ->map(fn (Coach $c) => ['value' => $c->id, 'label' => $c->name, 'description' => $c->pickerDescription(), ...($money ? ['is_paid' => $c->is_paid] : [])])
                ->values(),
            'canEditMoney' => CoachMoney::canEdit($request->user()),
        ]);
    }

    public function store(Request $request, CoachNameLinker $linker): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'coach_id' => ['nullable', 'integer', 'exists:coaches,id'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ]);
        $name = trim($data['name']);
        $coachId = isset($data['coach_id']) ? (int) $data['coach_id'] : null;
        // Exact match in PHP: a case-insensitive DB collation must not join two names.
        $link = CoachNameLink::where('name', $name)->get()->first(fn (CoachNameLink $l) => $l->name === $name);
        if ($link !== null && ($link->coach_id === null || $link->coach_id !== $coachId)) {
            throw ValidationException::withMessages(['name' => 'coach.legacy.already_handled']);
        }
        $rate = CoachMoney::canEdit($request->user()) && isset($data['rate']) ? (string) $data['rate'] : null;
        $linker->link($name, $coachId === null ? null : Coach::find($coachId), $rate, $request->user());

        return back()->with('success', $coachId === null ? 'flash.coach_name_skipped' : 'flash.coach_name_linked');
    }
}
