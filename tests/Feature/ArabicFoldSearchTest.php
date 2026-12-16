<?php

namespace Tests\Feature;

use App\Models\EquipmentCatalog;
use App\Models\User;
use App\Support\ArabicFold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Every text search outside the players list folds Arabic spelling like the player search. */
class ArabicFoldSearchTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['privileges' => ['admin'], 'is_active' => true, 'email_verified_at' => now()]);
    }

    #[Test]
    public function the_term_folds_hamza_taa_yaa_and_harakat_but_keeps_case(): void
    {
        $this->assertSame('ابراهيم', ArabicFold::term('إبراهيم'));
        $this->assertSame('كره', ArabicFold::term('كُرَة'));
        $this->assertSame('موسي', ArabicFold::term('موسى'));
        $this->assertSame('Ballon', ArabicFold::term('Ballon'));
    }

    #[Test]
    public function the_macro_matches_every_spelling_on_the_database(): void
    {
        $id = EquipmentCatalog::create(['name' => 'كُرة إحماء', 'category' => 'أدوات'])->id;

        foreach (['كرة احماء', 'كره', 'إحماء', 'احماء', 'ادوات'] as $typed) {
            $this->assertEquals(
                [$id],
                DB::table('equipment_catalogs')->where(fn ($q) => $q->whereFolded('name', $typed)->orWhereFolded('category', $typed))->pluck('id')->all(),
                "«{$typed}» should find the ball",
            );
        }
        $this->assertSame(0, EquipmentCatalog::query()->whereFolded('name', 'قميص')->count());
    }

    #[Test]
    public function the_equipment_catalog_search_ignores_hamza(): void
    {
        EquipmentCatalog::create(['name' => 'أقماع تدريب', 'category' => 'Training']);
        EquipmentCatalog::create(['name' => 'Ballon', 'category' => 'Match']);

        $this->actingAs($this->admin())
            ->get(route('equipment.catalogs.index', ['search' => 'اقماع']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('catalogs.data.0.name', 'أقماع تدريب')
                ->count('catalogs.data', 1));
    }

    #[Test]
    public function the_users_search_ignores_hamza(): void
    {
        $admin = $this->admin();
        User::factory()->create(['firstname' => 'إسماعيل', 'lastname' => 'بكير', 'username' => 'ismail']);

        $this->actingAs($admin)
            ->get(route('users.index', ['search' => 'اسماعيل']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->count('users.data', 1)
                ->where('users.data.0.username', 'ismail'));
    }
}
