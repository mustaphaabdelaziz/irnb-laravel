<?php

namespace App\Http\Controllers;

use App\Http\Requests\Handout\StoreHandoutRequest;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\PlayerStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Free items given to players (uniform, gift): who took which piece. Never
 * money. See docs/superpowers/specs/2026-12-16-handouts-design.md.
 */
class HandoutController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $active = in_array($request->query('active'), ['active', 'inactive'], true) ? $request->query('active') : null;

        $handouts = Handout::query()
            ->withCount(['pieces', 'playerHandouts'])
            ->with(['categories', 'branches'])
            ->when($search !== '', fn ($q) => $q->whereFolded('name', $search))
            ->when($active !== null, fn ($q) => $q->where('is_active', $active === 'active'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $counts = $this->stateCounts($handouts->getCollection());
        $handouts->getCollection()->each(fn (Handout $h) => $h->setAttribute('counts', $counts[$h->id]));

        return Inertia::render('Handouts/Index', [
            'handouts' => $handouts,
            'filters' => ['search' => $search, 'active' => $active],
        ]);
    }

    /**
     * Players per state for each handout, in one grouped query.
     *
     * @param  Collection<int, Handout>  $handouts  loaded withCount('pieces')
     * @return array<int, array{not_taken: int, partial: int, taken: int}>
     */
    private function stateCounts(Collection $handouts): array
    {
        $counts = [];
        foreach ($handouts as $handout) {
            $counts[$handout->id] = array_fill_keys(PlayerHandout::STATES, 0);
        }
        if ($counts === []) {
            return [];
        }

        $pieces = $handouts->mapWithKeys(fn (Handout $h) => [$h->id => (int) $h->pieces_count]);

        DB::table('player_handouts')
            ->leftJoin('player_handout_pieces', 'player_handout_pieces.player_handout_id', '=', 'player_handouts.id')
            ->whereIn('player_handouts.handout_id', array_keys($counts))
            ->groupBy('player_handouts.id', 'player_handouts.handout_id')
            ->select('player_handouts.handout_id', DB::raw('COUNT(player_handout_pieces.handout_piece_id) as ticked'))
            ->get()
            ->each(function ($row) use (&$counts, $pieces) {
                $counts[$row->handout_id][PlayerHandout::stateFor((int) $row->ticked, $pieces[$row->handout_id] ?? 0)]++;
            });

        return $counts;
    }

    public function create(): Response
    {
        return Inertia::render('Handouts/Create', $this->formProps());
    }

    public function store(StoreHandoutRequest $request): RedirectResponse
    {
        $handout = DB::transaction(function () use ($request) {
            $handout = Handout::create($request->handoutAttributes());
            $this->syncPieces($handout, $request->pieces());
            $handout->categories()->sync($request->validated('category_ids') ?? []);
            $handout->branches()->sync($request->validated('branch_ids') ?? []);
            $handout->statuses()->sync($request->statusSync() ?? []);

            return $handout;
        });

        return redirect()->route('handouts.show', $handout)->with('success', 'flash.handout_created');
    }

    public function show(Handout $handout): Response
    {
        $handout->load(['pieces', 'categories', 'branches', 'statuses']);

        return Inertia::render('Handouts/Show', ['handout' => $handout]);
    }

    public function edit(Handout $handout): Response
    {
        // Whole rows: PlayerStatus appends localized_name, which needs the name columns.
        $handout->load(['pieces', 'categories', 'branches', 'statuses']);

        return Inertia::render('Handouts/Edit', [...$this->formProps(), 'handout' => $handout]);
    }

    public function update(StoreHandoutRequest $request, Handout $handout): RedirectResponse
    {
        DB::transaction(function () use ($request, $handout) {
            $handout->update($request->handoutAttributes());
            $this->syncPieces($handout, $request->pieces());
            $handout->categories()->sync($request->validated('category_ids') ?? []);
            $handout->branches()->sync($request->validated('branch_ids') ?? []);
            // Narrowing the targeting keeps who is already on the list.
            if (($statusIds = $request->statusSync()) !== null) {
                $handout->statuses()->sync($statusIds);
            }
        });

        return redirect()->route('handouts.show', $handout)->with('success', 'flash.handout_updated');
    }

    public function destroy(Handout $handout): RedirectResponse
    {
        if ($handout->hasTicks()) {
            return back()->with('error', 'flash.handout_has_ticks');
        }

        $handout->delete();

        return redirect()->route('handouts.index')->with('success', 'flash.handout_deleted');
    }

    /**
     * Saves the pieces in the order sent: an id keeps (and may rename) that
     * piece, no id adds one. A piece left out is deleted, unless a player
     * took it: then the whole save is refused (the caller's transaction rolls back).
     *
     * @param  list<array{id: ?int, name: string}>  $pieces
     */
    private function syncPieces(Handout $handout, array $pieces): void
    {
        $keep = [];
        foreach ($pieces as $order => $piece) {
            $model = $piece['id'] ? $handout->pieces()->whereKey($piece['id'])->first() : null;
            $model ??= new HandoutPiece(['handout_id' => $handout->id]);
            $model->fill(['name' => $piece['name'], 'sort_order' => $order])->save();
            $keep[] = $model->id;
        }

        foreach ($handout->pieces()->whereNotIn('id', $keep)->get() as $removed) {
            if ($removed->isTicked()) {
                throw ValidationException::withMessages([
                    'pieces' => __('validation.handout_piece_taken', ['name' => $removed->name]),
                ]);
            }
            $removed->delete();
        }
    }

    /** @return array<string, mixed> */
    private function formProps(): array
    {
        $left = Player::leftStatusId();

        return [
            'categories' => Category::with('branch:id,name,name_ar,name_fr,name_en')->orderBy('name')->get(),
            'branches' => Branch::orderBy('name')->get(),
            // Every status but "left": nothing is ever handed to a player who left.
            'playerStatuses' => array_values(array_filter(PlayerStatus::options(), fn (array $s) => $s['id'] !== $left)),
        ];
    }
}
