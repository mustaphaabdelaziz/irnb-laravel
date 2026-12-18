<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\RegistrationCategoryChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class CategoryMovesSchemaTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    #[Test]
    public function a_category_keeps_an_optional_age_band(): void
    {
        $this->twoSportClub();
        $cadet = Category::create(['name' => 'Cadet', 'branch_id' => $this->foot->id, 'min_age' => 15, 'max_age' => 16]);

        $this->assertSame(15, $cadet->fresh()->min_age);
        $this->assertSame(16, $cadet->fresh()->max_age);
        $this->assertNull($this->senior->fresh()->min_age);
    }

    #[Test]
    public function a_registration_starts_unlocked_and_has_no_category_lines(): void
    {
        $this->twoSportClub();
        $registration = $this->bothActive()->registrations()->where('branch_id', $this->foot->id)->firstOrFail();

        $this->assertFalse($registration->fresh()->category_locked);
        $this->assertCount(0, $registration->categoryChanges);
    }

    #[Test]
    public function a_line_belongs_to_its_registration_and_goes_with_it(): void
    {
        $this->twoSportClub();
        $registration = $this->bothActive()->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
        RegistrationCategoryChange::create([
            'branch_registration_id' => $registration->id,
            'from_category_id' => $this->senior->id,
            'to_category_id' => $this->senior->id,
            'changed_on' => '2026-09-01',
            'origin' => RegistrationCategoryChange::ORIGIN_REVIEW,
        ]);

        $this->assertCount(1, $registration->fresh()->categoryChanges);
        BranchRegistration::whereKey($registration->id)->delete();
        $this->assertSame(0, RegistrationCategoryChange::count());
    }
}
