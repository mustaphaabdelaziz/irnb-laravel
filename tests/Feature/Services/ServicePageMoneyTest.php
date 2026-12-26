<?php

namespace Tests\Feature\Services;

use App\Models\FinanceAccount;
use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ServiceMoneyFixtures;
use Tests\TestCase;

class ServicePageMoneyTest extends TestCase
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

    /** Three trips (1 500, 1 500, 1 800), a counted expense of 2 000 and a draft order of 500. */
    private function seedMoney(): Service
    {
        $service = $this->service();
        $this->trip($service, '2026-12-01');
        $this->trip($service, '2026-12-03');
        $this->trip($service, '2026-12-08', '1800');
        $this->expensePayment($service, '2026-12-10', '2000');
        $this->orderPayment($service, '2026-12-12', '500', PaymentOrder::DRAFT);

        return $service;
    }

    #[Test]
    public function a_finance_user_sees_the_balance_the_trip_statuses_and_the_payments(): void
    {
        $service = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())->get(route('services.show', $service))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Show')
                ->where('money.totals.owed', '4800.00')
                ->where('money.totals.paid', '2000.00')
                ->where('money.totals.balance', '2800.00')
                ->where('trips.0.date', '2026-12-08')
                ->where('trips.0.paid_status', 'unpaid')
                ->where('trips.1.paid_status', 'partial')
                ->where('trips.2.paid_status', 'paid')
                ->where('money.range.opening', '0.00')
                ->where('money.range.closing', '2800.00')
                ->has('money.range.payments', 2)
                ->where('money.range.payments.0.state', 'counted')
                ->where('money.range.payments.0.amount', '2000.00')
                ->where('money.range.payments.1.state', 'pending')
                ->missing('money.range.trips')
                ->where('canPay', true)
                ->where('payOptions.categories', fn ($categories) => collect($categories)->contains('name', 'Transport'))
                ->where('payOptions.canPaymentOrder', true)
                ->has('payOptions.accounts', FinanceAccount::selectable()->count()));
    }

    #[Test]
    public function without_finance_the_page_carries_no_money(): void
    {
        $service = $this->seedMoney();

        $this->actingAs($this->userWith(['services' => ['view', 'add', 'edit', 'delete']]))->get(route('services.show', $service))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Show')
                ->has('trips', 3)
                ->missing('trips.0.price')
                ->missing('trips.0.paid_status')
                ->missing('money')
                ->missing('canPay')
                ->missing('payOptions')
                ->where('canSeeMoney', false));
    }

    #[Test]
    public function finance_view_without_add_sees_money_but_cannot_pay(): void
    {
        $service = $this->seedMoney();

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->get(route('services.show', $service))
            ->assertInertia(fn (Assert $page) => $page
                ->where('money.totals.balance', '2800.00')
                ->where('canPay', false)
                ->where('payOptions', null));
    }

    #[Test]
    public function the_period_moves_the_opening_and_the_payments_listed(): void
    {
        $service = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())->get(route('services.show', [$service, 'from' => '2026-12-11', 'to' => '2026-12-31']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('money.range.opening', '2800.00')
                ->has('money.range.payments', 1)
                ->where('money.range.payments.0.state', 'pending')
                ->where('money.range.totals.paid', '0.00'));
    }
}
