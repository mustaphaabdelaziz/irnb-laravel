<?php

namespace Tests\Feature\Players;

use App\Services\Finance\PlayerChangeLedger;
use App\Support\PlayerTab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

/** Spec 2026-12-20 §4: a money action on the player page brings the user back to the money tab. */
class PlayerTabRedirectTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    #[Test]
    public function the_overview_url_carries_no_tab_and_the_others_do(): void
    {
        $this->assertSame(route('players.show', 7), PlayerTab::url(7));
        $this->assertSame(route('players.show', ['player' => 7, 'tab' => 'money']), PlayerTab::url(7, PlayerTab::MONEY));
        $this->assertSame(['overview', 'money', 'attendance', 'documents', 'studies', 'equipment', 'profile'], PlayerTab::ALL);
    }

    #[Test]
    public function a_payment_returns_to_the_money_tab(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);

        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])
            ->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY));
    }

    #[Test]
    public function giving_change_back_returns_to_the_money_tab(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $caisse->id])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('players.change.give-back', $player), ['amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY));
        $this->assertSame(400.0, (float) app(PlayerChangeLedger::class)->summary($player)['total']);
    }
}
