<?php

namespace App\Http\Controllers;

use App\Enums\CompetitionType;
use App\Models\Competition;
use App\Models\Game;
use App\Models\GameFormat;
use App\Models\Player;
use App\Models\Suspension;
use App\Models\Team;
use App\Services\Competitions\CompetitionRecord;
use App\Services\Competitions\MatchStats;
use App\Services\Competitions\PlayerFlags;
use App\Services\Competitions\SuspensionEngine;
use App\Services\Competitions\SuspensionStatus;
use App\Services\Competitions\TeamAccess;
use App\Services\Competitions\TeamMembers;
use App\Support\CategoryLabels;
use App\Support\Season;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CompetitionController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'season' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'team_id' => ['nullable', 'integer'],
            'archived' => ['nullable', 'boolean'],
        ]);
        $season = $request->integer('season') ?: Season::current()->startYear;

        $competitions = Competition::query()
            ->with(['team.categories', 'games:id,competition_id,date,status,our_score,their_score'])
            ->where('season_start_year', $season)
            ->when($filters['team_id'] ?? null, fn ($q, $id) => $q->where('team_id', $id))
            ->when(! $request->boolean('archived'), fn ($q) => $q->where('archived', false))
            ->orderBy('name')->get();

        $labels = CategoryLabels::make();

        return Inertia::render('Competitions/Index', [
            'competitions' => $competitions->map(fn (Competition $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'type' => $c->type->value,
                'archived' => $c->archived,
                'team' => $c->team->labelWith($labels),
                'games_count' => $c->games->count(),
                'record' => CompetitionRecord::fromGames($c->games),
            ]),
            'teams' => Team::query()->with('categories')->where('archived', false)->orderBy('name')->get()
                ->map(fn (Team $t) => ['value' => $t->id, 'label' => $t->labelWith($labels), 'branch_id' => $t->branch_id]),
            'formats' => GameFormat::query()->where('active', true)->whereNotNull('branch_id')->orderBy('name')
                ->get(['id', 'branch_id', 'name', 'name_ar', 'name_fr', 'name_en']),
            'types' => CompetitionType::values(),
            'season' => $season,
            'seasons' => Season::options(),
            'filters' => ['team_id' => $filters['team_id'] ?? null, 'archived' => $request->boolean('archived')],
            'manageableTeamIds' => TeamAccess::manageableTeamIds($request->user(), $season),
            'canAdd' => $request->user()->hasPermission('competitions', 'add'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'season_start_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(CompetitionType::class)],
            'game_format_id' => ['nullable', 'integer', 'exists:game_formats,id'],
        ]);
        $team = Team::findOrFail($data['team_id']);
        TeamAccess::authorize($request->user(), $team, (int) $data['season_start_year']);
        $this->assertFormatFits($data['game_format_id'] ?? null, $team);

        $competition = DB::transaction(function () use ($data, $team) {
            $competition = Competition::create($data);
            // The squad starts as the whole roster of the season; the manager unticks who is not playing.
            $now = now();
            $rows = DB::table('team_players')->where('team_id', $team->id)->where('season_start_year', $data['season_start_year'])
                ->pluck('player_id')
                ->map(fn ($id) => ['competition_id' => $competition->id, 'player_id' => (int) $id, 'hidden' => false, 'created_at' => $now, 'updated_at' => $now])
                ->all();
            DB::table('competition_players')->insert($rows);

            return $competition;
        });

        return redirect()->route('competitions.show', $competition)->with('success', 'flash.competition_created');
    }

    public function show(Request $request, Competition $competition, PlayerFlags $flags, SuspensionStatus $status, MatchStats $stats): Response
    {
        $competition->load(['team.branch', 'team.categories', 'team.defaultFormat', 'format']);
        $team = $competition->team;
        $season = $competition->season_start_year;
        $squad = DB::table('competition_players')->where('competition_id', $competition->id)->pluck('hidden', 'player_id');
        $games = $competition->games()->with('opponent:id,name')->orderBy('date')->get();
        $members = TeamMembers::of($team);
        $roster = $team->rosterFor($season)->with(TeamMembers::RELATIONS)->get()
            ->map(fn (Player $p) => [
                'player_id' => $p->id,
                'name' => $p->fullname,
                'category' => $members->category($p)?->localized_name,
                'shirt_number' => $p->pivot->shirt_number,
                'in_squad' => $squad->has($p->id) && ! $squad[$p->id],
                'left_branch' => $members->hasLeft($p),
            ])->sortBy('name')->values();
        $badges = $flags->for($roster->pluck('player_id')->all(), $request->user(), null, $competition);
        $roster = $roster->map(fn (array $row) => $row + ['flags' => $badges[$row['player_id']] ?? null])->values();

        return Inertia::render('Competitions/Show', [
            'competition' => [
                ...$competition->only(['id', 'name', 'season_start_year', 'game_format_id', 'red_ban_matches', 'yellow_threshold', 'yellow_ban_matches', 'archived', 'notes']),
                'type' => $competition->type->value,
                'team' => ['id' => $team->id, 'name' => $team->name, 'category' => $team->categoryNames()],
                'season_label' => Season::forStartYear($season)->label(),
                'format' => ($competition->format ?? $team->defaultFormat)?->localized_name,
            ],
            'roster' => $roster,
            'games' => $games->map(fn (Game $g) => [
                'id' => $g->id, 'date' => $g->date, 'opponent' => $g->opponent->name, 'side' => $g->side->value,
                'round_label' => $g->round_label, 'status' => $g->status->value,
                'our_score' => $g->our_score, 'their_score' => $g->their_score,
            ]),
            'record' => CompetitionRecord::fromGames($games),
            // Match statistics need games/view; without it the Stats tab is not shown.
            'stats' => $request->user()->hasPermission('games', 'view')
                ? ['leaders' => MatchStats::leaderboards($stats->players($season, null, $competition->id))] : null,
            'formats' => GameFormat::query()->where('branch_id', $team->branch_id)->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'name_ar', 'name_fr', 'name_en']),
            'types' => CompetitionType::values(),
            // inScope: the user manages this team (delete and new match need it plus their own right); canManage adds the edit right.
            'inScope' => TeamAccess::canManage($request->user(), $team, $season),
            'canManage' => $request->user()->hasPermission('competitions', 'edit') && TeamAccess::canManage($request->user(), $team, $season),
            'suspensions' => (function () use ($competition, $team, $season, $status) {
                $rosterIds = DB::table('team_players')->where('team_id', $team->id)->where('season_start_year', $season)->pluck('player_id');
                $list = Suspension::query()
                    ->where(fn ($q) => $q->where('competition_id', $competition->id)
                        ->orWhere(fn ($q) => $q->whereNull('competition_id')->whereIn('player_id', $rosterIds)))
                    ->with(['player', 'game.opponent'])->orderByDesc('id')->get();
                $eval = $status->evaluate($list);

                return $list->map(fn (Suspension $s) => [
                    'id' => $s->id,
                    'player' => $s->player->fullname,
                    'source' => $s->source,
                    'kind' => $s->kind,
                    'cause' => $s->cause,
                    'scope' => $s->competition_id ? 'competition' : 'all',
                    'matches_count' => $s->matches_count,
                    'served' => $eval[$s->id]['served'],
                    'remaining' => $eval[$s->id]['remaining'],
                    'active' => $eval[$s->id]['active'],
                    'upcoming' => $eval[$s->id]['upcoming'],
                    'starts_on' => $s->starts_on,
                    'ends_on' => $s->ends_on,
                    'reason' => $s->reason,
                    'trigger' => $s->game ? ['date' => $s->game->date, 'opponent' => $s->game->opponent?->name] : null,
                    // Same rule as CompetitionSuspensionController::destroy.
                    'deletable' => $s->source === 'manual'
                        && ($s->competition_id === $competition->id || ($s->competition_id === null && $s->team_id === (int) $competition->team_id)),
                ])->sortByDesc(fn (array $row) => [$row['active'] || $row['upcoming'], $row['active'] && ! $row['upcoming']])->values();
            })(),
        ]);
    }

    public function update(Request $request, Competition $competition, SuspensionEngine $engine): RedirectResponse
    {
        TeamAccess::authorize($request->user(), $competition->team, $competition->season_start_year);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(CompetitionType::class)],
            'game_format_id' => ['nullable', 'integer', 'exists:game_formats,id'],
            'red_ban_matches' => ['required', 'integer', 'min:0', 'max:20'],
            'yellow_threshold' => ['nullable', 'integer', 'min:1', 'max:20'],
            'yellow_ban_matches' => ['required', 'integer', 'min:0', 'max:20'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'archived' => ['sometimes', 'boolean'],
        ]);
        $this->assertFormatFits($data['game_format_id'] ?? null, $competition->team);
        $competition->fill($data);
        $rulesChanged = $competition->isDirty(['red_ban_matches', 'yellow_threshold', 'yellow_ban_matches']);
        $competition->save();
        if ($rulesChanged) {
            $engine->recompute($competition);
        }

        return back()->with('success', 'flash.competition_updated');
    }

    /** A competition with matches keeps its history: it is archived, not deleted. */
    public function destroy(Request $request, Competition $competition): RedirectResponse
    {
        TeamAccess::authorize($request->user(), $competition->team, $competition->season_start_year);
        if ($competition->games()->exists()) {
            $competition->update(['archived' => true]);

            return redirect()->route('competitions.index')->with('success', 'flash.competition_archived');
        }
        $competition->delete();

        return redirect()->route('competitions.index')->with('success', 'flash.competition_deleted');
    }

    private function assertFormatFits(?int $formatId, Team $team): void
    {
        if ($formatId !== null && (int) GameFormat::whereKey($formatId)->value('branch_id') !== $team->branch_id) {
            throw ValidationException::withMessages(['game_format_id' => 'comp.error.format_other_sport']);
        }
    }
}
