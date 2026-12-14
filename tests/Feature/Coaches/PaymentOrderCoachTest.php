<?php

namespace Tests\Feature\Coaches;

use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\Finance\PaymentOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class PaymentOrderCoachTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    private function payload(array $extra = []): array
    {
        return array_merge([
            'order_date' => '2026-11-25', 'subject' => 'Coach fees', 'amount' => 12000,
            'finance_category_id' => $this->salCategory()->id, 'finance_account_id' => $this->cashBox()->id,
            'payment_method' => 'bank',
        ], $extra);
    }

    #[Test]
    public function a_payment_order_can_pay_a_coach(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach', 'bank_name' => 'BNA', 'rib' => '00100000000000009999']);

        $this->actingAs($admin)->post(route('payment-orders.store'), $this->payload([
            'beneficiary_type' => 'coach', 'beneficiary_id' => $coach->id,
        ]))->assertSessionHasNoErrors();

        $order = PaymentOrder::sole();
        $this->assertSame('Karim Coach', $order->liveBeneficiaryName());
        $this->assertSame('Karim Coach', $order->beneficiaryLabel());

        $approved = app(PaymentOrderService::class)->approve($order, $admin);
        $this->assertSame('Karim Coach', $approved->beneficiary_name);
    }

    #[Test]
    public function an_unknown_coach_is_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('payment-orders.store'), $this->payload(['beneficiary_type' => 'coach', 'beneficiary_id' => 999999]))
            ->assertSessionHasErrors('beneficiary_id');
    }

    #[Test]
    public function the_form_lists_active_paid_coaches_with_bank_details(): void
    {
        $paid = $this->paidCoach('1500', ['name' => 'Paid One', 'bank_name' => 'CPA', 'rib' => '00200000000000001111']);
        $this->coach(['name' => 'Volunteer']);
        $this->paidCoach('1500', ['name' => 'Gone', 'is_active' => false]);

        $this->actingAs(User::factory()->admin()->create())->get(route('payment-orders.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('coaches', 1)
                ->where('coaches.0.id', $paid->id)
                ->where('coaches.0.bank_name', 'CPA')
                ->where('coaches.0.rib', '00200000000000001111'));
    }
}
