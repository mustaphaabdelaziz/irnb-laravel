<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\CoachAdjustment;
use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\SessionCoach;
use App\Models\User;
use App\Services\Coaches\CoachLedger;
use App\Services\Finance\FinanceResetService;
use App\Services\Finance\PaymentOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

/** Starting the books fresh wipes coach money too; the coach's sessions and presence stay. */
class CoachFinanceResetTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function a_reset_deletes_settled_coach_payments_and_every_adjustment_and_counts_them(): void
    {
        Storage::fake('local');
        $coach = $this->paidCoach('1000');
        $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->adjustment($coach, '2026-11-20', '-100');
        $this->adjustment($coach, '2026-11-21', '250');
        $this->expensePayment($coach, '2026-11-15', '500');
        $this->orderPayment($coach, '2026-11-16', '300', PaymentOrder::PAID);
        $this->orderPayment($coach, '2026-11-16', '150', PaymentOrder::CANCELLED);
        $draft = $this->orderPayment($coach, '2026-11-17', '200', PaymentOrder::DRAFT);
        $approved = $this->orderPayment($coach, '2026-11-18', '100', PaymentOrder::APPROVED);
        $service = app(FinanceResetService::class);

        $counts = $service->counts();
        $this->assertSame(3, $counts['coach_payments']);
        $this->assertSame(2, $counts['coach_adjustments']);

        $removed = $service->reset();

        $this->assertSame(3, $removed['coach_payments']);
        $this->assertEqualsCanonicalizing([$draft->id, $approved->id], CoachPayment::pluck('id')->all());
        $this->assertSame(0, CoachAdjustment::count());
        $this->assertSame(1, SessionCoach::count());
        $this->assertSame(4, PaymentOrder::count()); // orders stay as history
    }

    #[Test]
    public function an_open_coach_order_kept_by_the_reset_counts_once_it_is_paid(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach('1000');
        $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $direct = $this->expensePayment($coach, '2026-11-15', '500');
        $open = $this->orderPayment($coach, '2026-11-17', '400', PaymentOrder::DRAFT);

        app(FinanceResetService::class)->reset();

        $this->assertNull(CoachPayment::find($direct->id));
        $this->assertSame(CoachPayment::PENDING, $open->fresh()->state());

        $orders = app(PaymentOrderService::class);
        $orders->markPaid($orders->approve($open->paymentOrder->fresh(), $admin), $admin, '2026-12-01');

        $this->assertSame(CoachPayment::COUNTED, $open->fresh()->state());
        $this->assertSame('600.00', app(CoachLedger::class)->build($coach->fresh())['totals']['balance']);
    }
}
