<?php

namespace App\Http\Controllers;

use App\Http\Requests\Institution\SaveInstitutionRequest;
use App\Models\Institution;
use App\Support\AlgeriaGeo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Schools, lycées, universities and training centres the players attend
 * (App Configuration). Picked on each school year of the academic section.
 * See docs/superpowers/specs/2026-12-18-player-batch-dec-design.md (P2).
 */
class InstitutionController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $lists = null;
        $geo = function () use (&$lists) {
            return $lists ??= AlgeriaGeo::lists(); // once per request, props stay lazy
        };

        return Inertia::render('Settings/Institutions', [
            'institutions' => Institution::query()
                ->with('wilaya')
                ->withCount('academicYears')
                ->when($search !== '', fn (Builder $q) => $q->where(
                    fn (Builder $w) => $w->whereFolded('name', $search)->orWhereFolded('city', $search)
                ))
                ->orderBy('name')
                ->get(),
            // Every institution, slim: the form's "same name and city" warning
            // must see past the search box.
            'known' => fn () => Institution::query()->orderBy('name')->get(['id', 'name', 'city']),
            'wilayas' => fn () => $geo()['wilayas'],
            'communes' => fn () => $geo()['communes'],
            'filters' => ['search' => $search],
        ]);
    }

    public function store(SaveInstitutionRequest $request): RedirectResponse
    {
        Institution::create($request->validated());

        return back()->with('success', 'flash.institution_created');
    }

    public function update(SaveInstitutionRequest $request, Institution $institution): RedirectResponse
    {
        $institution->update($request->validated());

        return back()->with('success', 'flash.institution_updated');
    }

    /** A school year points at it: it stays (same rule as venues). */
    public function destroy(Institution $institution): RedirectResponse
    {
        if ($institution->isInUse()) {
            return back()->with('error', 'flash.institution_in_use');
        }
        $institution->delete();

        return back()->with('success', 'flash.institution_deleted');
    }

    /**
     * Quick add from the academic form. JSON, not an Inertia visit: a visit
     * would throw away the half-filled school-year form behind the modal.
     */
    public function quickStore(SaveInstitutionRequest $request): JsonResponse
    {
        $institution = Institution::create($request->validated());

        return response()->json(['institution' => $institution->only(['id', 'name', 'city', 'type'])], 201);
    }

    /** Wilayas and their communes for the quick add (the player page does not carry them). */
    public function geo(): JsonResponse
    {
        return response()->json(AlgeriaGeo::lists());
    }
}
