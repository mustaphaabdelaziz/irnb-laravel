<?php

namespace Tests\Feature\Coaches;

use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Support\CoachMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachMoneyModelTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function an_expense_payment_counts_while_its_expense_is_live(): void
    {
        $payment = $this->expensePayment($this->paidCoach(), '2026-11-30', '10000');
        $this->assertSame(CoachPayment::COUNTED, $payment->fresh()->state());

        Transaction::whereKey($payment->transaction_id)->update(['archived' => true]);
        $this->assertSame(CoachPayment::VOID, $payment->fresh()->state());
    }

    #[Test]
    public function an_expense_payment_whose_expense_is_gone_is_void(): void
    {
        $payment = $this->expensePayment($this->paidCoach(), '2026-11-30', '10000');
        $payment->update(['transaction_id' => null]);

        $this->assertSame(CoachPayment::VOID, $payment->fresh()->state());
    }

    #[Test]
    public function a_payment_order_payment_counts_only_once_the_order_is_paid(): void
    {
        $coach = $this->paidCoach();
        $this->assertSame(CoachPayment::PENDING, $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::DRAFT)->state());
        $this->assertSame(CoachPayment::PENDING, $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::APPROVED)->state());
        $this->assertSame(CoachPayment::VOID, $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::CANCELLED)->state());

        $paid = $this->orderPayment($coach, '2026-11-30', '5000', PaymentOrder::PAID);
        $this->assertSame(CoachPayment::COUNTED, $paid->state());

        Transaction::whereKey($paid->paymentOrder->transaction_id)->update(['archived' => true]);
        $this->assertSame(CoachPayment::VOID, $paid->fresh()->state());
    }

    #[Test]
    public function a_paid_order_counts_on_its_payment_date(): void
    {
        $paid = $this->orderPayment($this->paidCoach(), '2026-11-30', '5000', PaymentOrder::PAID);
        PaymentOrder::whereKey($paid->payment_order_id)->update(['payment_date' => '2026-12-05']);

        $this->assertSame('2026-12-05', $paid->fresh()->countedOn());
        $this->assertSame('2026-11-30', $this->expensePayment($this->paidCoach(), '2026-11-30', '1')->countedOn());
    }

    #[Test]
    public function a_coach_with_an_adjustment_or_a_payment_is_in_use(): void
    {
        $a = $this->paidCoach();
        $this->adjustment($a, '2026-11-01', '500');
        $b = $this->paidCoach();
        $this->expensePayment($b, '2026-11-01', '500');

        $this->assertTrue($a->isInUse());
        $this->assertTrue($b->isInUse());
        $this->assertFalse($this->paidCoach()->isInUse());
    }

    #[Test]
    public function paying_needs_finance_view_and_add(): void
    {
        $this->assertTrue(CoachMoney::canPay($this->userWith(['finance' => ['view', 'add']])));
        $this->assertFalse(CoachMoney::canPay($this->userWith(['finance' => ['add']])));
        $this->assertFalse(CoachMoney::canPay($this->userWith(['finance' => ['view']])));
        $this->assertFalse(CoachMoney::canPay(null));
        $this->assertTrue(CoachMoney::canPay(User::factory()->admin()->create()));
    }
}
