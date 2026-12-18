<?php

namespace Tests\Feature;

use App\Models\CountryState;
use App\Models\Institution;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionListTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function userWith(array $permissions): User
    {
        $role = Role::factory()->create(['permissions' => $permissions]);

        return User::factory()->create(['privileges' => ['user'], 'role_id' => $role->id]);
    }

    private function wilaya(string $code): CountryState
    {
        return CountryState::query()->where('code', $code)->firstOrFail();
    }

    private function usedBy(Institution $institution): void
    {
        $player = Player::create([
            'membership_id' => '6100000001',
            'firstname' => 'U',
            'lastname' => 'Sed',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
        $player->academicYears()->create([
            'academic_year' => 2025,
            'education_level' => 'secondary',
            'institution_id' => $institution->id,
        ]);
    }

    #[Test]
    public function an_institution_is_created_with_its_place(): void
    {
        $this->actingAs($this->admin())->post(route('institutions.store'), [
            'name' => '  Lycée Moufdi Zakaria ',
            'type' => 'secondary',
            'wilaya_id' => $this->wilaya('47')->id,
            'city' => 'Ghardaïa',
            'address' => 'Rue des Palmiers',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.institution_created');

        $this->assertDatabaseHas('institutions', [
            'name' => 'Lycée Moufdi Zakaria',
            'type' => 'secondary',
            'wilaya_id' => $this->wilaya('47')->id,
            'city' => 'Ghardaïa',
            'address' => 'Rue des Palmiers',
        ]);
    }

    #[Test]
    public function only_the_name_is_required_and_the_type_comes_from_the_list(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('institutions.store'), ['name' => '   '])->assertSessionHasErrors('name');
        $this->actingAs($admin)->post(route('institutions.store'), ['name' => 'X', 'type' => 'kindergarten'])->assertSessionHasErrors('type');
        $this->actingAs($admin)->post(route('institutions.store'), ['name' => str_repeat('a', 256)])->assertSessionHasErrors('name');

        $this->actingAs($admin)->post(route('institutions.store'), ['name' => 'CEM El Feth'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('institutions', ['name' => 'CEM El Feth', 'type' => null, 'wilaya_id' => null, 'city' => null]);
    }

    #[Test]
    public function an_uncoded_wilaya_row_is_refused(): void
    {
        $stray = CountryState::query()->create([
            'country_id' => $this->wilaya('01')->country_id,
            'external_id' => null,
            'code' => null,
            'name' => 'Stray Legacy Row',
            'ar_name' => null,
        ]);

        $this->actingAs($this->admin())->post(route('institutions.store'), ['name' => 'X', 'wilaya_id' => $stray->id])
            ->assertSessionHasErrors('wilaya_id');
    }

    #[Test]
    public function the_same_name_and_city_is_allowed_twice(): void
    {
        // The form warns; the server never blocks (owner, 2026-12-18).
        Institution::create(['name' => 'CEM 1', 'city' => 'Alger']);

        $this->actingAs($this->admin())->post(route('institutions.store'), ['name' => 'CEM 1', 'city' => 'Alger'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Institution::count());
    }

    #[Test]
    public function an_institution_is_updated(): void
    {
        $institution = Institution::create(['name' => 'Old', 'city' => 'Alger']);

        $this->actingAs($this->admin())->put(route('institutions.update', $institution), [
            'name' => 'New', 'type' => 'university', 'city' => null,
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.institution_updated');

        $institution->refresh();
        $this->assertSame('New', $institution->name);
        $this->assertSame('university', $institution->type);
        $this->assertNull($institution->city);
    }

    #[Test]
    public function an_unused_institution_is_deleted(): void
    {
        $institution = Institution::create(['name' => 'Unused']);

        $this->actingAs($this->admin())->delete(route('institutions.destroy', $institution))
            ->assertSessionHas('success', 'flash.institution_deleted');

        $this->assertModelMissing($institution);
    }

    #[Test]
    public function an_institution_used_by_a_school_year_is_not_deleted(): void
    {
        $institution = Institution::create(['name' => 'Used']);
        $this->usedBy($institution);

        $this->actingAs($this->admin())->delete(route('institutions.destroy', $institution))
            ->assertSessionHas('error', 'flash.institution_in_use');

        $this->assertModelExists($institution);
    }

    #[Test]
    public function the_quick_add_answers_with_the_slim_institution(): void
    {
        $response = $this->actingAs($this->admin())->postJson(route('institutions.quick.store'), [
            'name' => 'Université de Béjaïa', 'type' => 'university', 'city' => 'Béjaïa',
        ]);

        $id = Institution::where('name', 'Université de Béjaïa')->value('id');
        $response->assertCreated()->assertExactJson(['institution' => [
            'id' => $id, 'name' => 'Université de Béjaïa', 'city' => 'Béjaïa', 'type' => 'university',
        ]]);
    }

    #[Test]
    public function the_quick_add_reports_validation_errors_as_json(): void
    {
        $this->actingAs($this->admin())->postJson(route('institutions.quick.store'), ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    #[Test]
    public function the_geo_lists_come_as_json(): void
    {
        $response = $this->actingAs($this->admin())->getJson(route('institutions.geo'))->assertOk();

        $this->assertCount(58, $response->json('wilayas'));
        $this->assertArrayHasKey((string) $this->wilaya('47')->id, $response->json('communes'));
    }

    #[Test]
    public function the_list_needs_the_institutions_right(): void
    {
        $user = $this->userWith(['venues' => ['view', 'add']]);

        $this->actingAs($user)->get(route('institutions.index'))->assertForbidden();
        $this->actingAs($user)->post(route('institutions.store'), ['name' => 'X'])->assertForbidden();
    }

    #[Test]
    public function the_quick_add_and_the_geo_lists_need_institutions_add(): void
    {
        $viewer = $this->userWith(['institutions' => ['view']]);
        $this->actingAs($viewer)->postJson(route('institutions.quick.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->getJson(route('institutions.geo'))->assertForbidden();

        $adder = $this->userWith(['institutions' => ['view', 'add']]);
        $this->actingAs($adder)->postJson(route('institutions.quick.store'), ['name' => 'X'])->assertCreated();
        $this->actingAs($adder)->getJson(route('institutions.geo'))->assertOk();
    }

    #[Test]
    public function adding_is_recorded_in_the_activity_log_under_the_institutions_list(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('institutions.store'), ['name' => 'A'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->postJson(route('institutions.quick.store'), ['name' => 'B'])->assertCreated();

        $rows = DB::table('activity_logs')->where('user_id', $admin->id)
            ->where('action', ActivityAction::SETTING_ITEM_CREATED)->get();

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('institutions', json_decode((string) $row->properties, true)['kind'] ?? null);
        }
    }

    #[Test]
    public function the_role_editor_lists_institutions_with_the_config_lists(): void
    {
        $this->assertContains('institutions', Role::MODULE_GROUPS['config']);
        $this->assertSame(['view', 'add', 'edit', 'delete'], Role::allPermissions()['institutions']);
    }

    #[Test]
    public function the_grant_migration_gives_system_roles_the_institutions_right_only(): void
    {
        $system = Role::factory()->create(['is_system' => true, 'permissions' => ['players' => ['view']]]);
        $other = Role::factory()->create(['is_system' => false, 'permissions' => ['players' => ['view']]]);
        $kept = Role::factory()->create(['is_system' => true, 'permissions' => ['institutions' => ['view']]]);

        (require database_path('migrations/2026_12_18_100002_grant_institution_permissions.php'))->up();

        $this->assertSame(['view', 'add', 'edit', 'delete'], $system->fresh()->permissions['institutions']);
        $this->assertSame(['view'], $system->fresh()->permissions['players']);
        $this->assertArrayNotHasKey('institutions', $other->fresh()->permissions);
        $this->assertSame(['view'], $kept->fresh()->permissions['institutions'], 'a right already set is left alone');
    }

    #[Test]
    public function the_list_shows_institutions_by_name_with_their_use_and_place(): void
    {
        $lycee = Institution::create([
            'name' => 'Lycée Moufdi Zakaria', 'type' => 'secondary',
            'wilaya_id' => $this->wilaya('47')->id, 'city' => 'Ghardaïa',
        ]);
        Institution::create(['name' => 'CEM El Feth']);
        $this->usedBy($lycee);

        $this->actingAs($this->admin())->get(route('institutions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Settings/Institutions')
                ->where('institutions.0.name', 'CEM El Feth')
                ->where('institutions.0.academic_years_count', 0)
                ->where('institutions.1.name', 'Lycée Moufdi Zakaria')
                ->where('institutions.1.academic_years_count', 1)
                ->where('institutions.1.wilaya.code', '47')
                ->has('known', 2)
                ->has('wilayas', 58)
                ->where('filters.search', ''));
    }

    #[Test]
    public function the_search_ignores_hamza_and_also_matches_the_city(): void
    {
        Institution::create(['name' => 'ثانوية الإخوة عمارة', 'city' => 'Béjaïa']);
        Institution::create(['name' => 'CEM El Feth', 'city' => 'Ghardaïa']);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('institutions.index', ['search' => 'الاخوة']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('institutions', 1)
                ->where('institutions.0.name', 'ثانوية الإخوة عمارة')
                ->has('known', 2));

        $this->actingAs($admin)->get(route('institutions.index', ['search' => 'Ghard']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('institutions', 1)
                ->where('institutions.0.name', 'CEM El Feth'));
    }
}
