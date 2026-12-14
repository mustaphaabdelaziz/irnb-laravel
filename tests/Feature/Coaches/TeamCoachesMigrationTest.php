<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\Coach;
use App\Models\User;
use App\Services\Competitions\TeamAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class TeamCoachesMigrationTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_14_100001_move_team_coaches_to_coaches.php');
    }

    #[Test]
    public function existing_user_coaches_become_coach_files_and_keep_their_teams(): void
    {
        $this->migration()->down();
        $team = $this->team();
        $other = $this->team();
        $samir = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);
        $karim = User::factory()->create(['firstname' => 'Karim', 'lastname' => 'Aide']);
        DB::table('team_coaches')->insert([
            ['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => $samir->id, 'role' => 'head', 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => $karim->id, 'role' => 'assistant', 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => $other->id, 'season_start_year' => 2025, 'user_id' => $samir->id, 'role' => 'head', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->migration()->up();

        $this->assertFalse(Schema::hasColumn('team_coaches', 'user_id'));
        $this->assertSame(2, Coach::count());
        $samirCoach = Coach::where('user_id', $samir->id)->firstOrFail();
        $this->assertSame(CoachKind::User, $samirCoach->kind);
        $this->assertSame('Samir Coach', $samirCoach->name);
        $this->assertFalse($samirCoach->is_paid);
        $this->assertSame(['head'], $team->coachesFor(2026)->where('coaches.id', $samirCoach->id)->get()->pluck('pivot.role')->all());
        $this->assertSame(1, $other->coachesFor(2025)->count());
    }

    #[Test]
    public function running_it_again_changes_nothing(): void
    {
        $team = $this->team();
        $this->assignCoach($team, User::factory()->create(), 2026);
        $before = DB::table('team_coaches')->get()->toArray();

        $this->migration()->up();

        $this->assertEquals($before, DB::table('team_coaches')->get()->toArray());
        $this->assertSame(1, Coach::count());
    }

    #[Test]
    public function a_coach_login_still_manages_only_its_own_team(): void
    {
        $mine = $this->team();
        $theirs = $this->team();
        $login = $this->coach();
        $this->assignCoach($mine, $login, 2026);

        $this->assertTrue(TeamAccess::canManage($login, $mine, 2026));
        $this->assertFalse(TeamAccess::canManage($login, $theirs, 2026));
        $this->assertSame([$mine->id], TeamAccess::manageableTeamIds($login, 2026));
    }

    #[Test]
    public function an_outside_coach_on_a_team_gives_nobody_access(): void
    {
        $team = $this->team();
        $outside = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid']);
        $team->coaches()->attach($outside->id, ['season_start_year' => 2026, 'role' => 'head']);
        $login = $this->coach();

        $this->assertFalse(TeamAccess::canManage($login, $team, 2026));
        $this->assertSame([], TeamAccess::manageableTeamIds($login, 2026));
    }

    #[Test]
    public function a_leftover_new_table_from_a_crashed_run_does_not_break_it(): void
    {
        $this->migration()->down();
        $team = $this->team();
        $samir = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);
        DB::table('team_coaches')->insert(['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => $samir->id, 'role' => 'head', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('team_coaches_new', fn ($table) => $table->id());

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('team_coaches_new'));
        $this->assertSame(1, DB::table('team_coaches')->count());
        $this->assertTrue(Schema::hasColumn('team_coaches', 'coach_id'));
        $this->assertTrue(Schema::hasIndex('team_coaches', 'team_coaches_team_season_coach_unique', 'unique'));
    }

    #[Test]
    public function a_crash_between_drop_and_rename_is_recovered(): void
    {
        $team = $this->team();
        $this->assignCoach($team, User::factory()->create(), 2026);
        Schema::rename('team_coaches', 'team_coaches_new');
        $this->assertFalse(Schema::hasTable('team_coaches'));

        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('team_coaches'));
        $this->assertFalse(Schema::hasTable('team_coaches_new'));
        $this->assertTrue(Schema::hasColumn('team_coaches', 'coach_id'));
        $this->assertSame(1, DB::table('team_coaches')->count());
    }

    #[Test]
    public function rows_of_a_deleted_user_are_skipped(): void
    {
        $this->migration()->down();
        $team = $this->team();
        $samir = User::factory()->create();
        DB::table('team_coaches')->insert([
            ['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => $samir->id, 'role' => 'head', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::statement(DB::getDriverName() === 'sqlite' ? 'PRAGMA defer_foreign_keys = ON' : 'SET FOREIGN_KEY_CHECKS = 0');
        DB::table('team_coaches')->insert(['team_id' => $team->id, 'season_start_year' => 2026, 'user_id' => 99999, 'role' => 'assistant', 'created_at' => now(), 'updated_at' => now()]);
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->assertSame(2, DB::table('team_coaches')->count());

        $this->migration()->up();

        $this->assertSame(1, DB::table('team_coaches')->count());
        $this->assertSame(1, Coach::count());
    }

    #[Test]
    public function the_unique_index_name_fits_mysql(): void
    {
        foreach (Schema::getIndexes('team_coaches') as $index) {
            $this->assertLessThanOrEqual(64, strlen($index['name']));
        }
        $this->assertTrue(Schema::hasIndex('team_coaches', 'team_coaches_team_season_coach_unique', 'unique'));
    }
}
