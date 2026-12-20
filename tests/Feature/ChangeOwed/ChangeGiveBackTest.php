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

class ChangeGiveBackTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    /** A player who paid $paid on a $owed debt into a fresh caisse. @return array{0: User, 1: Player, 2: FinanceAccount} */
    private function owedPlayer(float $paid = 2500, float $owed = 2000): array
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        $debt = $this->changeDebt($player, 'Season', $owed);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => $paid, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();

        return [$admin, $player->fresh(), $caisse];
    }

    private function giveBack(User $user, Player $player, array $data)
    {
        return $this->actingAs($user)->post(route('players.change.give-back', $player), $data);
    }

    private function actor(array $permissions): User
    {
        return User::factory()->create([
            'privileges' => ['user'],
            'is_active' => true,
            'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => $permissions])->id,
        ]);
    }

    #[Test]
    public function give_back_books_a_change_returned_expense_and_settles_the_change(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($admin, $player, ['amount' => 300, 'finance_account_id' => $caisse->id])
            ->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'flash.change_given_back');

        $expense = Transaction::where('category', 'change_returned')->sole();
        $this->assertSame('expense', $expense->transaction_type);
        $this->assertSame(300.0, (float) $expense->amount);
        $this->assertEquals($caisse->id, $expense->finance_account_id);
        $this->assertEquals($player->id, $expense->related_entity_id);
        $this->assertSame('CHR', $expense->financeCategory->code);

        $row = PlayerChangeOwed::sole();
        $this->assertSame(300.0, (float) $row->settled_amount);
        $this->assertSame(PlayerChangeOwed::OPEN, $row->status);
        $settlement = PlayerChangeSettlement::sole();
        $this->assertSame(PlayerChangeSettlement::CASH_BACK, $settlement->kind);
        $this->assertEquals($expense->id, $settlement->transaction_id);
        $this->assertEquals($admin->id, $settlement->user_id);

        $this->assertSame(200.0, (float) $player->fresh()->change_owed);
        $this->assertSame(2200.0, (float) $caisse->fresh()->current_balance);
    }

    #[Test]
    public function giving_back_all_of_it_settles_the_line(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($admin, $player, ['amount' => 500, 'finance_account_id' => $caisse->id])->assertSessionHasNoErrors();

        $this->assertSame(PlayerChangeOwed::SETTLED, PlayerChangeOwed::sole()->status);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function the_oldest_change_is_settled_first(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $caisse = $this->changeCaisse();
        foreach (['A', 'B'] as $label) {
            $debt = $this->changeDebt($player, $label, 1000);
            $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 1100, 'finance_account_id' => $caisse->id])
                ->assertSessionHasNoErrors();
        }

        $this->giveBack($admin, $player, ['amount' => 150, 'finance_account_id' => $caisse->id])->assertSessionHasNoErrors();

        $rows = PlayerChangeOwed::orderBy('id')->get();
        $this->assertSame([100.0, 50.0], $rows->map(fn ($r) => (float) $r->settled_amount)->all());
        $this->assertSame([PlayerChangeOwed::SETTLED, PlayerChangeOwed::OPEN], $rows->pluck('status')->all());
        $this->assertSame(2, PlayerChangeSettlement::count());
    }

    #[Test]
    public function more_than_the_change_is_refused(): void
    {
        [$admin, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($admin, $player, ['amount' => 600, 'finance_account_id' => $caisse->id])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, Transaction::where('category', 'change_returned')->count());
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function a_player_with_no_change_is_refused(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->giveBack($admin, $player, ['amount' => 10])->assertSessionHasErrors('amount');
    }

    #[Test]
    public function finance_add_is_required(): void
    {
        [, $player, $caisse] = $this->owedPlayer();

        $this->giveBack($this->actor(['players' => ['view'], 'transactions' => ['view', 'add']]), $player, ['amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertForbidden();

        $this->giveBack($this->actor(['players' => ['view'], 'finance' => ['view', 'add']]), $player, ['amount' => 100, 'finance_account_id' => $caisse->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(400.0, (float) $player->fresh()->change_owed);
    }
}
