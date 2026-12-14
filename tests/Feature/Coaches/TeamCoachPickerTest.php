<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\Coach;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class TeamCoachPickerTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    #[Test]
    public function the_team_page_offers_active_coaches_of_any_kind_and_keeps_an_assigned_inactive_one(): void
    {
        $season = Season::current()->startYear;
        $team = $this->team();
        $walid = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua']);
        $old = Coach::create(['kind' => CoachKind::External, 'name' => 'Old Coach', 'is_active' => false]);
        Coach::create(['kind' => CoachKind::External, 'name' => 'Gone Coach', 'is_active' => false]);
        $team->coaches()->attach($old->id, ['season_start_year' => $season, 'role' => 'assistant']);

        $this->actingAs($this->admin())->get(route('teams.show', $team))
            ->assertInertia(fn (Assert $page) => $page
                ->where('coaches', [['coach_id' => $old->id, 'role' => 'assistant']])
                ->where('coachOptions', fn ($options) => collect($options)->pluck('label')->sort()->values()->all() === ['Old Coach', 'Walid Karboua'])
                ->missing('users'));
    }

    #[Test]
    public function an_admin_assigns_an_outside_coach_and_the_list_shows_head_coaches(): void
    {
        $season = Season::current()->startYear;
        $team = $this->team();
        $walid = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua']);

        $this->actingAs($this->admin())->put(route('teams.coaches.update', $team), [
            'season' => $season, 'coaches' => [['coach_id' => $walid->id, 'role' => 'head']],
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.team_coaches_saved');

        $this->actingAs($this->admin())->get(route('teams.index'))
            ->assertInertia(fn (Assert $page) => $page->where('teams.0.head_coaches', ['Walid Karboua']));
    }

    #[Test]
    public function an_inactive_coach_not_yet_on_the_team_is_refused(): void
    {
        $team = $this->team();
        $old = Coach::create(['kind' => CoachKind::External, 'name' => 'Old Coach', 'is_active' => false]);

        $this->actingAs($this->admin())->put(route('teams.coaches.update', $team), [
            'season' => 2026, 'coaches' => [['coach_id' => $old->id, 'role' => 'head']],
        ])->assertSessionHasErrors('coaches.0.coach_id');
    }
}
