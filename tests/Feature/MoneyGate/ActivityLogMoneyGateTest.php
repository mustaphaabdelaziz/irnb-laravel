<?php

namespace Tests\Feature\MoneyGate;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Money gate: the activity log shows no amount, total or money property without Finance → view. */
class ActivityLogMoneyGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function viewer(array $extra = []): User
    {
        return User::factory()->create([
            'privileges' => ['user'],
            'role_id' => Role::factory()->create(['permissions' => ['users' => ['view']] + $extra])->id,
        ]);
    }

    private function log(User $user, string $action, ?array $properties): void
    {
        ActivityLog::create(['user_id' => $user->id, 'action' => $action, 'properties' => $properties, 'occurred_at' => '2026-10-10 09:00:00']);
    }

    /** A clerk with a payment, a coach payment and a coach presence save that repriced a line. */
    private function clerk(): User
    {
        $clerk = User::factory()->create(['name' => 'Clerk']);
        $this->log($clerk, ActivityAction::PAYMENT_RECORDED, ['amount' => 1500]);
        $this->log($clerk, ActivityAction::COACH_PAID, ['gross' => 1000, 'net' => 900, 'method' => 'cash']);
        $this->log($clerk, ActivityAction::COACH_PRESENCE_SAVED, [
            'changes' => [['coach' => 'Walid', 'from' => 'present', 'to' => 'absent', 'rate_from' => '1000.00', 'rate_to' => null]],
            'paid_changed' => true,
        ]);

        return $clerk;
    }

    #[Test]
    public function the_comparison_has_no_payment_amount_without_finance_view(): void
    {
        $this->clerk();

        $this->actingAs($this->viewer())->get(route('users.activity.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.user.name', 'Clerk')
                ->where('rows.0.payments.count', 1)
                ->missing('rows.0.payments.amount'));

        $this->actingAs($this->viewer(['finance' => ['view']]))->get(route('users.activity.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.payments.amount', 1500));
    }

    #[Test]
    public function the_summary_has_no_amounts_without_finance_view(): void
    {
        $clerk = $this->clerk();

        $this->actingAs($this->viewer())->get(route('users.activity.show', $clerk))->assertOk()
            ->assertInertia(function (Assert $page) {
                $summary = $page->toArray()['props']['summary'];
                $this->assertNotEmpty($summary);
                foreach ($summary as $row) {
                    $this->assertArrayNotHasKey('amount', $row);
                }
            });

        $this->actingAs($this->viewer(['finance' => ['view']]))->get(route('users.activity.show', $clerk))->assertOk()
            ->assertInertia(function (Assert $page) {
                $payment = collect($page->toArray()['props']['summary'])->firstWhere('action', ActivityAction::PAYMENT_RECORDED);
                $this->assertEquals(1500, $payment['amount']);
            });
    }

    #[Test]
    public function entries_lose_their_money_properties_at_any_depth_without_finance_view(): void
    {
        $clerk = $this->clerk();

        $this->actingAs($this->viewer())->get(route('users.activity.show', [$clerk, 'action' => ActivityAction::COACH_PAID]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('entries.data.0.properties', ['method' => 'cash']));

        $this->actingAs($this->viewer())->get(route('users.activity.show', [$clerk, 'action' => ActivityAction::COACH_PRESENCE_SAVED]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('entries.data.0.properties', ['changes' => [['coach' => 'Walid', 'from' => 'present', 'to' => 'absent']]]));

        $this->actingAs($this->viewer(['finance' => ['view']]))->get(route('users.activity.show', [$clerk, 'action' => ActivityAction::COACH_PAID]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('entries.data.0.properties.gross', 1000)
                ->where('entries.data.0.properties.net', 900));
    }

    #[Test]
    public function my_activity_follows_the_signed_in_users_own_finance_right(): void
    {
        $clerk = User::factory()->create([
            'privileges' => ['user'],
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id,
        ]);
        $this->log($clerk, ActivityAction::PAYMENT_RECORDED, ['amount' => 700, 'type' => 'income']);

        $this->actingAs($clerk)->get(route('profile.activity', ['action' => ActivityAction::PAYMENT_RECORDED]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('summary.0.amount')
                ->where('entries.data.0.properties', ['type' => 'income']));
    }

    #[Test]
    public function without_money_strips_every_money_key_and_keeps_the_rest(): void
    {
        $this->assertSame(
            ['count' => 3, 'reference' => 'OP-1', 'nested' => [['quantity' => 2]]],
            ActivityReport::withoutMoney([
                'count' => 3, 'amount' => 10, 'total' => 20, 'reference' => 'OP-1',
                'nested' => [['quantity' => 2, 'unit_price' => 5, 'rate' => '1.00']],
            ]),
        );
    }
}
