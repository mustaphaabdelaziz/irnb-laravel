<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\RecalculatePlayerDebtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SubscriptionBillingTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makePlayer(float $debt = 0): Player
    {
        return Player::create([
            'membership_id' => '9'.str_pad((string) ++$this->seq, 9, '0', STR_PAD_LEFT),
            'firstname' => 'P'.$this->seq,
            'lastname' => 'Test',
            'is_student' => true,
            'outstanding_debt' => $debt,
        ]);
    }

    private function makeSub(Player $player, float $owed, bool $mandatory = true): PlayerSubscription
    {
        return PlayerSubscription::create([
            'player_id' => $player->id,
            'subscription_id' => null,
            'transaction_id' => null,
            'year' => (int) now()->year,
            'status_at_time' => 'student',
            'is_mandatory' => $mandatory,
            'amount_owed' => $owed,
            'amount_paid' => 0,
        ]);
    }

    private function pay(PlayerSubscription $sub, float $amount, string $category = 'subscription'): Transaction
    {
        return Transaction::create([
            'amount' => $amount,
            'transaction_date' => now(),
            'transaction_type' => 'income',
            'category' => $category,
            'status' => 'Paid',
            'related_entity_type' => 'Player',
            'related_entity_id' => $sub->player_id,
            'player_subscription_id' => $sub->id,
            'fiscal_year' => $sub->year,
        ]);
    }

    #[Test]
    public function amount_paid_is_the_sum_of_linked_payments(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);

        $this->pay($sub, 500);
        $this->pay($sub, 300);

        app(RecalculatePlayerDebtService::class)->forSubscription($sub->fresh());

        $this->assertSame(800.0, (float) $sub->fresh()->amount_paid);
        $this->assertSame(1200.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function optional_subscriptions_are_included_in_debt_once_assigned(): void
    {
        $player = $this->makePlayer();
        $mandatory = $this->makeSub($player, 2000, true);
        $optional = $this->makeSub($player, 1500, false);

        app(RecalculatePlayerDebtService::class)->forPlayer($player->fresh());

        // Assigning an obligation means it is owed, optional or not: 2000 + 1500.
        $this->assertSame(3500.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function an_exempt_subscription_is_excluded_from_debt(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        app(RecalculatePlayerDebtService::class)->forPlayer($player->fresh());
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);

        $sub->update(['is_exempt' => true]);
        app(RecalculatePlayerDebtService::class)->forPlayer($player->fresh());

        $this->assertTrue($sub->fresh()->isExempt());
        $this->assertSame('exempt', $sub->fresh()->payment_status);
        $this->assertSame(0.0, (float) $sub->fresh()->remaining_amount);
        $this->assertSame(0.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function a_donation_payment_no_longer_exempts_the_subscription(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $this->pay($sub, 100, 'donation');

        app(RecalculatePlayerDebtService::class)->forSubscription($sub->fresh());

        // Donation is now player-level income; it does not waive the subscription.
        $this->assertFalse($sub->fresh()->isExempt());
    }

    #[Test]
    public function existing_donation_exemptions_are_backfilled(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        // Simulate a pre-migration donation-based exemption: a donation payment
        // exists but is_exempt was reset to its default so we can prove the
        // backfill logic re-flags it.
        $this->pay($sub, 100, 'donation');
        $sub->forceFill(['is_exempt' => false])->saveQuietly();

        // Re-run the backfill query the migration performs.
        \Illuminate\Support\Facades\DB::table('player_subscriptions')
            ->whereIn('id', function ($q) {
                $q->select('player_subscription_id')->from('transactions')
                    ->where('category', 'donation')->where('archived', false)
                    ->whereNotNull('player_subscription_id');
            })
            ->update(['is_exempt' => true]);

        $this->assertTrue($sub->fresh()->isExempt());
    }

    #[Test]
    public function editing_a_payment_amount_resyncs_debt(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 1000);

        $this->assertSame(1000.0, (float) $player->fresh()->outstanding_debt);

        $payment->update(['amount' => 500]);

        $this->assertSame(500.0, (float) $sub->fresh()->amount_paid);
        $this->assertSame(1500.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function archiving_a_payment_raises_debt_again(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 2000);

        $this->assertSame(0.0, (float) $player->fresh()->outstanding_debt);

        $payment->update(['archived' => true]);

        $this->assertSame(0.0, (float) $sub->fresh()->amount_paid);
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function cancelling_a_payment_lowers_amount_paid_and_raises_debt(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 1200);

        $this->assertSame(800.0, (float) $player->fresh()->outstanding_debt);

        $payment->update(['archived' => true]);

        $this->assertSame(0.0, (float) $sub->fresh()->amount_paid);
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function assigning_optional_subscription_adds_debt_but_no_income(): void
    {
        $admin = User::factory()->create(['privileges' => ['admin'], 'is_active' => true, 'email_verified_at' => now()]);
        $player = $this->makePlayer();
        $optional = Subscription::create([
            'name' => 'Camp', 'year' => (int) now()->year,
            'amount_student' => 1500, 'amount_worker' => 1500,
            'is_mandatory' => false, 'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('subscriptions.assignOne', $optional), ['player_id' => $player->id])
            ->assertRedirect();

        // Still cash-basis: assigning bills nobody, so no income transaction...
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('player_subscriptions', 1);
        $this->assertFalse((bool) PlayerSubscription::first()->is_mandatory);
        // ...but the optional obligation is now owed.
        $this->assertSame(1500.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function assigning_from_the_player_page_returns_there_unpaid(): void
    {
        $admin = User::factory()->create(['privileges' => ['admin'], 'is_active' => true, 'email_verified_at' => now()]);
        $player = $this->makePlayer();
        $annual = Subscription::create([
            'name' => 'Annual', 'year' => (int) now()->year,
            'amount_student' => 2000, 'amount_worker' => 3000,
            'is_mandatory' => true, 'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('players.show', $player))
            ->post(route('subscriptions.assignOne', $annual), ['player_id' => $player->id])
            ->assertRedirect(route('players.show', $player))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame('unpaid', PlayerSubscription::first()->payment_status);
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function assigning_mandatory_subscription_adds_debt_without_income(): void
    {
        $admin = User::factory()->create(['privileges' => ['admin'], 'is_active' => true, 'email_verified_at' => now()]);
        $player = $this->makePlayer();
        $mandatory = Subscription::create([
            'name' => 'Annual', 'year' => (int) now()->year,
            'amount_student' => 2000, 'amount_worker' => 3000,
            'is_mandatory' => true, 'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('subscriptions.assignOne', $mandatory), ['player_id' => $player->id])
            ->assertRedirect();

        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function recording_a_payment_links_it_and_lowers_debt(): void
    {
        $admin = User::factory()->create(['privileges' => ['admin'], 'is_active' => true, 'email_verified_at' => now()]);
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        app(RecalculatePlayerDebtService::class)->forPlayer($player->fresh());

        $this->actingAs($admin)
            ->post(route('players.transactions.store', $player), [
                'player_subscription_id' => $sub->id,
                'amount' => 800,
                'category' => 'subscription',
                'payment_method' => 'cash',
            ])
            ->assertRedirect();

        $payment = Transaction::firstOrFail();
        $this->assertSame($sub->id, $payment->player_subscription_id);
        $this->assertSame(800.0, (float) $sub->fresh()->amount_paid);
        $this->assertSame(1200.0, (float) $player->fresh()->outstanding_debt);
    }
}
