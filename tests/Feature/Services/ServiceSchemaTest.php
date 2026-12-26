<?php

namespace Tests\Feature\Services;

use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Support\PermissionMap;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function service(): Service
    {
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);

        return Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500]);
    }

    #[Test]
    public function a_service_has_trips_with_frozen_prices(): void
    {
        $service = $this->service();
        $trip = $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);

        $this->assertTrue($service->is_active);
        $this->assertSame('1500.00', $service->default_price);
        $this->assertSame('1500.00', $trip->price);
        $this->assertSame('Transport Amine', $service->supplier->name);
        $this->assertTrue($service->isInUse());
        $this->assertTrue($service->supplier->isInUse());
        $this->assertSame(['training_session', 'game', 'activity'], ServiceTrip::LINK_TYPES);
    }

    #[Test]
    public function the_same_linked_item_cannot_be_logged_twice_but_unlinked_trips_can(): void
    {
        $service = $this->service();
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => 7]);

        $this->expectException(QueryException::class);
        $service->trips()->create(['date' => '2026-12-22', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => 7]);
    }

    #[Test]
    public function a_supplier_with_a_service_cannot_be_deleted(): void
    {
        $service = $this->service();

        $this->expectException(QueryException::class);
        $service->supplier->delete();
    }

    #[Test]
    public function services_is_a_finance_permission_module(): void
    {
        $this->assertContains('services', Role::MODULES);
        $this->assertContains('services', Role::MODULE_GROUPS['finance']);
        $this->assertSame(['services', 'view'], PermissionMap::resolve('services.index'));
        $this->assertSame(['services', 'view'], PermissionMap::resolve('services.show'));
        $this->assertSame(['services', 'view'], PermissionMap::resolve('services.link-options'));
        $this->assertSame(['services', 'add'], PermissionMap::resolve('services.trips.store'));
        $this->assertSame(['services', 'edit'], PermissionMap::resolve('services.trips.update'));
        $this->assertSame(['services', 'delete'], PermissionMap::resolve('services.trips.destroy'));
    }

    #[Test]
    public function the_grant_migration_gives_system_roles_the_services_rights_once(): void
    {
        $system = Role::factory()->create(['is_system' => true, 'permissions' => ['players' => ['view']]]);
        $custom = Role::factory()->create(['is_system' => false, 'permissions' => ['players' => ['view']]]);
        $limited = Role::factory()->create(['is_system' => true, 'permissions' => ['services' => ['view']]]);

        (require database_path('migrations/2026_12_25_100001_grant_service_permissions.php'))->up();

        $this->assertSame(['view', 'add', 'edit', 'delete'], $system->fresh()->permissions['services']);
        $this->assertArrayNotHasKey('services', $custom->fresh()->permissions);
        // Already set: left as the club chose.
        $this->assertSame(['view'], $limited->fresh()->permissions['services']);
    }
}
