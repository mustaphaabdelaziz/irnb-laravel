<?php

namespace Tests\Feature\Handouts;

use App\Models\Role;
use App\Models\User;
use App\Support\PermissionMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Handouts are their own right: a kit manager may not see subscriptions, and back. */
class HandoutRightsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The Vue pages arrive in a later task; the built manifest does not list them yet.
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    #[Test]
    public function handouts_is_a_members_module(): void
    {
        $this->assertContains('handouts', Role::MODULES);
        $this->assertContains('handouts', Role::MODULE_GROUPS['members']);
    }

    #[Test]
    public function every_route_resolves_to_the_handouts_module(): void
    {
        $this->assertSame(['handouts', 'view'], PermissionMap::resolve('handouts.index'));
        $this->assertSame(['handouts', 'view'], PermissionMap::resolve('handouts.show'));
        $this->assertSame(['handouts', 'add'], PermissionMap::resolve('handouts.store'));
        $this->assertSame(['handouts', 'edit'], PermissionMap::resolve('handouts.update'));
        $this->assertSame(['handouts', 'delete'], PermissionMap::resolve('handouts.destroy'));
        $this->assertSame(['handouts', 'edit'], PermissionMap::resolve('handouts.assign'));
        $this->assertSame(['handouts', 'edit'], PermissionMap::resolve('handouts.assignOne'));
        $this->assertSame(['handouts', 'edit'], PermissionMap::resolve('handouts.players.update'));
        $this->assertSame(['handouts', 'edit'], PermissionMap::resolve('handouts.players.destroy'));
        $this->assertSame(['handouts', 'view'], PermissionMap::resolve('handouts.export'));
        $this->assertSame(['handouts', 'view'], PermissionMap::resolve('handouts.print-list'));
        $this->assertSame(['handouts', 'edit'], PermissionMap::resolve('players.handouts.update'));
    }

    #[Test]
    public function a_kit_manager_sees_handouts_but_not_subscriptions(): void
    {
        $kit = $this->userWith(['handouts' => ['view']]);

        $this->actingAs($kit)->get(route('handouts.index'))->assertOk();
        $this->actingAs($kit)->get(route('subscriptions.index'))->assertForbidden();
        $this->actingAs($kit)->post(route('handouts.store'), ['name' => 'X', 'pieces' => [['name' => 'Shirt']]])->assertForbidden();
    }

    #[Test]
    public function a_subscriptions_user_does_not_see_handouts(): void
    {
        $treasurer = $this->userWith(['subscriptions' => ['view', 'add', 'edit', 'delete']]);

        $this->actingAs($treasurer)->get(route('handouts.index'))->assertForbidden();
    }
}
