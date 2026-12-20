<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PlayerTab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeApplyTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    /** 500 of change (2500 paid on 2000) in a fresh caisse. @return array{0: User, 1: Player, 2: FinanceAccount} */
    private function owedPlayer(): array
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();

        return [$admin, $player->fresh(), $caisse];
    }

    private function apply(User $user, Player $player, array $data)
    {
        return $this->actingAs($user)->post(route('players.change.apply', $player), $data);
    }

    #[Test]
    public function the_change_pays_the_ticked_line_with_no_new_cash(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $next = $this->changeDebt($player, 'Next season', 800);

        $this->apply($admin, $player, ['player_subscription_ids' => [$next->id], 'amount' => 500, 'finance_account_id' => $caisse->id])
            ->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'flash.change_applied');

        $payment = Transaction::where('player_subscription_id', $next->id)->sole();
        $this->assertSame('income', $payment->transaction_type);
        $this->assertSame('subscription', $payment->category);
        $this->assertSame(Transaction::CHANGE_METHOD, $payment->payment_method);
        $this->assertSame(500.0, (float) $payment->amount);

        $expense = Transaction::where('category', 'change_applied')->sole();
        $this->assertSame('expense', $expense->transaction_type);
        $this->assertSame(500.0, (float) $expense->amount);
        $this->assertEquals($caisse->id, $expense->finance_account_id);
        $this->assertEquals($caisse->id, $payment->finance_account_id);
        $this->assertNotNull($payment->payment_group);
        $this->assertSame($payment->payment_group, $expense->payment_group);

        $settlement = PlayerChangeSettlement::sole();
        $this->assertSame(PlayerChangeSettlement::APPLIED, $settlement->kind);
        $this->assertEquals($expense->id, $settlement->transaction_id);
        $this->assertEquals($payment->id, $settlement->applied_transaction_id);
        $this->assertSame(PlayerChangeOwed::SETTLED, PlayerChangeOwed::sole()->status);

        $this->assertSame(500.0, (float) $next->fresh()->amount_paid);
        $this->assertSame(300.0, (float) $player->fresh()->outstanding_debt);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
        // Net cash zero: the caisse still holds what was paid at first.
        $this->assertSame(2500.0, (float) $caisse->fresh()->current_balance);
        // The receipt of the payment lists the payment, not the expense.
        $this->assertSame([$payment->id], $payment->receiptLines()->pluck('id')->all());
    }

    #[Test]
    public function the_change_pays_lines_in_the_order_ticked(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $a = $this->changeDebt($player, 'A', 300);
        $b = $this->changeDebt($player, 'B', 300);

        $this->apply($admin, $player, ['player_subscription_ids' => [$b->id, $a->id], 'amount' => 400, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(300.0, (float) $b->fresh()->amount_paid);
        $this->assertSame(100.0, (float) $a->fresh()->amount_paid);
        $this->assertSame(100.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function more_than_the_ticked_lines_owe_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $small = $this->changeDebt($player, 'Small', 300);

        $this->apply($admin, $player, ['player_subscription_ids' => [$small->id], 'amount' => 500, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, Transaction::where('category', 'change_applied')->count());
    }

    #[Test]
    public function more_than_the_change_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $big = $this->changeDebt($player, 'Big', 800);

        $this->apply($admin, $player, ['player_subscription_ids' => [$big->id], 'amount' => 600, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0.0, (float) $big->fresh()->amount_paid);
    }

    #[Test]
    public function another_players_line_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();
        $other = $this->changeDebt($this->changePlayer(), 'Not his', 800);

        $this->apply($admin, $player, ['player_subscription_ids' => [$other->id], 'amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('player_subscription_ids');

        $this->assertSame(0.0, (float) $other->fresh()->amount_paid);
    }

    #[Test]
    public function finance_add_is_required(): void
    {
        [, $player, $caisse] = $this->owedPlayer();
        $next = $this->changeDebt($player, 'Next', 800);
        $clerk = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view'], 'transactions' => ['view', 'add']]])->id,
        ]);

        $this->apply($clerk, $player, ['player_subscription_ids' => [$next->id], 'amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertForbidden();
    }
}
