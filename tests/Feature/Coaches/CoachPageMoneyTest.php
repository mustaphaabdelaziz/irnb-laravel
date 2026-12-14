<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPageMoneyTest extends TestCase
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

    private function seedMoney(): \App\Models\Coach
    {
        $coach = $this->paidCoach('1000', ['withholding_rate' => '10']);
        $u15 = $this->category();
        $this->line($this->training($u15, '2026-10-20', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->expensePayment($coach, '2026-11-15', '1500', '10');
        $this->adjustment($coach, '2026-11-20', '-100', 'Late');

        return $coach;
    }

    #[Test]
    public function finance_view_sees_statuses_balance_and_the_range(): void
    {
        $coach = $this->seedMoney();
        $viewer = $this->userWith(['coaches' => ['view'], 'finance' => ['view']]);

        $this->actingAs($viewer)->get(route('coaches.show', [$coach, 'from' => '2026-11-01', 'to' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Coaches/Show')
                ->where('sessions.0.status', 'partial')
                ->has('sessions.0.line_id')
                ->where('coach.withholding_rate', '10.00')
                ->where('money.balance', '400.00')
                ->where('money.range.opening', '1000.00')
                ->where('money.range.closing', '400.00')
                ->where('money.range.totals.paid_gross', '1500.00')
                ->where('money.range.totals.deductions', '100.00')
                ->has('money.range.payments', 1)
                ->has('money.range.adjustments', 1)
                ->where('canPay', false));
    }

    #[Test]
    public function finance_add_can_pay_and_gets_the_cash_boxes(): void
    {
        $coach = $this->seedMoney();
        $box = $this->cashBox();

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view', 'add']]))->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canPay', true)
                ->where('payOptions.accounts.0.id', $box->id)
                ->where('payOptions.canPaymentOrder', false)
                ->has('payOptions.methods'));
    }

    #[Test]
    public function without_finance_view_no_money_leaves_the_server(): void
    {
        $coach = $this->seedMoney();

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('money')
                ->missing('payOptions')
                ->missing('coach.withholding_rate')
                ->missing('sessions.0.status')
                ->missing('sessions.0.rate')
                ->has('sessions.0.line_id'));
    }

    #[Test]
    public function the_money_page_renders_for_a_finance_user(): void
    {
        $coach = $this->seedMoney();

        $this->actingAs(User::factory()->admin()->create())->get(route('coaches.show', $coach))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/Show', true)->has('money'));
    }

    #[Test]
    public function a_volunteer_page_has_no_money_even_with_finance_view(): void
    {
        $coach = $this->coach();
        $this->line($this->training($this->category(), '2026-11-10', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '0']);

        $this->actingAs(User::factory()->admin()->create())->get(route('coaches.show', $coach))
            ->assertInertia(fn (Assert $page) => $page->missing('money')->missing('sessions.0.status'));
    }
}
