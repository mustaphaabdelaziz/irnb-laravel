<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\PlayerChangeOwed;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeOwedRecordingTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    #[Test]
    public function a_surplus_on_one_subscription_becomes_change_owed_by_default(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $caisse->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $lines = Transaction::where('related_entity_id', $player->id)->orderBy('id')->get();
        $this->assertSame(['subscription', 'change_owed'], $lines->pluck('category')->all());
        $this->assertSame([2000.0, 500.0], $lines->map(fn (Transaction $t) => (float) $t->amount)->all());
        $this->assertCount(1, $lines->pluck('payment_group')->filter()->unique());
        $this->assertNotNull($lines[1]->payment_group);
        $this->assertSame(0, Transaction::where('category', 'donation')->count());

        $row = PlayerChangeOwed::sole();
        $this->assertSame(500.0, (float) $row->amount);
        $this->assertSame(PlayerChangeOwed::OPEN, $row->status);
        $this->assertEquals($lines[1]->id, $row->source_transaction_id);
        $this->assertSame($lines[1]->payment_group, $row->payment_group);
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
        $this->assertSame(0.0, (float) $player->fresh()->outstanding_debt);
        // Full cash is in the caisse: the change is money held, still there.
        $this->assertSame(2500.0, (float) $caisse->fresh()->current_balance);
    }

    #[Test]
    public function the_donation_choice_keeps_the_old_split(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'surplus_mode' => 'donation'])
            ->assertSessionHasNoErrors();

        $this->assertSame(500.0, (float) Transaction::where('category', 'donation')->sum('amount'));
        $this->assertSame(0, PlayerChangeOwed::count());
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function several_subscriptions_keep_what_is_left_as_change_in_the_same_group(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $a = $this->changeDebt($player, 'A', 1000);
        $b = $this->changeDebt($player, 'B', 500);

        $this->payWithSurplus($admin, $player, [
            'payables' => [['player_subscription_id' => $a->id], ['player_subscription_id' => $b->id]],
            'amount' => 1800,
        ])->assertSessionHasNoErrors();

        $lines = Transaction::where('related_entity_id', $player->id)->orderBy('id')->get();
        $this->assertSame(['subscription', 'subscription', 'change_owed'], $lines->pluck('category')->all());
        $this->assertSame(300.0, (float) $lines->last()->amount);
        $this->assertCount(1, $lines->pluck('payment_group')->unique());
        $this->assertSame($lines->last()->payment_group, PlayerChangeOwed::sole()->payment_group);
    }

    #[Test]
    public function a_debt_payment_keeps_what_is_left_as_change(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Old', 2000, 2024);

        $this->payWithSurplus($admin, $player, ['category' => 'debt_payment', 'amount' => 2600])
            ->assertSessionHasNoErrors();

        $this->assertSame(600.0, (float) Transaction::where('category', 'change_owed')->sum('amount'));
        $this->assertSame(600.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function an_exact_payment_creates_no_change(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2000])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, PlayerChangeOwed::count());
        $this->assertSame(0, Transaction::where('category', 'change_owed')->count());
    }

    #[Test]
    public function an_unknown_surplus_mode_is_refused(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'surplus_mode' => 'gift'])
            ->assertSessionHasErrors('surplus_mode');

        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function the_donation_category_is_unchanged(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->payWithSurplus($admin, $player, ['category' => 'donation', 'amount' => 700])
            ->assertSessionHasNoErrors();

        $this->assertSame(700.0, (float) Transaction::where('category', 'donation')->sum('amount'));
        $this->assertSame(0, PlayerChangeOwed::count());
    }
}
