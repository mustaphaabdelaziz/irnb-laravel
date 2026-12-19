<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeCancelTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    private User $admin;

    private Player $player;

    private FinanceAccount $caisse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // 500 of change: 2500 paid on a 2000 debt.
        $this->admin = $this->changeAdmin();
        $this->player = $this->changePlayer();
        $this->caisse = $this->changeCaisse();
        $debt = $this->changeDebt($this->player, 'Season', 2000);
        $this->payWithSurplus($this->admin, $this->player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $this->caisse->id])
            ->assertSessionHasNoErrors();
    }

    private function changeLine(): Transaction
    {
        return Transaction::where('category', 'change_owed')->sole();
    }

    private function cancelOnPlayerPage(Transaction $transaction)
    {
        return $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$this->player, $transaction]), ['reason' => 'Mistake']);
    }

    private function giveBack(float $amount): Transaction
    {
        return app(PlayerChangeLedger::class)->giveBack($this->player, $amount, $this->caisse->id, null, $this->admin);
    }

    /** @return list<Transaction> */
    private function applyTo(PlayerSubscription $sub, float $amount): array
    {
        return app(PlayerChangeLedger::class)->apply($this->player, [$sub->id], $amount, $this->caisse->id, null, $this->admin);
    }

    #[Test]
    public function cancelling_unsettled_change_cancels_the_change_row(): void
    {
        $this->cancelOnPlayerPage($this->changeLine())->assertSessionHasNoErrors();

        $this->assertTrue((bool) $this->changeLine()->archived);
        $this->assertSame(PlayerChangeOwed::CANCELLED, PlayerChangeOwed::sole()->status);
        $this->assertSame(0.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2000.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function change_already_given_back_cannot_be_cancelled(): void
    {
        $this->giveBack(100);

        $this->cancelOnPlayerPage($this->changeLine())->assertSessionHasErrors('reason');

        $this->assertFalse((bool) $this->changeLine()->archived);
        $this->assertSame(PlayerChangeOwed::OPEN, PlayerChangeOwed::sole()->status);
    }

    #[Test]
    public function cancelling_a_give_back_reopens_the_change(): void
    {
        $expense = $this->giveBack(500);
        $this->assertSame(PlayerChangeOwed::SETTLED, PlayerChangeOwed::sole()->status);

        $this->cancelOnPlayerPage($expense)->assertSessionHasNoErrors();

        $this->assertSame(0, PlayerChangeSettlement::count());
        $this->assertSame(PlayerChangeOwed::OPEN, PlayerChangeOwed::sole()->status);
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2500.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function cancelling_a_payment_made_with_change_cancels_its_expense_too(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment, $expense] = $this->applyTo($next, 500);

        $this->cancelOnPlayerPage($payment)->assertSessionHasNoErrors();

        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertTrue((bool) $expense->fresh()->archived);
        $this->assertSame(0, PlayerChangeSettlement::count());
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(0.0, (float) $next->fresh()->amount_paid);
        $this->assertSame(800.0, (float) $this->player->fresh()->outstanding_debt);
        $this->assertSame(2500.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function cancelling_the_change_applied_expense_cancels_the_payment_too(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment, $expense] = $this->applyTo($next, 500);

        $this->actingAs($this->admin)->post(route('transactions.cancel', $expense), ['reason' => 'Mistake'])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function bulk_cancel_skips_settled_change_and_takes_pairs_together(): void
    {
        $this->giveBack(100);
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment, $expense] = $this->applyTo($next, 200);

        $this->actingAs($this->admin)->post(route('transactions.bulkCancel'), [
            'ids' => [$this->changeLine()->id, $payment->id],
            'reason' => 'Bulk',
        ]);

        $this->assertFalse((bool) $this->changeLine()->archived, 'settled change is refused');
        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertTrue((bool) $expense->fresh()->archived, 'the pair leaves together');
        $this->assertSame(400.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function a_payment_made_with_change_cannot_be_edited_on_the_player_page(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment] = $this->applyTo($next, 500);

        $this->actingAs($this->admin)->put(route('players.transactions.update', [$this->player, $payment]), ['amount' => 300])
            ->assertSessionHasErrors('amount');

        $this->assertFalse((bool) $payment->fresh()->archived);
    }

    #[Test]
    public function the_transactions_page_locks_change_lines(): void
    {
        $line = $this->changeLine();

        $this->actingAs($this->admin)->get(route('transactions.edit', $line))
            ->assertInertia(fn (Assert $page) => $page->where('moneyLock', 'change'));

        $this->actingAs($this->admin)->get(route('transactions.correct', $line))
            ->assertRedirect(route('transactions.show', $line))
            ->assertSessionHas('error', 'flash.transaction_locked_change');

        $this->assertArrayHasKey($line->id, Transaction::copyLockedIds([$line->id]));
    }
}
