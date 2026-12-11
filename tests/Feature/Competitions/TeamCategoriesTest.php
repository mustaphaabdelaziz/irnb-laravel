<?php

namespace Tests\Feature\Competitions;

use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Game;
use App\Models\Team;
use App\Models\TrainingSession;
use App\Support\CategoryLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

/** A team takes several equal categories (Minimes play with Cadets). */
class TeamCategoriesTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function categoryOfSport(string $name, ?int $branchId = null): Category
    {
        return Category::create(['name' => $name, 'branch_id' => $branchId ?? $this->sportBranch()->id]);
    }

    private ?int $formatId = null;

    private function payload(array $categoryIds, array $extra = []): array
    {
        $football = $this->sportBranch();
        $this->formatId ??= $this->format($football)->id;

        return $extra + [
            'branch_id' => $football->id, 'category_ids' => $categoryIds, 'name' => 'Équipe A',
            'default_game_format_id' => $this->formatId,
        ];
    }

    #[Test]
    public function an_admin_creates_a_team_of_two_categories(): void
    {
        [$minimes, $cadets] = [$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets')];

        $this->actingAs($this->admin())->post(route('teams.store'), $this->payload([$minimes->id, $cadets->id]))
            ->assertSessionHasNoErrors();

        $team = Team::sole();
        $this->assertEqualsCanonicalizing([$minimes->id, $cadets->id], $team->categoryIds());
        $this->assertSame('Cadets + Minimes', $team->categoryNames());
    }

    #[Test]
    public function a_team_needs_at_least_one_category(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('teams.store'), $this->payload([]))->assertSessionHasErrors('category_ids');
        $this->assertSame(0, Team::count());
    }

    #[Test]
    public function editing_replaces_the_set_and_keeps_a_stored_category_of_another_sport(): void
    {
        $legacy = $this->categoryOfSport('Old', $this->sportBranch('Handball')->id);
        [$minimes, $cadets] = [$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets')];
        $team = $this->team([$legacy, $minimes]);
        $admin = $this->admin();
        $update = fn (array $ids) => $this->actingAs($admin)->put(route('teams.update', $team), [
            'category_ids' => $ids, 'name' => $team->name, 'default_game_format_id' => $team->default_game_format_id,
        ]);

        $update([$legacy->id, $cadets->id])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$legacy->id, $cadets->id], $team->fresh()->categoryIds());

        $update([$cadets->id])->assertSessionHasNoErrors();
        $this->assertSame([$cadets->id], $team->fresh()->categoryIds());

        // Once dropped, the other sport's category cannot come back.
        $update([$cadets->id, $legacy->id])->assertSessionHasErrors('category_ids');
    }

    #[Test]
    public function one_name_twice_in_a_sport_is_refused_only_when_the_teams_share_a_category(): void
    {
        [$minimes, $cadets, $juniors] = [$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets'), $this->categoryOfSport('Juniors')];
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('teams.store'), $this->payload([$minimes->id, $cadets->id]))->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('teams.store'), $this->payload([$cadets->id, $juniors->id]))->assertSessionHasErrors('name');
        $this->actingAs($admin)->post(route('teams.store'), $this->payload([$juniors->id]))->assertSessionHasNoErrors();
        $this->assertSame(2, Team::count());
    }

    #[Test]
    public function the_label_joins_the_categories_in_name_order(): void
    {
        $team = $this->team([$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets')]);
        $team->update(['name' => 'Équipe A']);

        $this->assertSame('Équipe A · Cadets + Minimes', $team->fresh()->labelWith(CategoryLabels::make()));
    }

    #[Test]
    public function the_team_pages_carry_every_category(): void
    {
        [$minimes, $cadets] = [$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets')];
        $team = $this->team([$minimes, $cadets]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('teams.show', $team))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('team.category_ids', [$cadets->id, $minimes->id])
                ->where('team.category', 'Cadets + Minimes'));
        $this->actingAs($admin)->get(route('teams.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('teams.0.category', 'Cadets + Minimes'));
    }

    #[Test]
    public function a_match_cancels_the_training_of_every_team_category_of_its_sport(): void
    {
        [$minimes, $cadets, $juniors] = [$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets'), $this->categoryOfSport('Juniors')];
        $team = $this->team([$minimes, $cadets]);
        $slot = ['branch_id' => $team->branch_id, 'date' => '2027-02-06', 'start_time' => '10:00', 'end_time' => '11:30', 'kind' => SessionKind::Extra, 'state' => SessionState::Planned];
        $sessions = [
            'minimes' => TrainingSession::create(['category_id' => $minimes->id] + $slot),
            'cadets' => TrainingSession::create(['category_id' => $cadets->id] + $slot),
            'juniors' => TrainingSession::create(['category_id' => $juniors->id] + $slot),
        ];

        $this->actingAs($this->admin())->post(route('games.store'), [
            'team_id' => $team->id, 'opponent_id' => $this->opponent()->id, 'date' => '2027-02-06', 'kickoff_time' => '15:00',
            'side' => 'home', 'cancel_training' => true,
        ])->assertSessionHas('success', 'flash.game_created_training_cancelled');

        $this->assertSame(1, Game::count());
        $this->assertSame(SessionState::Cancelled, $sessions['minimes']->fresh()->state);
        $this->assertSame(SessionState::Cancelled, $sessions['cadets']->fresh()->state);
        $this->assertSame(SessionState::Planned, $sessions['juniors']->fresh()->state);
    }

    #[Test]
    public function a_category_on_a_team_is_in_use(): void
    {
        [$minimes, $cadets] = [$this->categoryOfSport('Minimes'), $this->categoryOfSport('Cadets')];
        $this->team([$minimes, $cadets]);

        $this->assertTrue($cadets->isInUse());
        $this->actingAs($this->admin())->delete(route('categories.destroy', $cadets->id))->assertSessionHas('error', 'flash.category_has_teams');
    }

    #[Test]
    public function the_migration_moves_each_teams_category_into_the_link_table_and_keeps_its_history(): void
    {
        $migration = require database_path('migrations/2026_12_11_100000_create_category_team_table.php');
        $category = $this->categoryOfSport('Cadets');
        $team = $this->team($category);
        $this->onRoster($team, 2026, [$this->player($category)]);
        $this->game($team);

        $migration->down();
        $this->assertTrue(Schema::hasColumn('teams', 'category_id'));
        $this->assertSame($category->id, (int) DB::table('teams')->where('id', $team->id)->value('category_id'));

        $migration->up();
        $this->assertFalse(Schema::hasColumn('teams', 'category_id'));
        $this->assertSame([$category->id], $team->fresh()->categoryIds());
        // The SQLite rebuild of teams must not cascade away its roster and matches.
        $this->assertSame(1, DB::table('team_players')->where('team_id', $team->id)->count());
        $this->assertSame(1, Game::where('team_id', $team->id)->count());

        $migration->up();
        $this->assertSame([$category->id], $team->fresh()->categoryIds(), 'a second run changes nothing');
    }
}
