<?php

namespace Tests\Feature\Coaches;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\PaymentOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

/** Coach payment orders are made only from the coach page; the payment-order pages edit them. */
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

    /** A draft coach order, made the only way there is: Pay on the coach's page. */
    private function orderFromCoachPage(User $admin): PaymentOrder
    {
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach', 'bank_name' => 'BNA', 'rib' => '00100000000000009999']);
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), [
            'payment_date' => '2026-11-25', 'gross' => '12000', 'withholding_rate' => '0', 'method' => 'payment_order',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'bank',
        ])->assertSessionHasNoErrors();

        return CoachPayment::sole()->paymentOrder;
    }

    #[Test]
    public function a_payment_order_made_on_the_coach_page_pays_the_coach(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->orderFromCoachPage($admin);

        $this->assertSame('Karim Coach', $order->liveBeneficiaryName());
        $this->assertSame('Karim Coach', $order->beneficiaryLabel());

        $approved = app(PaymentOrderService::class)->approve($order, $admin);
        $this->assertSame('Karim Coach', $approved->beneficiary_name);
    }

    #[Test]
    public function a_new_payment_order_cannot_name_a_coach(): void
    {
        $coach = $this->paidCoach();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('payment-orders.store'), $this->payload(['beneficiary_type' => 'coach', 'beneficiary_id' => $coach->id]))
            ->assertSessionHasErrors(['beneficiary_type' => __('validation.coach_order_from_coach_page')]);

        $this->assertSame(0, PaymentOrder::count());
    }

    #[Test]
    public function a_coach_order_made_on_the_coach_page_still_edits_its_other_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->orderFromCoachPage($admin);

        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->payload([
            'subject' => 'Coach fees, November', 'amount' => $order->amount, 'invoice_number' => 'F-12',
            'beneficiary_type' => 'coach', 'beneficiary_id' => $order->beneficiary_id,
        ]))->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(['Coach fees, November', 'F-12', 'coach'], [$order->subject, $order->invoice_number, $order->beneficiary_type]);
    }

    #[Test]
    public function another_kind_of_order_cannot_become_a_coach_order(): void
    {
        $admin = User::factory()->admin()->create();
        $supplier = Supplier::create(['name' => 'Sport Shop']);
        $this->actingAs($admin)->post(route('payment-orders.store'), $this->payload(['beneficiary_type' => 'supplier', 'beneficiary_id' => $supplier->id]))
            ->assertSessionHasNoErrors();
        $order = PaymentOrder::sole();

        $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->payload([
            'beneficiary_type' => 'coach', 'beneficiary_id' => $this->paidCoach()->id,
        ]))->assertSessionHasErrors('beneficiary_type');

        $this->assertSame('supplier', $order->fresh()->beneficiary_type);
    }

    #[Test]
    public function a_volunteer_or_unknown_coach_is_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->orderFromCoachPage($admin);
        // The coach became a volunteer after the order was made.
        Coach::whereKey($order->beneficiary_id)->update(['is_paid' => false]);

        foreach ([$order->beneficiary_id, 999999] as $id) {
            $this->actingAs($admin)->put(route('payment-orders.update', $order), $this->payload([
                'amount' => $order->amount, 'beneficiary_type' => 'coach', 'beneficiary_id' => $id,
            ]))->assertSessionHasErrors('beneficiary_id');
        }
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
