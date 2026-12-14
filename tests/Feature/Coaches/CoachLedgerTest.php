<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Coach;
use App\Models\PaymentOrder;
use App\Services\Coaches\CoachLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachLedgerTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private ?Category $cat = null;

    /** One category for every session of a test (category names are unique). */
    private function cat(): Category
    {
        return $this->cat ??= $this->category();
    }

    /** A present line on a held session of that day, at that price. */
    private function earned(Coach $coach, string $date, string $rate = '1000', string $time = '18:00'): int
    {
        $session = $this->training($this->cat(), $date, ['state' => SessionState::Held, 'start_time' => $time]);

        return $this->line($session, $coach, ['presence' => 'present', 'rate' => $rate])->id;
    }

    private function ledger(Coach $coach): array
    {
        return app(CoachLedger::class)->build($coach->fresh());
    }

    #[Test]
    public function payments_cover_the_oldest_sessions_first(): void
    {
        $coach = $this->paidCoach();
        $a = $this->earned($coach, '2026-11-06');
        $b = $this->earned($coach, '2026-11-02');
        $c = $this->earned($coach, '2026-11-04');
        $this->expensePayment($coach, '2026-11-10', '1500');

        $ledger = $this->ledger($coach);

        $this->assertSame(["s{$b}", "s{$c}", "s{$a}"], array_column($ledger['items'], 'key'));
        $this->assertSame(['paid', 'partial', 'unpaid'], array_column($ledger['items'], 'status'));
        $this->assertSame(['1000.00', '500.00', '0.00'], array_column($ledger['items'], 'covered'));
        $this->assertSame('3000.00', $ledger['totals']['earned']);
        $this->assertSame('1500.00', $ledger['totals']['paid_gross']);
        $this->assertSame('1500.00', $ledger['totals']['balance']);
        $this->assertSame('partial', $ledger['statuses']["s{$c}"]);
    }

    #[Test]
    public function overpaying_leaves_an_advance(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $this->earned($coach, '2026-11-04');
        $this->expensePayment($coach, '2026-11-10', '3000');

        $ledger = $this->ledger($coach);

        $this->assertSame(['paid', 'paid'], array_column($ledger['items'], 'status'));
        $this->assertSame('-1000.00', $ledger['totals']['balance']);
    }

    #[Test]
    public function a_deduction_spends_like_a_payment_and_a_bonus_is_earned_in_date_order(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $this->earned($coach, '2026-11-06');
        $bonus = $this->adjustment($coach, '2026-11-04', '500', 'Tournament');
        $this->adjustment($coach, '2026-11-20', '-1200', 'Advance taken');

        $ledger = $this->ledger($coach);

        $this->assertSame(['session', 'adjustment', 'session'], array_column($ledger['items'], 'type'));
        $this->assertSame("a{$bonus->id}", $ledger['items'][1]['key']);
        $this->assertSame(['paid', 'partial', 'unpaid'], array_column($ledger['items'], 'status'));
        $this->assertSame('2500.00', $ledger['totals']['earned']);
        $this->assertSame('1200.00', $ledger['totals']['deductions']);
        $this->assertSame('1300.00', $ledger['totals']['balance']);
        $this->assertSame(['500.00', '-1200.00'], array_column($ledger['adjustments'], 'amount'));
    }

    #[Test]
    public function an_adjustment_comes_after_the_sessions_of_its_day(): void
    {
        $coach = $this->paidCoach();
        $bonus = $this->adjustment($coach, '2026-11-02', '300');
        $line = $this->earned($coach, '2026-11-02', '1000', '20:00');

        $this->assertSame(["s{$line}", "a{$bonus->id}"], array_column($this->ledger($coach)['items'], 'key'));
    }

    #[Test]
    public function only_present_lines_on_held_sessions_are_earned(): void
    {
        $coach = $this->paidCoach();
        $category = $this->cat();
        $this->line($this->training($category, '2026-11-02', ['state' => SessionState::Held]), $coach, ['presence' => 'absent']);
        $this->line($this->training($category, '2026-11-03', ['state' => SessionState::Cancelled]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($category, '2026-11-04'), $coach, ['presence' => 'present', 'rate' => '1000']); // still planned
        $zero = $this->earned($coach, '2026-11-05', '0');
        $this->earned($coach, '2026-11-06');

        $ledger = $this->ledger($coach);

        $this->assertCount(2, $ledger['items']);
        $this->assertNull($ledger['statuses']["s{$zero}"]);
        $this->assertSame('1000.00', $ledger['totals']['earned']);
    }

    #[Test]
    public function pending_and_void_payments_are_listed_but_not_counted(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $this->orderPayment($coach, '2026-11-10', '1000', PaymentOrder::APPROVED);
        $this->orderPayment($coach, '2026-11-11', '1000', PaymentOrder::CANCELLED);

        $ledger = $this->ledger($coach);

        $this->assertSame(['pending', 'void'], array_column($ledger['payments'], 'state'));
        $this->assertSame('unpaid', $ledger['items'][0]['status']);
        $this->assertSame('1000.00', $ledger['totals']['balance']);
    }

    #[Test]
    public function withholding_totals_count_only_counted_payments(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02', '3000');
        $this->expensePayment($coach, '2026-11-10', '1000', '10');
        $this->expensePayment($coach, '2026-11-12', '1000', '10');
        $this->orderPayment($coach, '2026-11-13', '1000', PaymentOrder::DRAFT);

        $totals = $this->ledger($coach)['totals'];

        $this->assertSame('2000.00', $totals['paid_gross']);
        $this->assertSame('200.00', $totals['withheld']);
        $this->assertSame('1800.00', $totals['net_paid']);
        $this->assertSame('1000.00', $totals['balance']);
    }

    #[Test]
    public function a_statement_carries_the_balance_from_one_range_to_the_next(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-10-20');
        $this->earned($coach, '2026-11-10');
        $this->earned($coach, '2026-12-05');
        $this->expensePayment($coach, '2026-11-15', '1500', '10');
        $this->adjustment($coach, '2026-12-01', '-200');
        $ledger = $this->ledger($coach);

        $nov = CoachLedger::statement($ledger, '2026-11-01', '2026-11-30');
        $this->assertSame('1000.00', $nov['opening']);
        $this->assertCount(1, $nov['items']);
        $this->assertCount(1, $nov['payments']);
        $this->assertSame(['earned' => '1000.00', 'deductions' => '0.00', 'paid_gross' => '1500.00', 'withheld' => '150.00', 'net_paid' => '1350.00'], $nov['totals']);
        $this->assertSame('500.00', $nov['closing']);

        $dec = CoachLedger::statement($ledger, '2026-12-01', '2026-12-31');
        $this->assertSame('500.00', $dec['opening']);
        $this->assertCount(1, $dec['adjustments']);
        $this->assertSame('200.00', $dec['totals']['deductions']);
        $this->assertSame('1300.00', $dec['closing']);
        $this->assertSame($ledger['totals']['balance'], $dec['closing']);
    }

    #[Test]
    public function a_paid_order_counts_on_the_day_it_was_paid(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        $payment = $this->orderPayment($coach, '2026-11-10', '1000', PaymentOrder::PAID);
        PaymentOrder::whereKey($payment->payment_order_id)->update(['payment_date' => '2026-12-03']);
        $ledger = $this->ledger($coach);

        $this->assertSame('1000.00', CoachLedger::balanceAt($ledger, '2026-11-30'));
        $this->assertSame('0.00', CoachLedger::balanceAt($ledger, '2026-12-03'));
        $this->assertSame('2026-12-03', $ledger['payments'][0]['date']);
    }

    #[Test]
    public function payments_are_listed_by_the_day_they_count(): void
    {
        $coach = $this->paidCoach();
        $this->earned($coach, '2026-11-02');
        // Ordered first (11-05) but paid last (11-25); the expense of 11-10 comes before it.
        $order = $this->orderPayment($coach, '2026-11-05', '300', PaymentOrder::PAID);
        PaymentOrder::whereKey($order->payment_order_id)->update(['payment_date' => '2026-11-25']);
        $expense = $this->expensePayment($coach, '2026-11-10', '200');
        $sameDay = $this->expensePayment($coach, '2026-11-25', '100');

        $payments = $this->ledger($coach)['payments'];

        $this->assertSame([$expense->id, $order->id, $sameDay->id], array_column($payments, 'id'));
        $this->assertSame(['2026-11-10', '2026-11-25', '2026-11-25'], array_column($payments, 'date'));
    }
}
