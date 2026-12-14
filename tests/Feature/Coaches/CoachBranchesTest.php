<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\Branch;
use App\Models\Coach;
use App\Models\User;
use App\Support\Season;
use App\Support\UiLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

/** A coach's branches: picked on the coach form, shown in lists and pickers, filled once from slots, sessions and teams. */
class CoachBranchesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, CompetitionFixtures, RefreshDatabase {
        CoachPresenceFixtures::coach insteadof CompetitionFixtures;
    }

    private Branch $swim;

    private Branch $judo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $this->judo = Branch::create(['name' => 'Judo', 'code' => 'JU']);
    }

    private function editor(): User
    {
        return $this->userWith(['coaches' => ['view', 'add', 'edit']]);
    }

    private function pivot(Coach $coach): array
    {
        return DB::table('branch_coach')->where('coach_id', $coach->id)->orderBy('branch_id')->pluck('branch_id')->map(fn ($id) => (int) $id)->all();
    }

    #[Test]
    public function a_new_coach_keeps_the_picked_branches_and_the_list_shows_them(): void
    {
        $this->actingAs($this->editor())->post(route('coaches.store'), [
            'kind' => 'external', 'name' => 'Walid Karboua', 'branch_ids' => [$this->judo->id, $this->swim->id],
        ])->assertSessionHasNoErrors();

        $coach = Coach::where('name', 'Walid Karboua')->sole();
        $this->assertSame([$this->swim->id, $this->judo->id], $this->pivot($coach));

        $this->get(route('coaches.index'))->assertInertia(fn (Assert $page) => $page
            ->where('coaches.0.branch_ids', [$this->swim->id, $this->judo->id])
            ->where('coaches.0.branch_names', [$this->swim->localized_name, $this->judo->localized_name]));
    }

    #[Test]
    public function an_edit_replaces_the_branches_keeps_them_when_not_sent_and_clears_them_when_empty(): void
    {
        $coach = $this->coach(['name' => 'Walid Karboua']);
        $coach->branches()->attach($this->swim->id);
        $this->actingAs($this->editor());
        $base = ['kind' => 'external', 'name' => 'Walid Karboua'];

        $this->put(route('coaches.update', $coach), $base + ['branch_ids' => [$this->judo->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->judo->id], $this->pivot($coach));

        $this->put(route('coaches.update', $coach), $base)->assertSessionHasNoErrors();
        $this->assertSame([$this->judo->id], $this->pivot($coach));

        $this->put(route('coaches.update', $coach), $base + ['branch_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame([], $this->pivot($coach));
    }

    #[Test]
    public function an_unknown_branch_is_refused_and_nothing_is_saved(): void
    {
        $coach = $this->coach(['name' => 'Walid Karboua']);
        $coach->branches()->attach($this->swim->id);

        $this->actingAs($this->editor())
            ->put(route('coaches.update', $coach), ['kind' => 'external', 'name' => 'Renamed', 'branch_ids' => [999999]])
            ->assertSessionHasErrors('branch_ids.0');

        $this->assertSame('Walid Karboua', $coach->fresh()->name);
        $this->assertSame([$this->swim->id], $this->pivot($coach));
    }

    #[Test]
    public function the_coach_page_shows_the_branches(): void
    {
        $coach = $this->coach(['name' => 'Walid Karboua']);
        $coach->branches()->attach([$this->judo->id, $this->swim->id]);

        $this->actingAs($this->editor())->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page->where('coach.branch_names', [$this->swim->localized_name, $this->judo->localized_name]));
    }

    #[Test]
    public function pickers_put_the_branches_before_the_kind(): void
    {
        $walid = $this->coach(['name' => 'A Walid', 'is_paid' => true, 'default_rate' => 1000]);
        $walid->branches()->attach($this->swim->id);
        $this->coach(['name' => 'B Karim']);
        $kind = UiLang::get('coach.kind.'.CoachKind::External->value);

        $this->actingAs(User::factory()->admin()->create())->get(route('coaches.legacy-names.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('coachOptions.0.description', $this->swim->localized_name.' · '.$kind)
                ->where('coachOptions.1.description', $kind));

        $this->get(route('attendance.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('coachOptions.0.description', $this->swim->localized_name.' · '.$kind));
    }

    #[Test]
    public function the_migration_fills_branches_from_slots_sessions_and_teams_once(): void
    {
        $u15 = $this->category();
        $slotCoach = $this->coach();
        $this->slot($u15, 1, ['branch_id' => $this->swim->id])->coaches()->attach($slotCoach->id, ['role' => 'head']);
        $clubWide = $this->coach();
        $this->slot($u15, 2)->coaches()->attach($clubWide->id, ['role' => 'head']);
        $sessionCoach = $this->coach();
        $this->line($this->training($u15, '2026-11-10', ['branch_id' => $this->judo->id]), $sessionCoach);
        $teamCoach = $this->coach();
        $this->team(null, ['branch_id' => $this->judo->id])->coaches()->attach($teamCoach->id, ['season_start_year' => Season::current()->startYear, 'role' => 'head']);
        $kept = $this->coach();
        $kept->branches()->attach($this->swim->id);
        $this->line($this->training($u15, '2026-11-11', ['branch_id' => $this->swim->id]), $kept);

        $fill = fn () => (require database_path('migrations/2026_12_15_100000_create_branch_coach_table.php'))->fill();
        $fill();
        $fill();

        $this->assertSame([$this->swim->id], $this->pivot($slotCoach));
        $this->assertSame([], $this->pivot($clubWide));
        $this->assertSame([$this->judo->id], $this->pivot($sessionCoach));
        $this->assertSame([$this->judo->id], $this->pivot($teamCoach));
        $this->assertSame([$this->swim->id], $this->pivot($kept));
    }

    #[Test]
    public function deleting_a_coach_or_a_branch_drops_its_rows(): void
    {
        $coach = $this->coach();
        $coach->branches()->attach([$this->swim->id, $this->judo->id]);

        $this->judo->delete();
        $this->assertSame([$this->swim->id], $this->pivot($coach));

        $coach->delete();
        $this->assertSame(0, DB::table('branch_coach')->count());
    }
}
