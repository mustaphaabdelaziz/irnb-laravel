<?php

namespace Tests\Feature\Services;

use App\Models\ActivityLog;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Services\ServiceLedger;
use App\Support\PermissionMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServicePaymentTest extends TestCase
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

    private function payload(array $extra = []): array
    {
        return array_merge([
            'payment_date' => '2026-12-20', 'amount' => '3000', 'method' => 'expense',
            'finance_category_id' => $this->transport()->id, 'finance_account_id' => $this->cashBox()->id,
            'payment_method' => 'cash', 'period_from' => '2026-12-01', 'period_to' => '2026-12-15',
        ], $extra);
    }

    private function balance(Service $service): string
    {
        return app(ServiceLedger::class)->build($service->fresh())['totals']['balance'];
    }

    #[Test]
    public function a_direct_expense_pays_the_supplier_with_its_invoice_and_scan(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create(['preferred_lng' => 'en']);
        $service = $this->service();
        $this->trip($service, '2026-12-01');
        $this->trip($service, '2026-12-03');

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload([
            'invoice_number' => 'F-2026-118', 'invoice_date' => '2026-12-19', 'note' => 'Décembre',
            'receipt' => UploadedFile::fake()->create('facture.pdf', 100, 'application/pdf'),
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.service_paid');

        $payment = ServicePayment::sole();
        $tx = $payment->transaction;
        $this->assertSame(
            [ServicePayment::EXPENSE, '3000.00', '2026-12-01', '2026-12-15', 'Décembre', $admin->id],
            [$payment->method, $payment->amount, $payment->period_from, $payment->period_to, $payment->note, $payment->created_by],
        );
        $this->assertSame(
            ['expense', '3000.00', $service->supplier_id, $this->transport()->id, 'F-2026-118', '2026-12-19', 'Transport Amine'],
            [$tx->transaction_type, $tx->amount, (int) $tx->supplier_id, (int) $tx->finance_category_id, $tx->invoice_number, $tx->invoice_date->format('Y-m-d'), $tx->payment_holder],
        );
        $this->assertStringContainsString('Bus natation', $tx->title);
        $this->assertNotNull($tx->receipt_filename);
        Storage::disk('local')->assertExists($tx->receipt_filename);
        $this->assertSame('0.00', $this->balance($service));
        $this->assertSame(1, ActivityLog::where('action', ActivityAction::SERVICE_PAID)->count());
    }

    #[Test]
    public function the_expense_category_can_differ_from_the_service_default(): void
    {
        $fuel = FinanceCategory::create(['type' => 'expense', 'name' => 'Carburant', 'is_active' => true]);
        $service = $this->service();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('services.payments.store', $service), $this->payload(['finance_category_id' => $fuel->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame($fuel->id, (int) ServicePayment::sole()->transaction->finance_category_id);
    }

    #[Test]
    public function a_payment_order_counts_only_once_it_is_paid(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->service();
        $this->trip($service, '2026-12-01', '3000');

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload([
            'method' => 'payment_order', 'invoice_number' => 'F-7',
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.service_payment_order_created');

        $payment = ServicePayment::sole();
        $order = $payment->paymentOrder;
        $this->assertNull($payment->transaction_id);
        $this->assertSame(
            [PaymentOrder::DRAFT, 'supplier', $service->supplier_id, '3000.00', 'F-7'],
            [$order->status, $order->beneficiary_type, (int) $order->beneficiary_id, $order->amount, $order->invoice_number],
        );
        $this->assertSame([ServicePayment::PENDING, '3000.00'], [$payment->state(), $this->balance($service)]);

        $this->actingAs($admin)->post(route('payment-orders.approve', $order))->assertSessionHas('success', 'flash.payment_order_approved');
        $this->actingAs($admin)->post(route('payment-orders.pay', $order), ['payment_date' => '2026-12-22'])
            ->assertSessionHas('success', 'flash.payment_order_paid');

        $payment->refresh();
        $this->assertSame([ServicePayment::COUNTED, '2026-12-22', '0.00'], [$payment->state(), $payment->countedOn(), $this->balance($service)]);
        $expense = $order->fresh()->transaction;
        $this->assertSame([$service->supplier_id, 'F-7'], [(int) $expense->supplier_id, $expense->invoice_number]);
    }

    #[Test]
    public function paying_needs_finance_add_and_services_view_and_an_order_needs_payment_orders_add(): void
    {
        $service = $this->service();
        $url = route('services.payments.store', $service);

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->post($url, $this->payload())->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add']]))->post($url, $this->payload())->assertForbidden();
        $payer = $this->userWith(['services' => ['view'], 'finance' => ['view', 'add']]);
        $this->actingAs($payer)->post($url, $this->payload(['method' => 'payment_order']))->assertForbidden();
        $this->assertSame(0, ServicePayment::count());

        $this->actingAs($payer)->post($url, $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(1, ServicePayment::count());
    }

    #[Test]
    public function a_failed_payment_leaves_no_scan_behind(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $service = $this->service();
        // A transaction creates the season row; closing it makes the expense fail.
        $this->serviceExpense('2026-12-01', '10');
        \App\Models\FiscalYear::query()->update(['status' => 'closed']);

        try {
            $this->actingAs($admin)->withoutExceptionHandling()->post(route('services.payments.store', $service), $this->payload([
                'receipt' => UploadedFile::fake()->create('facture.pdf', 100, 'application/pdf'),
            ]));
            $this->fail('The closed season should refuse the expense.');
        } catch (\App\Exceptions\ClosedFiscalYearException) {
        }

        $this->assertSame(0, ServicePayment::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function a_payment_order_ignores_an_uploaded_scan(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $service = $this->service();

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload([
            'method' => 'payment_order', 'receipt' => UploadedFile::fake()->create('facture.pdf', 100, 'application/pdf'),
        ]))->assertSessionHasNoErrors();

        $this->assertSame(1, ServicePayment::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function the_method_error_names_the_payment_type_and_no_global_label_exists(): void
    {
        $admin = User::factory()->admin()->create(['preferred_lng' => 'en']);
        $service = $this->service();

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload(['method' => 'cheque_book']))
            ->assertSessionHasErrors(['method' => trans('validation.in', ['attribute' => 'Payment type'], 'en')]);
        $this->assertArrayNotHasKey('method', \App\Support\ValidationAttributes::for('en'));
    }

    #[Test]
    public function a_missing_caisse_reads_plain_required_without_the_raw_method_value(): void
    {
        $admin = User::factory()->admin()->create(['preferred_lng' => 'ar']);
        $service = $this->service();

        $this->actingAs($admin)->post(route('services.payments.store', $service), $this->payload(['finance_account_id' => null, 'payment_method' => null]))
            ->assertSessionHasErrors(['finance_account_id', 'payment_method']);
        foreach (['finance_account_id', 'payment_method'] as $field) {
            $this->assertStringNotContainsString('expense', session('errors')->first($field));
        }
    }

    #[Test]
    public function the_pay_form_is_validated(): void
    {
        $admin = User::factory()->admin()->create();
        $service = $this->service();
        $url = route('services.payments.store', $service);
        $income = FinanceCategory::create(['type' => 'income', 'name' => 'Dons', 'is_active' => true]);

        $this->actingAs($admin)->post($url, $this->payload(['amount' => '0']))->assertSessionHasErrors('amount');
        $this->actingAs($admin)->post($url, $this->payload(['finance_category_id' => null]))->assertSessionHasErrors('finance_category_id');
        $this->actingAs($admin)->post($url, $this->payload(['finance_category_id' => $income->id]))->assertSessionHasErrors('finance_category_id');
        $this->actingAs($admin)->post($url, $this->payload(['finance_account_id' => null]))->assertSessionHasErrors('finance_account_id');
        $this->actingAs($admin)->post($url, $this->payload(['period_to' => '2026-11-01']))->assertSessionHasErrors('period_to');
        $this->actingAs($admin)->post($url, $this->payload(['method' => 'cheque_book']))->assertSessionHasErrors('method');

        $this->assertSame(0, ServicePayment::count());
    }

    #[Test]
    public function the_money_routes_are_finance_rights(): void
    {
        $this->assertSame(['finance', 'add'], PermissionMap::resolve('services.payments.store'));
        $this->assertSame(['finance', 'view'], PermissionMap::resolve('services.statement'));
    }
}
