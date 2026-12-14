<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\CoachAdjustment;
use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\SessionCoach;
use App\Services\Finance\FinanceResetService;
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
    public function a_reset_deletes_coach_payments_and_adjustments_and_counts_them(): void
    {
        Storage::fake('local');
        $coach = $this->paidCoach('1000');
        $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->adjustment($coach, '2026-11-20', '-100');
        $this->adjustment($coach, '2026-11-21', '250');
        $this->expensePayment($coach, '2026-11-15', '500');
        $this->orderPayment($coach, '2026-11-16', '300', PaymentOrder::PAID);
        $this->orderPayment($coach, '2026-11-17', '200', PaymentOrder::DRAFT);
        $service = app(FinanceResetService::class);

        $counts = $service->counts();
        $this->assertSame(3, $counts['coach_payments']);
        $this->assertSame(2, $counts['coach_adjustments']);

        $removed = $service->reset();

        $this->assertSame(3, $removed['coach_payments']);
        $this->assertSame(0, CoachPayment::count());
        $this->assertSame(0, CoachAdjustment::count());
        $this->assertSame(1, SessionCoach::count());
        $this->assertSame(2, PaymentOrder::count()); // orders stay as history
    }
}
