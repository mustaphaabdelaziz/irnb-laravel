<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NoDeleteWithTransactionsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makePlayer(): Player
    {
        return Player::create([
            'membership_id' => '90000001'.str_pad((string) ++$this->seq, 2, '0', STR_PAD_LEFT),
            'firstname' => 'Ali',
            'lastname' => 'Test',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    private function cancelledTx(array $extra = []): Transaction
    {
        $tx = Transaction::create([
            'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ] + $extra);
        $tx->update(['archived' => true]);

        return $tx;
    }

    #[Test]
    public function a_season_holding_only_cancelled_rows_is_not_deleted(): void
    {
        $tx = $this->cancelledTx();
        $year = FiscalYear::where('year', $tx->fiscal_year)->firstOrFail();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('finance.years.destroy', $year))
            ->assertSessionHas('error');

        $this->assertNotNull($year->fresh());
        $this->assertNotNull($tx->fresh());
    }

    #[Test]
    public function a_player_with_a_cancelled_payment_is_not_permanently_deleted(): void
    {
        $player = $this->makePlayer();
        $this->cancelledTx(['related_entity_type' => 'Player', 'related_entity_id' => $player->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($player->id));
    }

    #[Test]
    public function bulk_permanent_delete_is_all_or_nothing(): void
    {
        $clean = $this->makePlayer();
        $paid = $this->makePlayer();
        $this->cancelledTx(['related_entity_type' => 'Player', 'related_entity_id' => $paid->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('players.bulkForceDelete'), ['ids' => [$clean->id, $paid->id]])
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($clean->id));
    }

    #[Test]
    public function a_player_without_transactions_is_still_deleted(): void
    {
        $player = $this->makePlayer();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('success');

        $this->assertNull(Player::find($player->id));
    }
}
