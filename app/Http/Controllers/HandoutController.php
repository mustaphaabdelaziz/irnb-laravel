<?php

namespace App\Http\Controllers;

use App\Http\Requests\Handout\SavePlayerHandoutRequest;
use App\Http\Requests\Handout\StoreHandoutRequest;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\PlayerStatus;
use App\Models\WebsiteConfig;
use App\Services\Handouts\HandoutRoster;
use App\Services\Handouts\SavePlayerHandout;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use App\Support\ClubIdentity;
use App\Support\Export;
use App\Support\Media;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Free items given to players (uniform, gift): who took which piece. Never
 * money. See docs/superpowers/specs/2026-12-16-handouts-design.md.
 */
class HandoutController extends Controller
{
    public function __construct(private readonly HandoutRoster $roster) {}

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
        $rows = $this->roster->rows($handout);

        return Inertia::render('Handouts/Show', [
            'handout' => $handout,
            'rows' => $rows,
            'stats' => HandoutRoster::stats($rows),
            // Names for the status filter; the page offers only those present.
            'playerStatuses' => PlayerStatus::orderBy('sort_order')->get(['id', 'name', 'name_ar', 'name_fr', 'name_en', 'code']),
            'branches' => Branch::orderBy('name')->get(),
            'availablePlayers' => fn () => $this->roster->unassigned($handout),
            // Members of its branches in other categories, loaded when the add dialog asks.
            'outsidePlayers' => Inertia::optional(fn () => $handout->categories->isEmpty() ? [] : $this->roster->unassigned($handout, outside: true)),
        ]);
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

    /** Puts every eligible player not yet listed on it, as "not taken". Never removes anyone. */
    public function assign(Request $request, Handout $handout): RedirectResponse
    {
        $request->validate(['category_id' => ['nullable', 'integer', 'exists:categories,id']]);

        $ids = Player::query()
            ->eligibleFor($handout, onlyCategory: $request->filled('category_id') ? $request->integer('category_id') : null)
            ->where('archived', false)
            ->whereNotIn('id', PlayerHandout::query()->select('player_id')->where('handout_id', $handout->id))
            ->pluck('id');

        $added = 0;
        DB::transaction(function () use ($ids, $handout, &$added) {
            $now = now();
            foreach ($ids->chunk(500) as $chunk) {
                // insertOrIgnore: a concurrent assign may already have added some of them.
                $added += PlayerHandout::insertOrIgnore($chunk->map(fn ($id) => [
                    'player_id' => $id, 'handout_id' => $handout->id, 'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());
            }
        });

        return redirect()->route('handouts.show', $handout)
            ->with('success', ['key' => 'flash.handout_players_assigned', 'params' => ['count' => $added]]);
    }

    /** Hand-adds one player; with outside_category only the branch rule is checked. */
    public function assignOne(Request $request, Handout $handout): RedirectResponse
    {
        $request->validate([
            'player_id' => ['required', 'integer', 'exists:players,id'],
            'outside_category' => ['nullable', 'boolean'],
        ]);

        $player = Player::findOrFail($request->integer('player_id'));

        if (PlayerHandout::where('handout_id', $handout->id)->where('player_id', $player->id)->exists()) {
            return back()->with('error', 'flash.handout_player_already_on');
        }

        if (! $handout->appliesTo($player, anyCategory: $request->boolean('outside_category'))) {
            return back()->with('error', 'flash.handout_player_not_eligible');
        }

        // insertOrIgnore: a double click or concurrent request must not hit the unique index.
        $now = now();
        $inserted = PlayerHandout::insertOrIgnore([[
            'player_id' => $player->id, 'handout_id' => $handout->id, 'created_at' => $now, 'updated_at' => $now,
        ]]);
        if (! $inserted) {
            return back()->with('error', 'flash.handout_player_already_on');
        }

        return back()->with('success', ['key' => 'flash.handout_player_added', 'params' => ['name' => $player->fullname]]);
    }

    public function updateRow(SavePlayerHandoutRequest $request, Handout $handout, PlayerHandout $playerHandout, SavePlayerHandout $save): RedirectResponse
    {
        $save($playerHandout, $request->validated(), $request->user());

        return back()->with('success', 'flash.handout_row_saved');
    }

    /** Off the list, only while nothing is ticked: a taken piece is history. */
    public function destroyRow(Handout $handout, PlayerHandout $playerHandout): RedirectResponse
    {
        if ($playerHandout->pieces()->exists()) {
            return back()->with('error', 'flash.handout_player_has_ticks');
        }

        $playerHandout->delete();

        return back()->with('success', 'flash.handout_player_removed');
    }

    public function export(Request $request, Handout $handout): SymfonyResponse
    {
        $handout->load('pieces');
        $rows = $this->roster->rows($handout, HandoutRoster::filtersFrom($request));

        $headers = [
            '#',
            UiLang::get('col.membership_id'), UiLang::get('col.player_name'), UiLang::get('col.category'),
            ...$handout->pieces->pluck('name')->all(),
            UiLang::get('handout.state_column'), UiLang::get('handout.taken_at'), UiLang::get('handout.size'),
            UiLang::get('handout.shirt_number'), UiLang::get('handout.handed_by'), UiLang::get('handout.note'),
        ];

        $data = [];
        foreach ($rows as $i => $row) {
            $data[] = [
                $i + 1,
                $row['player']['membership_id'] ?? '-',
                $row['player']['fullname'] ?? '-',
                $row['category']['name'] ?? '-',
                ...$handout->pieces->map(fn ($piece) => in_array($piece->id, $row['piece_ids'], true) ? '✓' : '')->all(),
                UiLang::get('handout.state.'.$row['state']),
                $row['taken_at'] ?? '',
                $row['size'] ?? '',
                $row['shirt_number'] ?? '',
                $row['handed_by_name'] ?? '',
                $row['note'] ?? '',
            ];
        }

        $filename = 'handout_'.str_replace([' ', '/', '\\'], '_', $handout->name);

        return Export::download(Export::format($request), $filename, $headers, $data, $handout->name);
    }

    /** The filtered list as an A4 sheet with an empty signature column, to hand out on the field. */
    public function printList(Request $request, Handout $handout, PdfService $pdf): SymfonyResponse
    {
        $handout->load(['pieces', 'branches']);
        $rows = $this->roster->rows($handout, HandoutRoster::filtersFrom($request));

        $branchIds = collect($rows)->pluck('category.branch_id')->filter()->unique();
        $branch = $branchIds->count() === 1 ? Branch::find($branchIds->first()) : null;
        $club = ClubHeader::data();
        $config = WebsiteConfig::singleton();
        // The header always reads the Arabic club name, whatever the app language.
        $names = ClubIdentity::name($config);

        $html = view('pdf.handout-list', [
            'clubName' => $names['ar'] ?? reset($names),
            'shortName' => trim((string) $config->club_short_name),
            'logo' => Media::localFile($branch?->logo_url) ?? $club['logo'],
            'handout' => $handout->name,
            'pieces' => $handout->pieces->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->all(),
            'stats' => HandoutRoster::stats($rows),
            'rows' => $rows,
            'printedOn' => now()->format('d/m/Y'),
        ])->render();

        return $pdf->stream(
            $html,
            'handout-'.$handout->id.'-'.now()->format('Y-m-d').'.pdf',
            app()->getLocale() === 'ar',
            landscape: $handout->pieces->count() > 4,
        );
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
