<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Player;
use App\Models\PlayerAcademicYear;
use App\Models\User;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AcademicInstitutionTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private ?Institution $lycee = null;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function student(bool $isStudent = true): Player
    {
        return Player::create([
            'membership_id' => '63'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'I'.$this->seq,
            'lastname' => 'Nstitution',
            'is_student' => $isStudent,
            'outstanding_debt' => 0,
        ]);
    }

    private function lycee(): Institution
    {
        return $this->lycee ??= Institution::create(['name' => 'Lycée Ibn Khaldoun', 'city' => 'Béjaïa', 'type' => 'secondary']);
    }

    /** The HTML a PDF route hands to the PDF engine. */
    private function pdfHtml(string $url): string
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });

        $this->actingAs($this->admin())->get($url)->assertOk();

        return $seen['html'];
    }

    #[Test]
    public function a_new_year_takes_the_picked_institution_and_no_longer_the_typed_text(): void
    {
        $player = $this->student();

        $this->actingAs($this->admin())->post(route('players.academic-records.store', $player), [
            'academic_year' => 2025, 'period' => 'T1', 'gpa' => 12,
            'education_level' => 'secondary',
            'institution_id' => $this->lycee()->id,
            'institution' => 'Typed by an old screen',
        ])->assertSessionHasNoErrors();

        $year = PlayerAcademicYear::sole();
        $this->assertSame($this->lycee()->id, $year->institution_id);
        $this->assertNull($year->institution);
    }

    #[Test]
    public function an_unknown_institution_is_refused(): void
    {
        $player = $this->student();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('players.academic-records.store', $player), [
            'academic_year' => 2025, 'period' => 'T1', 'gpa' => 12,
            'education_level' => 'secondary', 'institution_id' => 999999,
        ])->assertSessionHasErrors('institution_id');

        $year = $player->academicYears()->create(['academic_year' => 2024, 'education_level' => 'secondary']);
        $this->actingAs($admin)->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => 999999,
        ])->assertSessionHasErrors('institution_id');
    }

    #[Test]
    public function editing_a_year_picks_an_institution_and_keeps_the_old_text(): void
    {
        $player = $this->student();
        $year = $player->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary', 'institution' => 'Old typed school',
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => $this->lycee()->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->lycee()->id, $year->fresh()->institution_id);
        $this->assertSame('Old typed school', $year->fresh()->institution);
        $this->assertSame('Lycée Ibn Khaldoun (Béjaïa)', $year->fresh()->institution_label);

        $this->actingAs($admin)->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => null,
        ])->assertSessionHasNoErrors();

        // Clearing a linked year's pick sticks: the old text must not resurface.
        $this->assertNull($year->fresh()->institution_id);
        $this->assertNull($year->fresh()->institution);
        $this->assertNull($year->fresh()->institution_label);
    }

    #[Test]
    public function saving_a_never_linked_year_without_a_pick_keeps_its_old_text(): void
    {
        $player = $this->student();
        $year = $player->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary', 'institution' => 'Old typed school',
        ]);

        $this->actingAs($this->admin())->put(route('players.academic-years.update', [$player, $year]), [
            'education_level' => 'secondary', 'institution_id' => null,
        ])->assertSessionHasNoErrors();

        $this->assertNull($year->fresh()->institution_id);
        $this->assertSame('Old typed school', $year->fresh()->institution);
        $this->assertSame('Old typed school', $year->fresh()->institution_label);
    }

    #[Test]
    public function the_player_page_sends_the_slim_list_and_the_labels_to_students_only(): void
    {
        Institution::create(['name' => 'CEM Ibn Badis', 'type' => 'middle', 'address' => 'Rue 1']);
        $student = $this->student();
        $student->academicYears()->create(['academic_year' => 2024, 'education_level' => 'middle', 'institution' => 'Old typed school']);
        $student->academicYears()->create(['academic_year' => 2025, 'education_level' => 'secondary', 'institution_id' => $this->lycee()->id]);

        $this->actingAs($this->admin())->get(route('players.show', $student))
            ->assertInertia(fn (Assert $page) => $page
                ->has('institutions', 2)
                ->has('institutions.0', fn (Assert $i) => $i
                    ->where('name', 'CEM Ibn Badis')
                    ->where('city', null)
                    ->where('type', 'middle')
                    ->has('id'))
                ->where('institutions.1.name', 'Lycée Ibn Khaldoun')
                ->where('player.academic_years.0.institution_label', 'Old typed school')
                ->where('player.academic_years.1.institution_label', 'Lycée Ibn Khaldoun (Béjaïa)')
                ->where('player.academic_years.1.institution_id', $this->lycee()->id));

        $this->actingAs($this->admin())->get(route('players.show', $this->student(isStudent: false)))
            ->assertInertia(fn (Assert $page) => $page->where('institutions', []));
    }

    #[Test]
    public function the_academic_report_prints_name_and_city_or_the_old_text(): void
    {
        $player = $this->student();
        $player->academicYears()->create(['academic_year' => 2024, 'education_level' => 'middle', 'institution' => 'Old typed school']);
        $player->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary',
            'institution' => 'hidden old text', 'institution_id' => $this->lycee()->id,
        ]);

        $html = $this->pdfHtml(route('players.academic-report', $player));

        $this->assertStringContainsString('Lycée Ibn Khaldoun (Béjaïa)', $html);
        $this->assertStringContainsString('Old typed school', $html);
        $this->assertStringNotContainsString('hidden old text', $html);
    }

    #[Test]
    public function the_results_sheet_prints_the_institution_label(): void
    {
        $year = $this->student()->academicYears()->create([
            'academic_year' => 2025, 'education_level' => 'secondary', 'institution_id' => $this->lycee()->id,
        ]);
        $year->records()->create(['period' => 'T1', 'gpa' => 12]);

        $html = $this->pdfHtml(route('players.academic-results', ['school_year' => 2025]));

        $this->assertStringContainsString('Lycée Ibn Khaldoun (Béjaïa)', $html);
    }
}
