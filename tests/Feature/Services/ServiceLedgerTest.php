<?php

namespace Tests\Feature\Services;

use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\User;
use App\Services\Finance\TransactionCanceller;
use App\Services\Services\ServiceLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use App\Models\PaymentOrder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServiceLedgerTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ledger(Service $service): array
    {
        return app(ServiceLedger::class)->build($service->fresh());
    }

    #[Test]
    public function payments_cover_the_oldest_trips_first(): void
    {
        $service = $this->service();
        $first = $this->trip($service, '2026-12-01');
        $second = $this->trip($service, '2026-12-03');
        $third = $this->trip($service, '2026-12-08', '1800');
        $this->expensePayment($service, '2026-12-10', '2000');

        $ledger = $this->ledger($service);

        $this->assertSame([$first->id => 'paid', $second->id => 'partial', $third->id => 'unpaid'], $ledger['statuses']);
        $this->assertSame(['1500.00', '500.00', '0.00'], array_column($ledger['trips'], 'covered'));
        $this->assertSame(['owed' => '4800.00', 'paid' => '2000.00', 'balance' => '2800.00'], $ledger['totals']);
    }

    #[Test]
    public function trips_of_the_same_day_are_covered_in_the_order_they_were_logged(): void
    {
        $service = $this->service();
        $early = $this->trip($service, '2026-12-01');
        $late = $this->trip($service, '2026-12-01');
        $this->expensePayment($service, '2026-12-02', '1500');

        $this->assertSame([$early->id => 'paid', $late->id => 'unpaid'], $this->ledger($service)['statuses']);
    }

    #[Test]
    public function paying_more_than_is_owed_leaves_an_advance(): void
    {
        $service = $this->service();
        $trip = $this->trip($service, '2026-12-01');
        $this->expensePayment($service, '2026-12-02', '2000');

        $ledger = $this->ledger($service);

        $this->assertSame('-500.00', $ledger['totals']['balance']);
        $this->assertSame('paid', $ledger['statuses'][$trip->id]);
    }

    #[Test]
    public function a_free_trip_has_no_status_and_is_never_covered(): void
    {
        $service = $this->service();
        $free = $this->trip($service, '2026-12-01', '0');
        $this->expensePayment($service, '2026-12-02', '500');

        $this->assertNull($this->ledger($service)['statuses'][$free->id]);
        $this->assertFalse(app(ServiceLedger::class)->isCovered($service, $free));
    }

    #[Test]
    public function pending_and_void_payments_are_listed_but_not_counted(): void
    {
        $service = $this->service();
        $this->trip($service, '2026-12-01', '3000');
        $pending = $this->orderPayment($service, '2026-12-02', '1000', PaymentOrder::DRAFT);
        $void = $this->expensePayment($service, '2026-12-03', '500');
        app(TransactionCanceller::class)->cancel($void->transaction, User::factory()->admin()->create(), 'Doublon');
        $counted = $this->orderPayment($service, '2026-12-04', '700', PaymentOrder::PAID);

        $ledger = $this->ledger($service);
        $states = array_column($ledger['payments'], 'state', 'id');

        $this->assertSame([
            $pending->id => ServicePayment::PENDING,
            $void->id => ServicePayment::VOID,
            $counted->id => ServicePayment::COUNTED,
        ], $states);
        $this->assertSame(['owed' => '3000.00', 'paid' => '700.00', 'balance' => '2300.00'], $ledger['totals']);
    }

    #[Test]
    public function a_statement_carries_the_balance_from_one_range_to_the_next(): void
    {
        $service = $this->service();
        $this->trip($service, '2026-11-10', '1000');
        $this->trip($service, '2026-12-02', '1000');
        $this->expensePayment($service, '2026-11-20', '500');
        $ledger = $this->ledger($service);

        $november = ServiceLedger::statement($ledger, '2026-11-01', '2026-11-30');
        $december = ServiceLedger::statement($ledger, '2026-12-01', '2026-12-31');

        $this->assertSame(['0.00', '1000.00', '500.00', '500.00'], [$november['opening'], $november['totals']['owed'], $november['totals']['paid'], $november['closing']]);
        $this->assertSame(['500.00', '1000.00', '0.00', '1500.00'], [$december['opening'], $december['totals']['owed'], $december['totals']['paid'], $december['closing']]);
        $this->assertSame(['2026-12-02'], array_column($december['trips'], 'date'));
        $this->assertSame([], $december['payments']);
    }

    #[Test]
    public function balances_agree_with_the_full_ledger(): void
    {
        $bus = $this->service();
        $this->trip($bus, '2026-12-01');
        $this->trip($bus, '2026-12-02', '1800');
        $this->expensePayment($bus, '2026-12-03', '1000');
        $this->orderPayment($bus, '2026-12-04', '300', PaymentOrder::DRAFT);
        $advance = $this->service(['name' => 'Bus foot']);
        $this->expensePayment($advance, '2026-12-05', '200');

        $balances = app(ServiceLedger::class)->balances([$bus->id, $advance->id]);

        $this->assertSame([$bus->id => '2300.00', $advance->id => '-200.00'], $balances);
        $this->assertSame($this->ledger($bus)['totals']['balance'], $balances[$bus->id]);
        $this->assertSame([], app(ServiceLedger::class)->balances([]));
    }

    #[Test]
    public function a_trip_is_covered_once_a_counted_payment_reaches_it(): void
    {
        $service = $this->service();
        $first = $this->trip($service, '2026-12-01');
        $second = $this->trip($service, '2026-12-02');
        $this->expensePayment($service, '2026-12-03', '1000');
        $ledgers = app(ServiceLedger::class);

        $this->assertTrue($ledgers->isCovered($service, $first));
        $this->assertFalse($ledgers->isCovered($service, $second));
    }
}
