<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachKind;
use App\Models\BoardMember;
use App\Models\Coach;
use App\Models\Role;
use App\Models\User;
use App\Support\Season;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class CoachCrudTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    #[Test]
    public function coaches_is_a_permission_module_in_the_members_group(): void
    {
        $this->assertContains('coaches', Role::MODULES);
        $this->assertContains('coaches', Role::MODULE_GROUPS['members']);
    }

    #[Test]
    public function the_list_needs_the_coaches_right_and_hides_money_without_finance(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid Karboua', 'is_paid' => true, 'default_rate' => 1000, 'rib' => '00100000000000001234']);
        $team = $this->team(null, ['name' => 'Seniors']);
        $team->coaches()->attach($coach->id, ['season_start_year' => Season::current()->startYear, 'role' => 'head']);

        $this->actingAs($this->userWith([]))->get(route('coaches.index'))->assertForbidden();

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/Index')
                ->where('coaches.0.name', 'Walid Karboua')
                // Paid / volunteer is a money status too (money gate, D3).
                ->missing('coaches.0.is_paid')
                ->where('coaches.0.in_use', true)
                ->where('coaches.0.teams', ['Seniors'])
                ->missing('coaches.0.default_rate')
                ->missing('coaches.0.rib')
                ->where('canSeeMoney', false));

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))->get(route('coaches.index'))
            ->assertInertia(fn (Assert $page) => $page->where('coaches.0.default_rate', '1000.00')->where('coaches.0.is_paid', true)->where('canSeeMoney', true));
    }

    #[Test]
    public function an_outside_coach_is_created_with_money_only_when_allowed(): void
    {
        $payload = ['kind' => 'external', 'name' => 'Walid Karboua', 'phone' => '0550000001', 'is_paid' => true, 'default_rate' => 1000, 'withholding_rate' => 10, 'rib' => '0010 0000 0000 0000 1234'];

        $this->actingAs($this->userWith(['coaches' => ['view', 'add']]))->post(route('coaches.store'), $payload)
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_created');
        $plain = Coach::where('name', 'Walid Karboua')->firstOrFail();
        $this->assertFalse($plain->is_paid);
        $this->assertNull($plain->default_rate);
        $plain->delete();

        $this->actingAs($this->userWith(['coaches' => ['view', 'add'], 'finance' => ['view', 'edit']]))->post(route('coaches.store'), $payload)
            ->assertSessionHasNoErrors();
        $paid = Coach::where('name', 'Walid Karboua')->firstOrFail();
        $this->assertTrue($paid->is_paid);
        $this->assertSame('1000.00', $paid->default_rate);
        $this->assertSame('10.00', $paid->withholding_rate);
        $this->assertSame('00100000000000001234', $paid->rib);
    }

    #[Test]
    public function each_kind_needs_its_person_and_a_person_is_one_coach_only(): void
    {
        $admin = $this->admin();
        $player = $this->player($this->category());
        $member = BoardMember::create(['name' => 'M', 'player_id' => $player->id, 'role' => 'member']);
        $user = User::factory()->create(['firstname' => 'Samir', 'lastname' => 'Coach']);

        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'external'])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'player'])->assertSessionHasErrors('player_id');
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'board_member'])->assertSessionHasErrors('board_member_id');
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'user'])->assertSessionHasErrors('user_id');

        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'player', 'player_id' => $player->id])->assertSessionHasNoErrors();
        $this->assertSame($player->fullname, Coach::where('player_id', $player->id)->value('name'));
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'player', 'player_id' => $player->id])->assertSessionHasErrors('player_id');

        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'board_member', 'board_member_id' => $member->id])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'user', 'user_id' => $user->id])->assertSessionHasNoErrors();
        $this->assertSame('Samir Coach', Coach::where('kind', 'user')->value('name'));
        $this->actingAs($admin)->post(route('coaches.store'), ['kind' => 'external', 'name' => 'X', 'user_id' => $user->id])->assertSessionHasErrors('user_id');
    }

    #[Test]
    public function editing_without_finance_keeps_the_money_fields(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid', 'is_paid' => true, 'default_rate' => 1000]);

        $this->actingAs($this->userWith(['coaches' => ['view', 'edit']]))->put(route('coaches.update', $coach), [
            'kind' => 'external', 'name' => 'Walid Karboua', 'is_paid' => false, 'default_rate' => 0, 'is_active' => true,
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_updated');

        $coach->refresh();
        $this->assertSame('Walid Karboua', $coach->name);
        $this->assertTrue($coach->is_paid);
        $this->assertSame('1000.00', $coach->default_rate);
    }

    #[Test]
    public function a_scoped_coach_login_cannot_change_coach_files(): void
    {
        $login = $this->coach(['coaches' => ['view', 'add', 'edit', 'delete']]);
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid']);

        $this->actingAs($login)->get(route('coaches.index'))->assertOk();
        $this->actingAs($login)->post(route('coaches.store'), ['kind' => 'external', 'name' => 'New'])->assertForbidden();
        $this->actingAs($login)->put(route('coaches.update', $coach), ['kind' => 'external', 'name' => 'Changed'])->assertForbidden();
        $this->actingAs($login)->delete(route('coaches.destroy', $coach))->assertForbidden();

        $this->assertSame('Walid', $coach->fresh()->name);
        $this->assertSame(1, Coach::where('kind', 'external')->count());
    }

    #[Test]
    public function finance_edit_without_finance_view_leaves_money_alone(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid', 'is_paid' => true, 'default_rate' => 1000, 'withholding_rate' => 5]);
        $user = $this->userWith(['coaches' => ['view', 'edit'], 'finance' => ['edit']]);

        $this->actingAs($user)->put(route('coaches.update', $coach), [
            'kind' => 'external', 'name' => 'Walid', 'is_paid' => false, 'default_rate' => 0, 'withholding_rate' => 0,
        ])->assertSessionHasNoErrors();

        $coach->refresh();
        $this->assertTrue($coach->is_paid);
        $this->assertSame('1000.00', $coach->default_rate);
        $this->assertSame('5.00', $coach->withholding_rate);
        $this->actingAs($user)->get(route('coaches.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canEditMoney', false));
    }

    #[Test]
    public function finance_view_and_edit_updates_money_and_cleans_the_rib(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid', 'is_paid' => true, 'default_rate' => 1000]);
        $user = $this->userWith(['coaches' => ['view', 'edit'], 'finance' => ['view', 'edit']]);

        $this->actingAs($user)->put(route('coaches.update', $coach), [
            'kind' => 'external', 'name' => 'Walid', 'is_paid' => true, 'default_rate' => 1200, 'withholding_rate' => 10, 'rib' => '0010 0000 0000 0000 1234',
        ])->assertSessionHasNoErrors();

        $coach->refresh();
        $this->assertSame('1200.00', $coach->default_rate);
        $this->assertSame('10.00', $coach->withholding_rate);
        $this->assertSame('00100000000000001234', $coach->rib);
    }

    #[Test]
    public function an_update_without_is_active_keeps_an_inactive_coach_inactive(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid', 'is_active' => false]);

        $this->actingAs($this->userWith(['coaches' => ['view', 'edit']]))->put(route('coaches.update', $coach), [
            'kind' => 'external', 'name' => 'Walid K',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($coach->fresh()->is_active);
        $this->assertSame('Walid K', $coach->fresh()->name);
    }

    #[Test]
    public function a_coach_on_a_team_is_not_deleted(): void
    {
        $coach = Coach::create(['kind' => CoachKind::External, 'name' => 'Walid']);
        $this->team()->coaches()->attach($coach->id, ['season_start_year' => 2026, 'role' => 'head']);
        $free = Coach::create(['kind' => CoachKind::External, 'name' => 'Free']);

        $this->actingAs($this->admin())->delete(route('coaches.destroy', $coach))->assertSessionHas('error', 'flash.coach_in_use');
        $this->assertModelExists($coach);

        $this->actingAs($this->admin())->delete(route('coaches.destroy', $free))->assertSessionHas('success', 'flash.coach_deleted');
        $this->assertModelMissing($free);
    }

    #[Test]
    public function system_roles_get_every_coaches_right_and_others_none(): void
    {
        $system = Role::factory()->create(['is_system' => true, 'permissions' => ['players' => ['view']]]);
        $other = Role::factory()->create(['is_system' => false, 'permissions' => ['players' => ['view']]]);

        (require database_path('migrations/2026_12_14_100002_grant_coach_permissions.php'))->up();

        $this->assertSame(['view', 'add', 'edit', 'delete'], $system->fresh()->permissions['coaches']);
        $this->assertArrayNotHasKey('coaches', $other->fresh()->permissions);
    }
}
