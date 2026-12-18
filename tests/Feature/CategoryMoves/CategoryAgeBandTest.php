<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\Category;
use App\Models\RegistrationCategoryChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class CategoryAgeBandTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
        $this->twoSportClub();
    }

    #[Test]
    public function a_band_is_saved_on_create_and_update(): void
    {
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Cadet', 'min_age' => 15, 'max_age' => 16])->assertSessionHasNoErrors();
        $cadet = Category::where('name', 'Cadet')->firstOrFail();
        $this->assertSame([15, 16], [$cadet->min_age, $cadet->max_age]);

        $this->put(route('categories.update', $cadet), ['name' => 'Cadet', 'min_age' => 15, 'max_age' => null])->assertSessionHasNoErrors();
        $this->assertNull($cadet->fresh()->max_age);
    }

    #[Test]
    public function both_bounds_are_optional_but_min_cannot_pass_max(): void
    {
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Open'])->assertSessionHasNoErrors();
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Bad', 'min_age' => 17, 'max_age' => 15])->assertSessionHasErrors('max_age');
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Old', 'min_age' => 100])->assertSessionHasErrors('min_age');
    }

    #[Test]
    public function overlapping_bands_in_one_branch_are_allowed(): void
    {
        Category::create(['name' => 'Minime', 'branch_id' => $this->foot->id, 'min_age' => 13, 'max_age' => 14]);
        $this->post(route('categories.store'), ['branch_id' => $this->foot->id, 'name' => 'Ecole', 'min_age' => 9, 'max_age' => 13])->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_category_named_in_history_cannot_be_deleted(): void
    {
        $old = Category::create(['name' => 'Old', 'branch_id' => $this->foot->id]);
        $registration = $this->bothActive()->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
        RegistrationCategoryChange::create(['branch_registration_id' => $registration->id, 'from_category_id' => $old->id, 'to_category_id' => $this->senior->id, 'changed_on' => '2026-09-01', 'origin' => 'manual']);

        $this->delete(route('categories.destroy', $old))->assertSessionHas('error', 'flash.category_has_history');
        $this->assertNotNull($old->fresh());
    }
}
