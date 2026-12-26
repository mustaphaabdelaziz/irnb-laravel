<?php

namespace Tests\Feature\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * services.branch_id / category_id / group_id move into link tables (2026-12-26).
 * No wrapping transaction: on SQLite dropping a column rebuilds the services
 * table, and only outside a transaction are foreign keys switched off for it
 * (inside one, the rebuild would cascade away the links just copied). So no
 * RefreshDatabase here: each test migrates its own fresh in-memory database.
 */
class ServiceMultiTagsMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate');
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_26_200000_service_multi_tags.php');
    }

    #[Test]
    public function the_single_tags_are_copied_into_the_lists_and_back(): void
    {
        $swim = Branch::create(['name' => 'Natation']);
        $u12 = Category::create(['name' => 'U12', 'branch_id' => $swim->id]);
        $group = TrainingGroup::create(['branch_id' => $swim->id, 'category_id' => $u12->id, 'name' => 'Groupe A']);
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $migration = $this->migration();

        $migration->down();
        $this->assertTrue(Schema::hasColumns('services', ['branch_id', 'category_id', 'group_id']));
        $this->assertFalse(Schema::hasTable('service_branch'));
        $tagged = DB::table('services')->insertGetId([
            'supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500,
            'branch_id' => $swim->id, 'category_id' => $u12->id, 'group_id' => $group->id, 'is_active' => true,
        ]);
        $plain = DB::table('services')->insertGetId(['supplier_id' => $supplier->id, 'name' => 'Bus', 'default_price' => 1, 'is_active' => true]);
        DB::table('service_trips')->insert(['service_id' => $tagged, 'date' => '2026-12-22', 'price' => 1500]);

        $migration->up();
        $this->assertFalse(Schema::hasColumn('services', 'branch_id'));
        $this->assertFalse(Schema::hasColumn('services', 'category_id'));
        $this->assertFalse(Schema::hasColumn('services', 'group_id'));
        $this->assertSame([[$tagged, $swim->id]], DB::table('service_branch')->get()->map(fn ($r) => [(int) $r->service_id, (int) $r->branch_id])->all());
        $this->assertSame([[$tagged, $u12->id]], DB::table('service_category')->get()->map(fn ($r) => [(int) $r->service_id, (int) $r->category_id])->all());
        $this->assertSame([[$tagged, $group->id]], DB::table('service_group')->get()->map(fn ($r) => [(int) $r->service_id, (int) $r->group_id])->all());
        // The rebuild kept every service and trip.
        $this->assertSame(2, DB::table('services')->count());
        $this->assertSame(1, DB::table('service_trips')->count());

        // Back: the lowest id of each list returns to the column.
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $swim->id]);
        DB::table('service_category')->insert(['service_id' => $tagged, 'category_id' => $u14->id]);
        $migration->down();
        $row = DB::table('services')->find($tagged);
        $this->assertSame([$swim->id, $u12->id, $group->id], [(int) $row->branch_id, (int) $row->category_id, (int) $row->group_id]);
        $this->assertNull(DB::table('services')->find($plain)->branch_id);
        $this->assertSame(1, DB::table('service_trips')->count());

        $migration->up();
        $this->assertSame(1, DB::table('service_branch')->count());
    }

    #[Test]
    public function the_links_follow_a_deleted_service_or_tag(): void
    {
        $swim = Branch::create(['name' => 'Natation']);
        $foot = Branch::create(['name' => 'Football']);
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus']);
        $service->branches()->sync([$swim->id, $foot->id]);

        $foot->delete();
        $this->assertSame([$swim->id], $service->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all());

        $service->delete();
        $this->assertSame(0, DB::table('service_branch')->count());
    }
}
