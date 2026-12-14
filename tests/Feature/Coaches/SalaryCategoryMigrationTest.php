<?php

namespace Tests\Feature\Coaches;

use App\Models\FinanceCategory;
use App\Services\Coaches\CoachPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Pay needs the expense category coded SAL: the migration puts one back when a database has lost it. */
class SalaryCategoryMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_14_300001_ensure_salary_finance_category.php'))->up();
    }

    private function sal()
    {
        return FinanceCategory::where('type', 'expense')->where('code', 'SAL');
    }

    #[Test]
    public function it_adds_the_salary_category_when_none_exists(): void
    {
        $this->sal()->delete();
        $max = (int) FinanceCategory::where('type', 'expense')->max('sort_order');

        $this->migrate();

        $sal = $this->sal()->sole();
        $this->assertSame(
            ['Salaries / Wages', 'الأجور والرواتب', 'Salaires', 'Salaries / Wages', '#ec4899', true, true, $max + 1],
            [$sal->name, $sal->name_ar, $sal->name_fr, $sal->name_en, $sal->color, $sal->is_active, $sal->is_system, (int) $sal->sort_order],
        );
        $this->assertNotNull($sal->created_at);
        $this->assertSame($sal->id, CoachPayments::salaryCategory()?->id);
    }

    #[Test]
    public function it_does_nothing_when_one_exists_even_inactive(): void
    {
        $sal = $this->sal()->sole();
        $sal->update(['is_active' => false, 'name_fr' => 'Paie']);
        $count = FinanceCategory::count();

        $this->migrate();
        $this->migrate();

        $this->assertSame($count, FinanceCategory::count());
        $this->assertSame([false, 'Paie'], [$sal->fresh()->is_active, $sal->fresh()->name_fr]);
        // Pay finds an inactive SAL too: it looks the category up by code only.
        $this->assertSame($sal->id, CoachPayments::salaryCategory()?->id);
    }

    #[Test]
    public function a_category_holding_the_name_without_a_code_takes_the_code(): void
    {
        $this->sal()->delete();
        $twin = FinanceCategory::create(['type' => 'expense', 'name' => 'Salaries / Wages', 'is_active' => true]);
        $count = FinanceCategory::count();

        $this->migrate();

        $this->assertSame($count, FinanceCategory::count());
        $this->assertSame('SAL', $twin->fresh()->code);
    }

    #[Test]
    public function a_category_holding_the_name_under_another_code_is_left_alone(): void
    {
        $this->sal()->update(['code' => 'OLD']);

        $this->migrate();

        $this->assertSame('OLD', FinanceCategory::where('type', 'expense')->where('name', 'Salaries / Wages')->value('code'));
        $this->assertSame('Salaries / Wages (SAL)', $this->sal()->sole()->name);
    }
}
