<?php

namespace Tests\Feature\Services;

use App\Models\PaymentOrder;
use App\Models\ServicePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Services\ServiceLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

/**
 * A service payment freezes what it paid (spec 2026-12-25, P3): its expense
 * or its order keeps its amount and supplier and is only cancelled; the trips
 * it covers are not deleted and keep their price; the service keeps its supplier.
 */
class ServiceLocksTest extends TestCase
{
    use RefreshDatabase, ServiceMoneyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-26 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Two trips at 1 500 and a payment of 2 000: the first is Paid, the second Partial. */
    private function paid(User $admin, string $method = 'expense'): ServicePayment
    {
        $service = $this->service();
        $this->trip($service, '2026-12-01');
        $this->trip($service, '2026-12-03');
        $this->actingAs($admin)->post(route('services.payments.store', $service), [
            'payment_date' => '2026-12-20', 'amount' => '2000', 'method' => $method,
            'finance_category_id' => $this->transport()->id, 'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        return ServicePayment::sole();
    }

    /** The transaction edit form as it would be sent back unchanged. */
    private function txForm(Transaction $tx, array $extra = []): array
    {
        return array_merge([
            'title' => $tx->title, 'amount' => $tx->amount, 'transaction_type' => $tx->transaction_type,
            'finance_category_id' => $tx->finance_category_id, 'finance_account_id' => $tx->finance_account_id,
            'transaction_date' => $tx->transaction_date->format('Y-m-d'), 'payment_method' => $tx->payment_method,
            'supplier_id' => $tx->supplier_id, 'related_entity_type' => null, 'related_entity_id' => null,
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
    public function a_service_expense_is_locked_against_copies(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = $this->paid($admin)->transaction;

        $this->assertArrayHasKey($tx->id, Transaction::copyLockedIds([$tx->id]));
        $this->actingAs($admin)->get(route('transactions.edit', $tx))
            ->assertInertia(fn (Assert $page) => $page->component('Transactions/Edit')->where('moneyLock', 'service'));
        $this->actingAs($admin)->get(route('transactions.correct', $tx))
            ->assertRedirect(route('transactions.show', $tx))
            ->assertSessionHas('error', 'flash.transaction_locked_service');
    }

    #[Test]
    public function a_service_expense_refuses_a_new_amount_but_saves_its_note(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = $this->paid($admin)->transaction;

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['amount' => '999']))
            ->assertSessionHas('error', 'flash.transaction_locked_service');
        $this->assertSame(['2000.00', false], [$tx->fresh()->amount, $tx->fresh()->archived]);

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['description' => 'Facture décembre']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Facture décembre', $tx->fresh()->description);
    }

    #[Test]
    public function cancelling_the_expense_voids_the_payment_and_frees_its_trips(): void
    {
        $admin = User::factory()->admin()->create();
        $payment = $this->paid($admin);
        $service = $payment->service;

        $this->actingAs($admin)->post(route('transactions.cancel', $payment->transaction_id), ['reason' => 'Erreur de montant'])
            ->assertSessionHasNoErrors();

        $this->assertSame(ServicePayment::VOID, $payment->fresh()->state());
        $this->assertSame('3000.00', app(ServiceLedger::class)->build($service->fresh())['totals']['balance']);
        $first = $service->trips()->orderBy('date')->first();
        $this->actingAs($admin)->delete(route('services.trips.destroy', [$service, $first]))
            ->assertSessionHas('success', 'flash.service_trip_deleted');
    }

    #[Test]
    public function a_covered_trip_is_not_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        [$paid, $partial] = $service->trips()->orderBy('date')->get()->all();
        $unpaid = $this->trip($service, '2026-12-08');

        foreach ([$paid, $partial] as $trip) {
            $this->actingAs($admin)->delete(route('services.trips.destroy', [$service, $trip]))
                ->assertSessionHas('error', 'flash.service_trip_paid');
            $this->assertModelExists($trip);
        }
        $this->actingAs($admin)->delete(route('services.trips.destroy', [$service, $unpaid]))
            ->assertSessionHas('success', 'flash.service_trip_deleted');
        $this->assertModelMissing($unpaid);
    }

    #[Test]
    public function a_covered_trip_keeps_its_price_but_not_its_note(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        $paid = $service->trips()->orderBy('date')->first();
        $unpaid = $this->trip($service, '2026-12-08');

        $this->actingAs($admin)->put(route('services.trips.update', [$service, $paid]), ['date' => '2026-12-01', 'price' => '1000'])
            ->assertSessionHasErrors('price');
        $this->assertSame('1500.00', $paid->fresh()->price);

        $this->actingAs($admin)->put(route('services.trips.update', [$service, $paid]), ['date' => '2026-12-01', 'price' => '1500', 'note' => 'Aller-retour'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Aller-retour', $paid->fresh()->note);

        $this->actingAs($admin)->put(route('services.trips.update', [$service, $unpaid]), ['date' => '2026-12-08', 'price' => '1800'])
            ->assertSessionHasNoErrors();
        $this->assertSame('1800.00', $unpaid->fresh()->price);
    }

    #[Test]
    public function a_service_order_keeps_its_supplier_and_amount(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->paid($admin, 'payment_order')->paymentOrder;
        $other = $this->supplier('Autocars Nour');
        $url = route('payment-orders.update', $order);

        $this->actingAs($admin)->put($url, $this->orderForm($order, ['amount' => '5000']))
            ->assertSessionHasErrors(['amount' => __('validation.service_payment_amount_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['beneficiary_id' => $other->id]))
            ->assertSessionHasErrors(['beneficiary_id' => __('validation.service_payment_payee_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['beneficiary_type' => 'user', 'beneficiary_id' => $admin->id]))
            ->assertSessionHasErrors(['beneficiary_type' => __('validation.service_payment_payee_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['beneficiary_id' => null]))
            ->assertSessionHasErrors(['beneficiary_id' => __('validation.service_payment_payee_locked')]);
        $this->actingAs($admin)->put($url, $this->orderForm($order, ['subject' => 'Bus natation, décembre']))
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(
            ['supplier', $this->supplier()->id, '2000.00', 'Bus natation, décembre'],
            [$order->beneficiary_type, (int) $order->beneficiary_id, $order->amount, $order->subject],
        );
    }

    #[Test]
    public function a_covered_trip_cannot_slide_out_of_its_cover_by_date(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        [$paid, $partial] = $service->trips()->orderBy('date')->get()->all();
        $this->trip($service, '2026-12-08');
        $url = route('services.trips.update', [$service, $partial]);

        $this->actingAs($admin)->put($url, ['date' => '2026-12-10', 'price' => '1500'])
            ->assertSessionHasErrors('date');
        $this->assertSame('2026-12-03', $partial->fresh()->date);

        // Still before the unpaid trip: still covered, so the move is fine.
        $this->actingAs($admin)->put($url, ['date' => '2026-12-05', 'price' => '1500'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-05', $partial->fresh()->date);
    }

    #[Test]
    public function a_service_expense_keeps_its_supplier(): void
    {
        $admin = User::factory()->admin()->create();
        $tx = $this->paid($admin)->transaction;
        $other = $this->supplier('Autocars Nour');

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['supplier_id' => $other->id, 'description' => 'Note']))
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->supplier()->id, 'Note'], [$tx->fresh()->supplier_id, $tx->fresh()->description]);
    }

    #[Test]
    public function a_paid_service_orders_expense_keeps_its_supplier_and_the_form_says_so(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->paid($admin, 'payment_order')->paymentOrder;
        $this->actingAs($admin)->post(route('payment-orders.approve', $order))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('payment-orders.pay', $order), ['payment_date' => '2026-12-22'])->assertSessionHasNoErrors();
        $tx = $order->fresh()->transaction;
        $other = $this->supplier('Autocars Nour');

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->txForm($tx, ['supplier_id' => $other->id, 'description' => 'Note']))
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->supplier()->id, 'Note'], [$tx->fresh()->supplier_id, $tx->fresh()->description]);

        $this->actingAs($admin)->get(route('transactions.edit', $tx))
            ->assertInertia(fn (Assert $page) => $page->where('supplierLocked', true));
    }

    #[Test]
    public function the_order_edit_form_is_told_when_a_service_payment_locks_it(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->paid($admin, 'payment_order')->paymentOrder;

        $this->actingAs($admin)->get(route('payment-orders.edit', $order))
            ->assertInertia(fn (Assert $page) => $page->where('serviceLocked', true));
    }

    #[Test]
    public function a_service_with_payments_keeps_its_supplier(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->paid($admin)->service;
        $other = $this->supplier('Autocars Nour');

        $this->actingAs($admin)->put(route('services.update', $service), ['supplier_id' => $other->id, 'name' => 'Bus natation', 'default_price' => 1500])
            ->assertSessionHasErrors('supplier_id');
        $this->actingAs($admin)->put(route('services.update', $service), ['supplier_id' => $service->supplier_id, 'name' => 'Bus piscine', 'default_price' => 1500])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Bus piscine', $this->supplier()->id], [$service->fresh()->name, $service->fresh()->supplier_id]);
    }
}
