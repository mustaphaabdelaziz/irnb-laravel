<?php

namespace Tests\Feature\Coaches;

use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

/**
 * A coach payment freezes its gross and net: the expense or the payment order
 * it counts through keeps its amount, its type and its beneficiary. Other
 * fields stay editable; archiving the expense or cancelling the order voids it.
 */
class CoachLinkedRecordsLockTest extends TestCase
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

    private function pay(User $admin, string $method = 'expense'): CoachPayment
    {
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach', 'bank_name' => 'BNA', 'rib' => '00100000000000009999']);
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), [
            'payment_date' => '2026-12-14', 'gross' => '10000', 'withholding_rate' => '10', 'method' => $method,
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        return CoachPayment::sole();
    }

    /** The transaction edit form as it would be sent back unchanged. */
    private function txForm(Transaction $tx, array $extra = []): array
    {
        return array_merge([
            'title' => $tx->title, 'amount' => $tx->amount, 'transaction_type' => $tx->transaction_type,
            'finance_category_id' => $tx->finance_category_id, 'finance_account_id' => $tx->finance_account_id,
            'transaction_date' => $tx->transaction_date->format('Y-m-d'), 'payment_method' => $tx->payment_method,
            'related_entity_type' => null, 'related_entity_id' => null,
        ], $extra);
    }

    /** The payment order edit form as it would be sent back unchanged. */
    private function orderForm(PaymentOrder $order, array $extra = []): array
    {
        return array_merge([
            'order_date' => $order->order_date->format('Y-m-d'), 'subject' => $order->subject, 'amount' => $order->amount,
            'finance_category_id' => $order->finance_category_id, 'finance_account_id' => $order->finance_account_id,
            'payment_method' => $order->payment_method ?? 'bank', 'beneficiary_type' => $order->beneficiary_type,
            'beneficiary_id' => $order->beneficiary_id, 'beneficiary_bank' => $order->beneficiary_bank,
            'beneficiary_rib' => $order->beneficiary_rib,
        ], $extra);
    }

    #[Test]
    public function a_coach_expense_refuses_a_new_amount(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = Transaction::findOrFail($this->pay($admin)->transaction_id);

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['amount' => '5000']))
            ->assertSessionHasErrors('amount');

        $this->assertSame('9000.00', $tx->fresh()->amount);
    }

    #[Test]
    public function a_coach_expense_refuses_a_new_type(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = Transaction::findOrFail($this->pay($admin)->transaction_id);
        $income = \App\Models\FinanceCategory::where('type', 'income')->first()
            ?? \App\Models\FinanceCategory::create(['type' => 'income', 'name' => 'Donations', 'code' => 'DON', 'is_active' => true]);

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, [
            'transaction_type' => 'income', 'finance_category_id' => $income->id,
        ]))->assertSessionHasErrors('transaction_type');

        $this->assertSame('expense', $tx->fresh()->transaction_type);
    }

    #[Test]
    public function a_coach_expense_still_saves_its_date_note_account_and_method(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = Transaction::findOrFail($this->pay($admin)->transaction_id);

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, [
            'transaction_date' => '2026-12-10', 'description' => 'Paid by hand', 'payment_method' => 'bank',
        ]))->assertSessionHasNoErrors();

        $tx->refresh();
        $this->assertSame(['2026-12-10', 'Paid by hand', 'bank', '9000.00'], [$tx->transaction_date->format('Y-m-d'), $tx->description, $tx->payment_method, $tx->amount]);
    }

    #[Test]
    public function the_expense_of_a_paid_coach_order_refuses_a_new_amount_and_a_player(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();
        $payment = $this->orderPayment($coach, '2026-12-01', '4000', PaymentOrder::PAID);
        $tx = $payment->paymentOrder->transaction;
        $player = $this->player($this->category());

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['amount' => '100']))
            ->assertSessionHasErrors('amount');
        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, [
            'related_entity_type' => 'Player', 'related_entity_id' => $player->id,
        ]))->assertSessionHasErrors('related_entity_id');

        $tx->refresh();
        $this->assertSame(['4000.00', null], [$tx->amount, $tx->related_entity_type]);
    }

    #[Test]
    public function the_edit_page_says_whether_a_coach_payment_locks_the_expense(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = Transaction::findOrFail($this->pay($admin)->transaction_id);
        $other = $this->expense('2026-12-01', '300');

        $this->actingAs($admin)->get(route('transactions.edit', $tx))
            ->assertInertia(fn (Assert $page) => $page->component('Transactions/Edit')->where('coachLocked', true));
        $this->actingAs($admin)->get(route('transactions.edit', $other))
            ->assertInertia(fn (Assert $page) => $page->where('coachLocked', false));
    }

    #[Test]
    public function an_expense_with_no_coach_payment_stays_fully_editable_by_cancel_and_replace(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = $this->expense('2026-12-01', '300');

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['amount' => '450']))
            ->assertSessionHasNoErrors();

        // A new amount is a cancel + corrected copy, never an in-place change.
        $this->assertTrue($tx->fresh()->archived);
        $this->assertSame('450.00', Transaction::where('replaces_transaction_id', $tx->id)->sole()->amount);
    }

    #[Test]
    public function archiving_a_coach_expense_is_still_allowed_and_voids_the_payment(): void
    {
        $admin = User::factory()->admin()->create();
        $payment = $this->pay($admin);

        $this->actingAs($admin)->post(route('transactions.cancel', $payment->transaction_id), ['reason' => 'test'])->assertSessionHasNoErrors();

        $this->assertSame(CoachPayment::VOID, $payment->fresh()->state());
    }

    #[Test]
    public function a_coach_order_refuses_a_new_amount(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->pay($admin, 'payment_order')->paymentOrder;

        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->orderForm($order, ['amount' => '12000']))
            ->assertSessionHasErrors('amount');

        $this->assertSame('9000.00', $order->fresh()->amount);
    }

    #[Test]
    public function a_coach_order_refuses_another_beneficiary(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->pay($admin, 'payment_order')->paymentOrder;
        $other = $this->paidCoach('1500', ['name' => 'Other Coach']);
        $supplier = \App\Models\Supplier::create(['name' => 'Sport Shop']);

        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->orderForm($order, ['beneficiary_id' => $other->id]))
            ->assertSessionHasErrors('beneficiary_id');
        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->orderForm($order, [
            'beneficiary_type' => 'supplier', 'beneficiary_id' => $supplier->id,
        ]))->assertSessionHasErrors('beneficiary_type');

        $order->refresh();
        $this->assertSame(['coach', CoachPayment::sole()->coach_id], [$order->beneficiary_type, (int) $order->beneficiary_id]);
    }

    #[Test]
    public function changing_a_coach_orders_type_shows_the_lock_not_a_required_field(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->pay($admin, 'payment_order')->paymentOrder;

        // The form clears the beneficiary when the type changes.
        $response = $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->orderForm($order, [
            'beneficiary_type' => 'supplier', 'beneficiary_id' => null, 'beneficiary_bank' => null, 'beneficiary_rib' => null,
        ]));

        $response->assertSessionHasErrors(['beneficiary_type' => __('validation.coach_payment_payee_locked')]);
        $response->assertSessionDoesntHaveErrors('beneficiary_id');
        $this->assertSame('coach', $order->fresh()->beneficiary_type);
    }

    #[Test]
    public function a_coach_order_with_its_coach_cleared_shows_the_lock(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->pay($admin, 'payment_order')->paymentOrder;

        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->orderForm($order, ['beneficiary_id' => null]))
            ->assertSessionHasErrors(['beneficiary_id' => __('validation.coach_payment_payee_locked')]);
        $this->assertNotNull($order->fresh()->beneficiary_id);
    }

    #[Test]
    public function a_coach_order_still_saves_its_other_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->pay($admin, 'payment_order')->paymentOrder;

        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->orderForm($order, [
            'subject' => 'Coach fees, December', 'observation' => 'Bank transfer', 'payment_method' => 'ccp',
        ]))->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(['Coach fees, December', 'Bank transfer', 'ccp', '9000.00'], [$order->subject, $order->observation, $order->payment_method, $order->amount]);
    }
}
