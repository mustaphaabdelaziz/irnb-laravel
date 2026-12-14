<?php

namespace Tests\Feature\Coaches;

use App\Models\ActivityLog;
use App\Models\CoachPayment;
use App\Models\FiscalYear;
use App\Models\PaymentOrder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Support\FiscalPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPaymentTest extends TestCase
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

    private function payload(array $extra = []): array
    {
        return array_merge([
            'payment_date' => '2026-12-14', 'gross' => '10000', 'withholding_rate' => '10',
            'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'note' => 'November',
            'method' => 'expense', 'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash',
        ], $extra);
    }

    #[Test]
    public function a_direct_payment_records_the_net_as_a_salary_expense(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach']);

        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload())
            ->assertRedirect()->assertSessionHas('success', 'flash.coach_paid');

        $payment = CoachPayment::sole();
        $this->assertSame(['10000.00', '10.00', '1000.00', '9000.00'], [$payment->gross, $payment->withholding_rate, $payment->withheld, $payment->net]);
        $this->assertSame(['2026-11-01', '2026-11-30', 'expense'], [$payment->period_from, $payment->period_to, $payment->method]);

        $tx = Transaction::findOrFail($payment->transaction_id);
        $this->assertSame('expense', $tx->transaction_type);
        $this->assertSame('9000.00', $tx->amount);
        $this->assertSame($this->salCategory()->id, $tx->finance_category_id);
        $this->assertSame('Paid', $tx->status);
        $this->assertSame(['Coach', $coach->id], [$tx->related_entity_type, (int) $tx->related_entity_id]);
        $this->assertStringContainsString('Karim Coach', $tx->title);
        $this->assertSame('2026-12-14', $tx->transaction_date->format('Y-m-d'));

        $log = ActivityLog::where('action', ActivityAction::COACH_PAID)->sole();
        $this->assertSame($coach->id, (int) $log->subject_id);
    }

    #[Test]
    public function withholding_is_rounded_half_up_to_the_cent(): void
    {
        $coach = $this->paidCoach();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload(['gross' => '333.33', 'withholding_rate' => '15']));
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload(['gross' => '1234.56', 'withholding_rate' => '7.5']));

        $this->assertSame([['50.00', '283.33'], ['92.59', '1141.97']], CoachPayment::orderBy('id')->get()->map(fn ($p) => [$p->withheld, $p->net])->all());
    }

    #[Test]
    public function a_payment_order_payment_creates_a_draft_order_for_the_coach(): void
    {
        $coach = $this->paidCoach('1500', ['bank_name' => 'BNA', 'rib' => '00100000000000009999']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $coach), $this->payload(['method' => 'payment_order', 'finance_account_id' => null, 'payment_method' => null]))
            ->assertSessionHas('success', 'flash.coach_payment_order_created');

        $payment = CoachPayment::sole();
        $order = PaymentOrder::findOrFail($payment->payment_order_id);
        $this->assertNull($payment->transaction_id);
        $this->assertSame(PaymentOrder::DRAFT, $order->status);
        $this->assertSame(['coach', $coach->id], [$order->beneficiary_type, (int) $order->beneficiary_id]);
        $this->assertSame(['BNA', '00100000000000009999'], [$order->beneficiary_bank, $order->beneficiary_rib]);
        $this->assertSame('9000.00', $order->amount);
        $this->assertSame($this->salCategory()->id, $order->finance_category_id);
        $this->assertSame(0, Transaction::count());
        $this->assertSame(CoachPayment::PENDING, $payment->state());
    }

    #[Test]
    public function a_closed_season_refuses_the_payment_and_records_nothing(): void
    {
        FiscalYear::firstOrCreate(['year' => FiscalPeriod::keyForDate('2026-12-14')])->update(['status' => 'closed']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload())
            ->assertSessionHas('error', fn ($e) => is_array($e) && $e['key'] === 'flash.season_closed');

        $this->assertSame(0, CoachPayment::count());
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function validation_needs_a_cash_box_and_method_for_a_direct_payment(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload(['finance_account_id' => null, 'payment_method' => null, 'gross' => '0']))
            ->assertSessionHasErrors(['finance_account_id', 'payment_method', 'gross']);
    }

    #[Test]
    public function a_volunteer_cannot_be_paid(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->coach()), $this->payload())
            ->assertNotFound();
    }

    #[Test]
    public function paying_needs_finance_add_and_coaches_view(): void
    {
        $coach = $this->paidCoach();
        $this->actingAs($this->userWith(['finance' => ['view'], 'coaches' => ['view']]))
            ->post(route('coaches.payments.store', $coach), $this->payload())->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add']]))
            ->post(route('coaches.payments.store', $coach), $this->payload())->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add'], 'coaches' => ['view']]))
            ->post(route('coaches.payments.store', $coach), $this->payload(['method' => 'payment_order']))->assertForbidden();

        $this->assertSame(0, CoachPayment::count());
    }

    #[Test]
    public function finance_add_without_finance_view_cannot_pay(): void
    {
        $this->actingAs($this->userWith(['finance' => ['add'], 'coaches' => ['view']]))
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload())->assertForbidden();

        $this->assertSame(0, CoachPayment::count());
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function extra_decimals_are_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload(['gross' => '10.005', 'withholding_rate' => '7.555']))
            ->assertSessionHasErrors(['gross', 'withholding_rate']);
    }

    #[Test]
    public function a_missing_salary_category_is_reported(): void
    {
        $this->salCategory()->update(['code' => 'OLD']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.payments.store', $this->paidCoach()), $this->payload())
            ->assertSessionHas('error', 'flash.coach_no_salary_category');
        $this->assertSame(0, CoachPayment::count());
    }

    #[Test]
    public function editing_a_coach_expense_keeps_its_coach_link(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), $this->payload());
        $tx = Transaction::sole();

        $this->actingAs($admin)->put(route('transactions.update', $tx), [
            'title' => 'Coach fees (fixed)', 'amount' => $tx->amount, 'transaction_type' => 'expense',
            'finance_category_id' => $tx->finance_category_id, 'finance_account_id' => $tx->finance_account_id,
            'transaction_date' => '2026-12-14', 'payment_method' => 'cash',
            'related_entity_type' => null, 'related_entity_id' => null,
        ])->assertSessionHasNoErrors();

        $tx->refresh();
        $this->assertSame('Coach fees (fixed)', $tx->title);
        $this->assertSame(['Coach', $coach->id], [$tx->related_entity_type, (int) $tx->related_entity_id]);
    }
}
