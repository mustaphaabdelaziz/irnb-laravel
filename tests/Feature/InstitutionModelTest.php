<?php

namespace Tests\Feature;

use App\Models\CountryState;
use App\Models\Institution;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionModelTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function year(array $attributes = []): PlayerAcademicYear
    {
        $player = Player::create([
            'membership_id' => '60'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'A',
            'lastname' => 'Student',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);

        return $player->academicYears()->create(array_merge(
            ['academic_year' => 2025, 'education_level' => 'secondary'],
            $attributes,
        ));
    }

    #[Test]
    public function the_five_types_are_in_school_order(): void
    {
        $this->assertSame(['primary', 'middle', 'secondary', 'university', 'vocational'], Institution::TYPES);
    }

    #[Test]
    public function a_linked_year_shows_the_institution_name_and_city(): void
    {
        $lycee = Institution::create(['name' => 'Lycée Ibn Khaldoun', 'type' => 'secondary', 'city' => 'Béjaïa']);
        $year = $this->year(['institution' => 'old typed text', 'institution_id' => $lycee->id]);

        $this->assertSame('Lycée Ibn Khaldoun (Béjaïa)', $year->fresh()->institutionLabel());
        $this->assertSame('Lycée Ibn Khaldoun (Béjaïa)', $year->fresh()->toArray()['institution_label']);
    }

    #[Test]
    public function an_institution_without_a_city_shows_its_name_alone(): void
    {
        $cem = Institution::create(['name' => 'CEM El Feth']);

        $this->assertSame('CEM El Feth', $cem->label());
        $this->assertSame('CEM El Feth', $this->year(['institution_id' => $cem->id])->fresh()->institutionLabel());
    }

    #[Test]
    public function an_unlinked_year_falls_back_to_the_old_text(): void
    {
        $this->assertSame('Lycée El Khansa', $this->year(['institution' => '  Lycée El Khansa '])->fresh()->institutionLabel());
        PlayerAcademicYear::query()->delete();
        $this->assertNull($this->year(['institution' => '   '])->fresh()->institutionLabel());
        PlayerAcademicYear::query()->delete();
        $this->assertNull($this->year()->fresh()->institution_label);
    }

    #[Test]
    public function an_institution_knows_its_wilaya_and_whether_a_year_uses_it(): void
    {
        $ghardaia = CountryState::query()->where('code', '47')->firstOrFail();
        $institution = Institution::create(['name' => 'Lycée Moufdi Zakaria', 'wilaya_id' => $ghardaia->id, 'city' => 'Ghardaïa']);

        $this->assertSame('47', $institution->wilaya->code);
        $this->assertFalse($institution->isInUse());

        $this->year(['institution_id' => $institution->id]);
        $this->assertTrue($institution->fresh()->isInUse());
    }

    #[Test]
    public function deleting_an_institution_unlinks_its_years(): void
    {
        $institution = Institution::create(['name' => 'Gone']);
        $year = $this->year(['institution_id' => $institution->id]);

        $institution->delete();

        $this->assertNull($year->fresh()->institution_id);
    }

    #[Test]
    public function options_are_slim_and_by_name(): void
    {
        Institution::create(['name' => 'Lycée B', 'city' => 'Alger', 'type' => 'secondary', 'address' => 'Rue 1']);
        Institution::create(['name' => 'CEM A']);

        $options = Institution::options();

        $this->assertSame(['CEM A', 'Lycée B'], $options->pluck('name')->all());
        $this->assertSame(['id', 'name', 'city', 'type'], array_keys($options->first()->toArray()));
    }

    #[Test]
    public function adding_the_link_keeps_every_trimester(): void
    {
        $migration = require database_path('migrations/2026_12_18_100000_create_institutions_table.php');
        $year = $this->year();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('player_academic_years', 'institution_id'));
        $this->assertFalse(Schema::hasTable('institutions'));
        // Added after down(): inside the test's own transaction down()'s SQLite rebuild cascades (real runs have none).
        $year->records()->create(['period' => 'T1', 'gpa' => 12]);

        $migration->up();
        $this->assertTrue(Schema::hasColumn('player_academic_years', 'institution_id'));
        // The SQLite rebuild of player_academic_years must not cascade away its trimesters.
        $this->assertSame(1, DB::table('player_academic_records')->where('player_academic_year_id', $year->id)->count());

        $migration->up(); // a second boot of the desktop app: nothing to do, no error
        $this->assertTrue(Schema::hasTable('institutions'));
    }
}
