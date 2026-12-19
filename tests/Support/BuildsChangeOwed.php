<?php

namespace Tests\Support;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** A player with manual debts, a caisse, and the player-page payment post (P5 change owed). */
trait BuildsChangeOwed
{
    private int $changeSeq = 0;

    protected function changeAdmin(): User
    {
        return User::factory()->admin()->create(['email_verified_at' => now(), 'preferred_lng' => 'en']);
    }

    protected function changePlayer(): Player
    {
        $this->changeSeq++;

        return Player::create([
            'membership_id' => '87'.str_pad((string) $this->changeSeq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'Change',
            'lastname' => 'Player'.$this->changeSeq,
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    protected function changeDebt(Player $player, string $label, float $owed, ?int $year = null): PlayerSubscription
    {
        return PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'transaction_id' => null,
            'label' => $label, 'year' => $year ?? (int) now()->year, 'status_at_time' => 'student',
            'is_mandatory' => true, 'amount_owed' => $owed, 'amount_paid' => 0,
        ]);
    }

    protected function changeCaisse(string $name = 'Change caisse'): FinanceAccount
    {
        return FinanceAccount::create([
            'name' => $name, 'type' => 'cash', 'is_active' => true, 'currency' => 'DZD', 'opening_balance' => 0,
        ]);
    }

    /** The payment form's post; $data wins over the defaults (category subscription, cash). */
    protected function payWithSurplus(User $user, Player $player, array $data): TestResponse
    {
        return $this->actingAs($user)->post(route('players.transactions.store', $player), $data + [
            'category' => 'subscription',
            'payment_method' => 'cash',
        ]);
    }
}
