<?php

namespace Tests\Feature\Competitions;

use App\Enums\GameStatus;
use App\Models\Suspension;
use App\Reports\Competitions\CompetitionSuspensions;
use App\Reports\ReportFilters;
use App\Services\Competitions\SuspensionStatus;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class SuspensionStatusTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    #[Test]
    public function a_match_ban_counts_down_with_the_teams_played_competition_matches(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        $trigger = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-01', 'status' => GameStatus::Played]);
        $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-08', 'status' => GameStatus::Played]);
        $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-12', 'status' => GameStatus::Postponed]);
        $this->game($team, ['date' => '2026-10-13', 'status' => GameStatus::Played]); // friendly: never counts
        $next = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-15']);
        $ban = Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'auto', 'kind' => 'matches', 'matches_count' => 2, 'cause' => 'red', 'game_id' => $trigger->id, 'starts_on' => '2026-10-01']);
        $status = app(SuspensionStatus::class);

        $this->assertSame(['served' => 1, 'remaining' => 1, 'active' => true, 'upcoming' => false, 'until' => null], $status->evaluate(collect([$ban]), $next)[$ban->id]);
        $this->assertArrayHasKey($p->id, $status->forPlayers([$p->id], $next));
        $this->assertSame([], $status->forPlayers([$p->id], $trigger), 'a ban never applies to the match that caused it');
        $friendly = $this->game($team, ['date' => '2026-10-20']);
        $this->assertSame([], $status->forPlayers([$p->id], $friendly), 'competition bans skip friendlies');
    }

    #[Test]
    public function date_bans_and_all_competition_bans(): void
    {
        $team = $this->team();
        $league = $this->competition($team, 2026);
        $cup = $this->competition($team, 2026, ['name' => 'Cup', 'type' => 'cup']);
        $p = $this->player($this->categoryOf($team));
        $this->onRoster($team, 2026, [$p]);
        Suspension::create(['player_id' => $p->id, 'team_id' => $team->id, 'source' => 'manual', 'kind' => 'matches', 'matches_count' => 1, 'starts_on' => '2026-10-01']);
        $this->game($team, ['competition_id' => $cup->id, 'date' => '2026-10-05', 'status' => GameStatus::Played]);
        $later = $this->game($team, ['competition_id' => $league->id, 'date' => '2026-10-10']);
        $status = app(SuspensionStatus::class);

        $this->assertSame([], $status->forPlayers([$p->id], $later), 'served by the cup match');

        Suspension::create(['player_id' => $p->id, 'competition_id' => null, 'team_id' => $team->id, 'source' => 'manual', 'kind' => 'dates', 'starts_on' => '2026-10-09', 'ends_on' => '2026-10-30']);
        $this->assertSame('2026-10-30', $status->forPlayers([$p->id], $later)[$p->id]['until']);
        $friendly = $this->game($team, ['date' => '2026-10-11']);
        $this->assertArrayHasKey($p->id, $status->forPlayers([$p->id], $friendly), 'an all-competitions date ban covers friendlies too');
    }

    #[Test]
    public function an_unserved_ban_carries_over_to_the_teams_next_official_matches_of_a_later_season(): void
    {
        $team = $this->team();
        $league = $this->competition($team, 2026);
        $cup = $this->competition($team, 2027, ['name' => 'Cup 2027', 'type' => 'cup']);
        $p = $this->player($this->categoryOf($team));
        $last = $this->game($team, ['competition_id' => $league->id, 'date' => '2027-05-20', 'status' => GameStatus::Played]);
        $ban = Suspension::create(['player_id' => $p->id, 'competition_id' => $league->id, 'team_id' => $team->id, 'source' => 'auto', 'kind' => 'matches', 'matches_count' => 1, 'cause' => 'red', 'game_id' => $last->id, 'starts_on' => '2027-05-20']);
        $this->game($team, ['season_start_year' => 2027, 'date' => '2027-09-15', 'status' => GameStatus::Played]); // friendly: never counts
        $first = $this->game($team, ['competition_id' => $cup->id, 'season_start_year' => 2027, 'date' => '2027-10-01', 'status' => GameStatus::Played]);
        $second = $this->game($team, ['competition_id' => $cup->id, 'season_start_year' => 2027, 'date' => '2027-10-08']);
        $status = app(SuspensionStatus::class);

        $this->assertSame(1, $status->forPlayers([$p->id], $first)[$p->id]['remaining'] ?? null, 'the 2027 cup match is the first official match after the ban');
        $this->assertSame(['served' => 1, 'remaining' => 0, 'active' => false, 'upcoming' => false, 'until' => null], $status->evaluate(collect([$ban]), $second)[$ban->id]);
        $this->assertSame([], $status->forPlayers([$p->id], $second));
    }

    #[Test]
    public function several_bans_in_one_scope_are_served_one_after_the_other(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        $trigger = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-01', 'status' => GameStatus::Played]);
        $red = Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'auto', 'kind' => 'matches', 'matches_count' => 1, 'cause' => 'red', 'game_id' => $trigger->id, 'starts_on' => '2026-10-01']);
        $yellows = Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'auto', 'kind' => 'matches', 'matches_count' => 1, 'cause' => 'yellows', 'game_id' => $trigger->id, 'starts_on' => '2026-10-01']);
        $g1 = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-08', 'status' => GameStatus::Played]);
        $g2 = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-15', 'status' => GameStatus::Played]);
        $g3 = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-22']);
        $status = app(SuspensionStatus::class);

        $first = $status->forPlayers([$p->id], $g1)[$p->id] ?? [];
        $this->assertSame(['red', 1], [$first['cause'] ?? null, $first['remaining'] ?? null], 'the first match is served by the red card ban');
        $second = $status->forPlayers([$p->id], $g2)[$p->id] ?? [];
        $this->assertSame(['yellows', 1], [$second['cause'] ?? null, $second['remaining'] ?? null], 'then the yellow cards ban');
        $this->assertSame([], $status->forPlayers([$p->id], $g3), 'free on the third match');
        $eval = $status->evaluate(collect([$red, $yellows]), $g3);
        $this->assertSame([1, 1], [$eval[$red->id]['served'], $eval[$yellows->id]['served']]);
    }

    #[Test]
    public function a_manual_ban_starts_with_the_first_match_after_its_start_date(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        $sameDay = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-08', 'status' => GameStatus::Played]);
        $next = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-15', 'status' => GameStatus::Played]);
        $after = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-22']);
        $ban = Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual', 'kind' => 'matches', 'matches_count' => 1, 'starts_on' => '2026-10-08']);
        $status = app(SuspensionStatus::class);

        $this->assertSame([], $status->forPlayers([$p->id], $sameDay), 'a match on the start day does not count');
        $this->assertSame(['served' => 0, 'remaining' => 1, 'active' => true, 'upcoming' => false, 'until' => null], $status->evaluate(collect([$ban]), $next)[$ban->id]);
        $this->assertArrayHasKey($p->id, $status->forPlayers([$p->id], $next));
        $this->assertSame([], $status->forPlayers([$p->id], $after));
    }

    #[Test]
    public function the_query_count_does_not_grow_with_the_list(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $game = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-20']);
        $shirt = 0;
        $count = function (int $players) use ($team, $competition, $game, &$shirt): int {
            $ids = [];
            for ($i = 0; $i < $players; $i++) {
                $p = $this->player($this->categoryOf($team));
                $team->players()->attach($p->id, ['season_start_year' => 2026, 'shirt_number' => ++$shirt]);
                $trigger = $this->game($team, ['competition_id' => $competition->id, 'date' => '2026-10-0'.($i + 1), 'status' => GameStatus::Played]);
                Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'auto', 'kind' => 'matches', 'matches_count' => 2, 'cause' => 'red', 'game_id' => $trigger->id, 'starts_on' => $trigger->date]);
                Suspension::create(['player_id' => $p->id, 'team_id' => $team->id, 'source' => 'manual', 'kind' => 'matches', 'matches_count' => 1, 'starts_on' => '2026-09-01']);
                $ids[] = $p->id;
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(SuspensionStatus::class)->forPlayers($ids, $game);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        Season::startMonth(); // memoised once per request: warm it so both counts compare like with like

        $this->assertSame($count(1), $count(4));
    }

    #[Test]
    public function the_player_page_lists_only_bans_already_in_force(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual', 'kind' => 'matches', 'matches_count' => 2, 'starts_on' => now()->addDays(10)->toDateString(), 'reason' => 'Later']);

        $this->actingAs($this->admin())->getJson(route('games.players.show', ['player' => $p]))
            ->assertOk()->assertJsonCount(0, 'suspensions');
    }

    #[Test]
    public function a_date_ban_that_has_not_started_is_upcoming_and_listed_with_the_active_bans(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        $this->onRoster($team, 2026, [$p]);
        $make = fn (string $from, string $to) => Suspension::create([
            'player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual',
            'kind' => 'dates', 'starts_on' => $from, 'ends_on' => $to,
        ]);
        $past = $make(now()->subDays(20)->toDateString(), now()->subDays(10)->toDateString());
        $current = $make(now()->subDay()->toDateString(), now()->addDay()->toDateString());
        $upcoming = $make(now()->addDays(10)->toDateString(), now()->addDays(20)->toDateString());
        $future = Suspension::create([
            'player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual',
            'kind' => 'matches', 'matches_count' => 1, 'starts_on' => now()->addDays(5)->toDateString(),
        ]);
        $started = Suspension::create([
            'player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual',
            'kind' => 'matches', 'matches_count' => 1, 'starts_on' => now()->subDay()->toDateString(),
        ]);
        $eval = app(SuspensionStatus::class)->evaluate(collect([$past, $current, $upcoming, $future, $started]));

        $this->assertSame([true, true], [$eval[$future->id]['upcoming'], $eval[$future->id]['active']], 'a matches ban with a future start reads not started, like the player page');
        $this->assertSame([false, true], [$eval[$started->id]['upcoming'], $eval[$started->id]['active']]);

        $this->assertSame([false, false, true], [$eval[$past->id]['upcoming'], $eval[$current->id]['upcoming'], $eval[$upcoming->id]['upcoming']]);
        $this->assertSame([false, true, false], [$eval[$past->id]['active'], $eval[$current->id]['active'], $eval[$upcoming->id]['active']]);

        $this->actingAs($this->admin())->get(route('competitions.show', $competition))
            ->assertInertia(fn ($page) => $page->has('suspensions', 5)
                // Active first, then the ones not started, then the served; newest first inside each group.
                ->where('suspensions', fn ($rows) => collect($rows)->pluck('id')->all() === [$started->id, $current->id, $future->id, $upcoming->id, $past->id]));
        $inside = $this->game($team, ['competition_id' => $competition->id, 'date' => now()->addDays(15)->toDateString()]);
        $this->assertArrayHasKey($p->id, app(SuspensionStatus::class)->forPlayers([$p->id], $inside), 'the match-day check still bans on a day inside the range');
    }

    #[Test]
    public function the_suspensions_report_counts_only_bans_in_force_not_the_ones_not_started(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        $base = ['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual'];
        Suspension::create($base + ['kind' => 'matches', 'matches_count' => 1, 'starts_on' => now()->addDays(5)->toDateString()]);
        Suspension::create($base + ['kind' => 'dates', 'starts_on' => now()->addDays(5)->toDateString(), 'ends_on' => now()->addDays(9)->toDateString()]);
        Suspension::create($base + ['kind' => 'matches', 'matches_count' => 1, 'starts_on' => now()->subDay()->toDateString()]);
        Suspension::create($base + ['kind' => 'dates', 'starts_on' => now()->subDays(20)->toDateString(), 'ends_on' => now()->subDays(10)->toDateString()]);

        $report = app(CompetitionSuspensions::class);
        $all = ReportFilters::fromRequest(Request::create('/', 'GET'), $report);
        $active = ReportFilters::fromRequest(Request::create('/', 'GET', ['active' => 1]), $report);

        $this->assertSame(4, $report->summary($all)[0]['value']);
        $this->assertSame(1, $report->summary($all)[1]['value'], 'the active KPI skips both not-started bans');
        $this->assertSame(1, $report->rows($active)->count(), 'the active filter skips both not-started bans');
        $this->assertSame('sort_rank', $report->sortable()['active']);
        $this->assertSame([0, 1, 1, 2], $report->rows($all)->pluck('sort_rank')->sort()->values()->all(), 'in force 2, not started 1, served 0: both kinds of not-started ban sort together');
    }

    #[Test]
    public function a_manual_matches_ban_is_upcoming_relative_to_the_match_it_is_evaluated_at(): void
    {
        $team = $this->team();
        $competition = $this->competition($team, 2026);
        $p = $this->player($this->categoryOf($team));
        $ban = Suspension::create(['player_id' => $p->id, 'competition_id' => $competition->id, 'team_id' => $team->id, 'source' => 'manual',
            'kind' => 'matches', 'matches_count' => 1, 'starts_on' => now()->addDays(5)->toDateString()]);
        $before = $this->game($team, ['competition_id' => $competition->id, 'date' => now()->addDays(2)->toDateString()]);
        $after = $this->game($team, ['competition_id' => $competition->id, 'date' => now()->addDays(8)->toDateString()]);
        $status = app(SuspensionStatus::class);

        $this->assertTrue($status->evaluate(collect([$ban]), $before)[$ban->id]['upcoming']);
        $this->assertFalse($status->evaluate(collect([$ban]), $after)[$ban->id]['upcoming'], 'the same ban has started by a later match');
        $this->assertTrue($status->evaluate(collect([$ban]))[$ban->id]['upcoming'], 'without a match it is relative to today');
    }
}
