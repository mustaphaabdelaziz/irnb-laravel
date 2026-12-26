<?php

namespace Tests\Feature\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServiceListMoneyTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    private Branch $swim;

    private Branch $football;

    private Category $u12;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Season 2026/2027 is the current one.
        Carbon::setTestNow('2026-12-26 10:00:00');

        $this->swim = Branch::firstOrCreate(['name' => 'Swimming']);
        $this->football = Branch::firstOrCreate(['name' => 'Football']);
        $this->u12 = Category::create(['name' => 'U12']);

        // «Bus natation»: 2 × 1 500 for Swimming U12, 1 000 paid.
        $bus = $this->service();
        foreach (['2026-12-01', '2026-12-03'] as $date) {
            $bus->trips()->create(['date' => $date, 'price' => 1500, 'branch_id' => $this->swim->id, 'category_id' => $this->u12->id]);
        }
        $this->expensePayment($bus, '2026-12-10', '1000');
        // «Bus foot»: 2 500 this season for Football (no category), 999 last season.
        $foot = $this->service(['name' => 'Bus foot']);
        $foot->trips()->create(['date' => '2026-12-05', 'price' => 2500, 'branch_id' => $this->football->id]);
        $foot->trips()->create(['date' => '2026-05-10', 'price' => 999, 'branch_id' => $this->football->id]);
        // «Bus tennis»: no trip yet, an advance of 200.
        $this->expensePayment($this->service(['name' => 'Bus tennis']), '2026-12-11', '200');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_finance_user_sees_what_each_service_is_owed_and_the_season_cost(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('services.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Index')
                ->where('services.0.name', 'Bus foot')
                ->where('services.0.owed', '3499.00')
                ->where('services.1.name', 'Bus natation')
                ->where('services.1.owed', '2000.00')
                ->where('services.2.name', 'Bus tennis')
                ->where('services.2.owed', '-200.00')
                ->where('services.2.in_use', true)
                ->where('season.trips', 3)
                ->where('season.total', '5500.00')
                ->where('season.by_branch.0.id', $this->swim->id)
                ->where('season.by_branch.0.total', '3000.00')
                ->where('season.by_branch.0.trips', 2)
                ->where('season.by_branch.1.id', $this->football->id)
                ->where('season.by_branch.1.total', '2500.00')
                ->where('season.by_category.0.id', $this->u12->id)
                ->where('season.by_category.0.total', '3000.00')
                ->where('season.by_category.1.id', null)
                ->where('season.by_category.1.name', null)
                ->where('season.by_category.1.total', '2500.00'));
    }

    #[Test]
    public function without_finance_the_list_carries_no_owed_amount_and_no_season_cost(): void
    {
        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('services.0.owed')
                ->missing('services.0.season_total')
                ->where('services.2.in_use', true)
                ->where('season', null));
    }
}
