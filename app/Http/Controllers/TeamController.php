<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Coach;
use App\Models\Game;
use App\Models\GameFormat;
use App\Models\Player;
use App\Models\Team;
use App\Services\Competitions\CompetitionRecord;
use App\Services\Competitions\MatchStats;
use App\Services\Competitions\PlayerFlags;
use App\Services\Competitions\TeamAccess;
use App\Services\Competitions\TeamMembers;
use App\Services\Player\DocumentStats;
use App\Support\CategoryOwnership;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    public function index(Request $request): Response
    {
        $request->validate(['season' => ['nullable', 'integer', 'min:2000', 'max:2100'], 'archived' => ['nullable', 'boolean']]);
        $season = $request->integer('season') ?: Season::current()->startYear;

        $teams = Team::query()
            ->with([
                'branch', 'categories', 'defaultFormat',
                'coaches' => fn ($q) => $q->wherePivot('season_start_year', $season)->wherePivot('role', 'head')->orderBy('coaches.name'),
            ])
            ->withCount(['players as roster_count' => fn ($q) => $q->where('team_players.season_start_year', $season)])
            ->when(! $request->boolean('archived'), fn ($q) => $q->where('archived', false))
            ->orderBy('name')->get();

        return Inertia::render('Teams/Index', [
            'teams' => $teams->map(fn (Team $team) => [
                'id' => $team->id,
                'name' => $team->name,
                'archived' => $team->archived,
                'branch' => $team->branch?->localized_name,
                'category' => $team->categoryNames(),
                'format' => $team->defaultFormat?->localized_name,
                'roster_count' => $team->roster_count,
                'head_coaches' => $team->coaches->map(fn (Coach $coach) => $coach->name)->values(),
            ]),
            'branches' => Branch::query()->orderBy('name')->get(),
            'categories' => Category::query()->orderBy('name')->get(),
            'formats' => GameFormat::query()->where('active', true)->whereNotNull('branch_id')->orderBy('name')
                ->get(['id', 'branch_id', 'name', 'name_ar', 'name_fr', 'name_en']),
            'season' => $season,
            'seasons' => Season::options(),
            'showArchived' => $request->boolean('archived'),
            'canCreate' => ! TeamAccess::isScoped($request->user()) && $request->user()->hasPermission('teams', 'add'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $data = $this->validated($request);
        $team = DB::transaction(function () use ($data) {
            $team = Team::create(Arr::except($data, 'category_ids'));
            $team->categories()->sync($data['category_ids']);

            return $team;
        });

        return redirect()->route('teams.show', $team)->with('success', 'flash.team_created');
    }

    public function show(Request $request, Team $team, PlayerFlags $flags, MatchStats $stats): Response
    {
        $request->validate(['season' => ['nullable', 'integer', 'min:2000', 'max:2100']]);
        $season = $request->integer('season') ?: Season::current()->startYear;
        $team->load(['branch', 'categories', 'defaultFormat']);
        $injured = $flags->injured();

        $members = TeamMembers::of($team);

        $roster = $team->rosterFor($season)->with(TeamMembers::RELATIONS)->get()
            ->map(fn (Player $p) => [
                'player_id' => $p->id,
                'name' => $p->fullname,
                'category' => $members->category($p)?->localized_name,
                'shirt_number' => $p->pivot->shirt_number,
                'injured' => isset($injured[$p->id]),
                // Stays on the roster, marked; can't be called up or copied to next season.
                'left_branch' => $members->hasLeft($p),
            ])->sortBy('name')->values();
        $badges = $flags->for($roster->pluck('player_id')->all(), $request->user(), team: $team);
        $roster = $roster->map(fn (array $row) => $row + ['flags' => $badges[$row['player_id']] ?? null])->values();

        $candidates = Player::query()->where('archived', false)->notLeft()
            ->whereNotIn('id', $roster->pluck('player_id'))
            ->with(['registrations.category', 'category'])
            ->get(['id', 'category_id', ...Player::NAME_COLUMNS])
            ->map(fn (Player $p) => [
                'id' => $p->id,
                'name' => $p->fullname,
                'category_id' => $members->categoryId($p),
                'category' => $members->category($p)?->localized_name,
                'in_sport' => $members->isActiveMember($p),
            ])->sortBy('name')->values();

        return Inertia::render('Teams/Show', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'archived' => $team->archived,
                'branch' => $team->branch?->localized_name,
                'category_ids' => $team->categoryIds(),
                'category' => $team->categoryNames(),
                'default_game_format_id' => $team->default_game_format_id,
                'format' => $team->defaultFormat?->localized_name,
            ],
            'season' => $season,
            'seasons' => Season::options(),
            'roster' => $roster,
            'candidates' => $candidates,
            'previousRosterCount' => DB::table('team_players')->where('team_id', $team->id)->where('season_start_year', $season - 1)->count(),
            'coaches' => $team->coachesFor($season)->get()->map(fn (Coach $coach) => ['coach_id' => $coach->id, 'role' => $coach->pivot->role])->values(),
            // Active coaches of any kind, plus an inactive one already on this season's team (so its row keeps a label).
            'coachOptions' => Coach::query()
                ->where(fn ($q) => $q->where('is_active', true)
                    ->orWhereIn('id', DB::table('team_coaches')->where('team_id', $team->id)->where('season_start_year', $season)->select('coach_id')))
                ->orderBy('name')->get(['id', 'kind', 'name'])
                ->map(fn (Coach $coach) => ['value' => $coach->id, 'label' => $coach->name, 'description' => UiLang::get('coach.kind.'.$coach->kind->value)])
                ->values(),
            'competitions' => $team->competitions()->where('season_start_year', $season)->orderBy('name')->get(['id', 'name', 'type', 'archived']),
            'games' => $team->games()->where('season_start_year', $season)->with('opponent:id,name')->orderBy('date')->get()
                ->map(fn (Game $g) => [
                    'id' => $g->id, 'date' => $g->date, 'opponent' => $g->opponent->name, 'side' => $g->side->value,
                    'status' => $g->status->value, 'our_score' => $g->our_score, 'their_score' => $g->their_score,
                ]),
            'formats' => GameFormat::query()->where('branch_id', $team->branch_id)->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'name_ar', 'name_fr', 'name_en']),
            'categories' => Category::forBranch($team->branch_id)->orWhereIn('id', $team->categoryIds())->orderBy('name')->get(),
            'canManage' => $request->user()->hasPermission('teams', 'edit') && TeamAccess::canManage($request->user(), $team, $season),
            // Match statistics need games/view; without it the Stats tab is not shown.
            'stats' => $request->user()->hasPermission('games', 'view') ? [
                'record' => CompetitionRecord::fromGames($team->games()->where('season_start_year', $season)->get(['id', 'date', 'status', 'our_score', 'their_score'])),
                'leaders' => MatchStats::leaderboards($stats->players($season, $team->id)),
            ] : null,
            'ownTeamsOnly' => TeamAccess::isScoped($request->user()),
            'canEditTeam' => ! TeamAccess::isScoped($request->user()) && $request->user()->hasPermission('teams', 'edit'),
            // A coach limited to own teams never deletes one (destroy() refuses it).
            'canDeleteTeam' => ! TeamAccess::isScoped($request->user()) && $request->user()->hasPermission('teams', 'delete'),
            // Document completion of this season's roster; needs documents/view.
            'documentStats' => fn (): ?array => $request->user()->hasPermission('documents', 'view')
                ? app(DocumentStats::class)->summary(Player::query()->whereIn('players.id', $roster->pluck('player_id')->all()), null, $team->branch_id)
                : null,
        ]);
    }

    public function update(Request $request, Team $team): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        $data = $this->validated($request, $team);
        DB::transaction(function () use ($team, $data) {
            $team->update(Arr::except($data, 'category_ids'));
            $team->categories()->sync($data['category_ids']);
        });

        return back()->with('success', 'flash.team_updated');
    }

    /** A team with competitions or matches keeps its history: it is archived, not deleted. */
    public function destroy(Request $request, Team $team): RedirectResponse
    {
        abort_if(TeamAccess::isScoped($request->user()), 403);
        if ($team->games()->exists() || $team->competitions()->exists()) {
            $team->update(['archived' => true]);

            return redirect()->route('teams.index')->with('success', 'flash.team_archived');
        }
        $team->delete();

        return redirect()->route('teams.index')->with('success', 'flash.team_deleted');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Team $team = null): array
    {
        $rules = [
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['integer', 'distinct', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:100'],
            'default_game_format_id' => ['required', 'integer', 'exists:game_formats,id'],
            'archived' => ['sometimes', 'boolean'],
        ];
        if ($team === null) {
            $rules['branch_id'] = ['required', 'integer', 'exists:branches,id'];
        }
        $data = $request->validate($rules);
        $branchId = $team?->branch_id ?? (int) $data['branch_id'];
        $data['category_ids'] = array_values(array_map('intval', $data['category_ids']));
        CategoryOwnership::assertIn('category_ids', $data['category_ids'], $branchId, $team?->categoryIds());

        if ((int) GameFormat::whereKey($data['default_game_format_id'])->value('branch_id') !== $branchId) {
            throw ValidationException::withMessages(['default_game_format_id' => 'comp.error.format_other_sport']);
        }
        // Two teams of one name may share a sport, never a category: «Équipe A» of Cadets twice would be confusing.
        $duplicate = Team::query()->where('branch_id', $branchId)->where('name', $data['name'])
            ->whereHas('categories', fn ($q) => $q->whereIn('categories.id', $data['category_ids']))
            ->when($team, fn ($q) => $q->whereKeyNot($team->id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'comp.error.team_exists']);
        }

        return $data;
    }
}
