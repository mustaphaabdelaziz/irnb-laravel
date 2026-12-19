<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\FiscalYear;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Dashboard\DashboardFilters;
use App\Services\Dashboard\FinanceStats;
use App\Services\Dashboard\HeroStats;
use App\Services\Dashboard\OverviewStats;
use App\Services\FinanceService;
use App\Services\LiteraryReport\Sections\FinanceSection;
use App\Services\Pdf\PdfService;
use App\Support\FiscalPeriod;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Change owed to players is money held, not earned or spent. The fixture:
 * a 1000 donation and a 200 expense (counted), 900 of change kept and 500
 * of it given back (held). Results: income 1000, expense 200, net 800.
 * The caisse holds 1000 − 200 + 900 − 500 = 1200.
 */
class ChangeOwedKpiTest extends TestCase
{
    use RefreshDatabase;

    private FinanceAccount $caisse;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-05-14 10:00:00');
        $this->year = FiscalPeriod::keyForDate('2026-05-02');

        $this->caisse = FinanceAccount::create(['name' => 'KPI caisse', 'type' => 'cash', 'is_active' => true, 'currency' => 'DZD', 'opening_balance' => 0]);
        $this->entry('income', 'donation', 1000);
        $this->entry('expense', 'supplies', 200);
        $this->entry('income', 'change_owed', 900);
        $this->entry('expense', 'change_returned', 500);
    }

    private function entry(string $type, string $category, float $amount): Transaction
    {
        return Transaction::create([
            'title' => $category, 'amount' => $amount, 'transaction_date' => '2026-05-02',
            'transaction_type' => $type, 'category' => $category, 'payment_method' => 'cash', 'status' => 'Paid',
            'finance_account_id' => $this->caisse->id,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['preferred_lng' => 'en', 'email_verified_at' => now()]);
    }

    private function filters(): DashboardFilters
    {
        return DashboardFilters::fromRequest(Request::create('/dashboard', 'GET'));
    }

    #[Test]
    public function the_caisse_holds_the_change_but_the_season_does_not_count_it(): void
    {
        $this->assertSame(1200.0, (float) $this->caisse->fresh()->current_balance);

        $totals = app(FinanceService::class)->yearTotals($this->year);
        $this->assertEquals(['income' => 1000.0, 'expense' => 200.0, 'net' => 800.0, 'change' => 400.0], $totals);

        $season = FiscalYear::where('year', $this->year)->sole();
        $this->assertSame(1000.0, (float) $season->total_income);
        $this->assertSame(200.0, (float) $season->total_expense);

        $closed = app(FinanceService::class)->closeYear($season, $this->admin());
        $this->assertSame(1200.0, (float) $closed->closing_balance, 'closing = opening + net + change held');
    }

    #[Test]
    public function the_finance_page_counts_results_only(): void
    {
        $this->actingAs($this->admin())->get(route('finance.index', ['year' => $this->year]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('allTime.income', fn ($v) => (float) $v === 1000.0)
                ->where('allTime.expense', fn ($v) => (float) $v === 200.0)
                ->where('detail.income_by_category', fn ($rows) => (float) collect($rows)->sum('total') === 1000.0)
                ->where('detail.expense_by_category', fn ($rows) => (float) collect($rows)->sum('total') === 200.0));
    }

    #[Test]
    public function the_season_detail_shows_the_change_held_for_players(): void
    {
        $this->actingAs($this->admin())->get(route('finance.index', ['year' => $this->year]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('detail.net', fn ($v) => (float) $v === 800.0)
                ->where('detail.change', fn ($v) => (float) $v === 400.0));
    }

    #[Test]
    public function the_transactions_tiles_and_the_summary_report_count_results_only(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('strip', function ($strip) {
                $tiles = collect($strip)->pluck('value', 'key')->map(fn ($v) => (float) $v);

                return $tiles['tx_income'] === 1000.0 && $tiles['tx_expense'] === 200.0 && $tiles['tx_net'] === 800.0;
            }));

        $props = [];
        $this->actingAs($admin)->get(route('reports.view', ['finance', 'summary']))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $kpi = collect($props['summary'])->pluck('value', 'label')->map(fn ($v) => (float) $v);
        $this->assertSame(1000.0, $kpi['reports.kpi.income']);
        $this->assertSame(200.0, $kpi['reports.kpi.expense']);
    }

    #[Test]
    public function the_dashboard_counts_results_only_and_the_treasury_keeps_the_change(): void
    {
        $summary = collect(app(FinanceStats::class)->get($this->filters())['summary'])->keyBy('key');
        $this->assertSame(600.0, (float) $summary['avg_transaction']['value']);
        $this->assertSame(200.0, (float) $summary['largest_expense']['value']);

        $hero = collect(app(HeroStats::class)->get($this->filters()))->keyBy('key');
        $this->assertSame(800.0, (float) $hero['net_cash_flow']['value']);

        $cash = app(OverviewStats::class)->get($this->filters())['cashFlow'];
        $this->assertSame(1000.0, (float) collect($cash['income'])->last());
        $this->assertSame(200.0, (float) collect($cash['expense'])->last());
    }

    #[Test]
    public function the_literary_and_financial_reports_count_results_only(): void
    {
        $section = app(FinanceSection::class)->build(CarbonImmutable::parse('2025-09-01'), CarbonImmutable::parse('2026-08-31'));
        $this->assertEquals(1000.0, $section['income']);
        $this->assertEquals(200.0, $section['expense']);

        $seen = new ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('%PDF-spy', 200, ['Content-Type' => 'application/pdf']);
            });
        });
        $this->actingAs($this->admin())->get(route('reports.financial', ['year' => $this->year]))->assertOk();

        $this->assertStringContainsString('1,000.00', $seen['html']);
        $this->assertStringNotContainsString('1,900.00', $seen['html']);
        $this->assertStringNotContainsString('Change owed to players', $seen['html']);
    }
}
