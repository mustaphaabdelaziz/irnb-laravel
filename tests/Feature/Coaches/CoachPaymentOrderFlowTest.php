<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Coaches\CoachLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

/** A coach paid by payment order, end to end through the real order workflow. */
class CoachPaymentOrderFlowTest extends TestCase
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

    /** @return array{0: Coach, 1: CoachPayment, 2: User} a coach owed 3000, with a 2000 order drafted from his page */
    private function draftOrder(): array
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach('1000', ['name' => 'Karim Coach']);
        foreach (['2026-11-10', '2026-11-17', '2026-11-24'] as $date) {
            $this->line($this->training($this->category('U'.substr($date, 8)), $date, ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        }
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), [
            'payment_date' => '2026-12-01', 'gross' => '2000', 'withholding_rate' => '10', 'method' => 'payment_order',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'bank',
        ])->assertSessionHasNoErrors();

        return [$coach, CoachPayment::sole(), $admin];
    }

    private function balance(Coach $coach): string
    {
        return app(CoachLedger::class)->build($coach->fresh())['totals']['balance'];
    }

    #[Test]
    public function an_order_approved_then_paid_counts_and_lowers_the_balance(): void
    {
        [$coach, $payment, $admin] = $this->draftOrder();
        $order = $payment->paymentOrder;
        $this->assertSame([CoachPayment::PENDING, '3000.00'], [$payment->fresh()->state(), $this->balance($coach)]);

        $this->actingAs($admin)->post(route('payment-orders.approve', $order))->assertSessionHas('success', 'flash.payment_order_approved');
        $this->assertSame(CoachPayment::PENDING, $payment->fresh()->state());

        $this->actingAs($admin)->post(route('payment-orders.pay', $order), ['payment_date' => '2026-12-05'])
            ->assertSessionHas('success', 'flash.payment_order_paid');

        $order->refresh();
        $this->assertSame(PaymentOrder::PAID, $order->status);
        $this->assertSame([CoachPayment::COUNTED, '2026-12-05'], [$payment->fresh()->state(), $payment->fresh()->countedOn()]);
        $this->assertSame('1000.00', $this->balance($coach));

        $tx = Transaction::findOrFail($order->transaction_id);
        $this->assertSame(['expense', '1800.00'], [$tx->transaction_type, $tx->amount]);
        $this->assertSame(['Coach', $coach->id], [$tx->related_entity_type, (int) $tx->related_entity_id]);
    }

    #[Test]
    public function a_cancelled_draft_voids_the_payment(): void
    {
        [$coach, $payment, $admin] = $this->draftOrder();

        $this->actingAs($admin)->post(route('payment-orders.cancel', $payment->paymentOrder), ['reason' => 'Wrong amount'])
            ->assertSessionHas('success', 'flash.payment_order_cancelled');

        $this->assertSame(CoachPayment::VOID, $payment->fresh()->state());
        $this->assertSame('3000.00', $this->balance($coach));
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function an_order_for_someone_else_still_pays_without_a_linked_entity(): void
    {
        $admin = User::factory()->admin()->create();
        $supplier = \App\Models\Supplier::create(['name' => 'Sport Shop']);
        $this->actingAs($admin)->post(route('payment-orders.store'), [
            'order_date' => '2026-12-01', 'subject' => 'Balls', 'amount' => 500,
            'finance_category_id' => $this->salCategory()->id, 'finance_account_id' => $this->cashBox()->id,
            'payment_method' => 'cash', 'beneficiary_type' => 'supplier', 'beneficiary_id' => $supplier->id,
        ])->assertSessionHasNoErrors();
        $order = PaymentOrder::sole();
        $this->actingAs($admin)->post(route('payment-orders.approve', $order));
        $this->actingAs($admin)->post(route('payment-orders.pay', $order));

        $tx = Transaction::findOrFail($order->fresh()->transaction_id);
        $this->assertSame([null, null, $supplier->id], [$tx->related_entity_type, $tx->related_entity_id, (int) $tx->supplier_id]);
    }
}
