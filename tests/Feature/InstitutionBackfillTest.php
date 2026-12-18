<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionBackfillTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_18_100001_link_academic_years_to_institutions.php'))->up();
    }

    private function player(): Player
    {
        return Player::create([
            'membership_id' => '62'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'B'.$this->seq,
            'lastname' => 'Backfill',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    /** Raw insert: the level column takes any string, as on old databases. */
    private function year(?string $institution, string $level = 'secondary', int $academicYear = 2025): PlayerAcademicYear
    {
        $id = DB::table('player_academic_years')->insertGetId([
            'player_id' => $this->player()->id,
            'academic_year' => $academicYear,
            'education_level' => $level,
            'institution' => $institution,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PlayerAcademicYear::findOrFail($id);
    }

    #[Test]
    public function each_distinct_typed_name_becomes_one_institution_and_its_years_point_at_it(): void
    {
        $a = $this->year(' Lycée El Khansa ');
        $b = $this->year('Lycée El Khansa');
        $c = $this->year('CEM Ibn Badis', 'middle');
        $blank = $this->year('   ');
        $none = $this->year(null);

        $this->migrate();

        $this->assertSame(['CEM Ibn Badis', 'Lycée El Khansa'], Institution::orderBy('name')->pluck('name')->all());
        $khansa = Institution::where('name', 'Lycée El Khansa')->sole();
        $this->assertSame('secondary', $khansa->type);
        $this->assertNull($khansa->city);
        $this->assertSame($khansa->id, $a->fresh()->institution_id);
        $this->assertSame($khansa->id, $b->fresh()->institution_id);
        $this->assertSame('middle', Institution::where('name', 'CEM Ibn Badis')->value('type'));
        $this->assertSame(Institution::where('name', 'CEM Ibn Badis')->value('id'), $c->fresh()->institution_id);
        $this->assertNull($blank->fresh()->institution_id);
        $this->assertNull($none->fresh()->institution_id);
        // The typed text is kept as it was (read-only fallback).
        $this->assertSame(' Lycée El Khansa ', $a->fresh()->institution);
    }

    #[Test]
    public function the_type_follows_the_most_common_level_of_the_names_years(): void
    {
        $this->year('Université de Béjaïa', 'master');
        $this->year('Université de Béjaïa', 'licence');
        $this->year('Université de Béjaïa', 'licence');
        $this->year('École El Fath', 'primary');
        $this->year('École El Fath', 'middle'); // tie: the oldest year's level wins
        $this->year('Crèche Les Petits', 'kindergarten'); // unknown level: no type

        $this->migrate();

        $this->assertSame('university', Institution::where('name', 'Université de Béjaïa')->value('type'));
        $this->assertSame('primary', Institution::where('name', 'École El Fath')->value('type'));
        $this->assertNull(Institution::where('name', 'Crèche Les Petits')->value('type'));
    }

    #[Test]
    public function a_second_run_creates_nothing_and_links_a_new_year_to_the_existing_institution(): void
    {
        $this->year('Lycée El Khansa');
        $this->migrate();
        $this->migrate();
        $this->assertSame(1, Institution::count());

        $late = $this->year('Lycée El Khansa', 'secondary', 2026);
        $this->migrate();

        $this->assertSame(1, Institution::count());
        $this->assertSame(Institution::sole()->id, $late->fresh()->institution_id);
    }

    #[Test]
    public function a_year_already_linked_is_left_alone(): void
    {
        $picked = Institution::create(['name' => 'Lycée Moufdi Zakaria', 'city' => 'Ghardaïa']);
        $year = $this->year('Some other text');
        $year->update(['institution_id' => $picked->id]);

        $this->migrate();

        $this->assertSame(1, Institution::count());
        $this->assertSame($picked->id, $year->fresh()->institution_id);
    }
}
