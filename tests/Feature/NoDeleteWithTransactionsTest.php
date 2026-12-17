<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\PlayerEmergencyContact;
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
        $tx = Transaction::create(array_merge([
            'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ], $extra));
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
    public function the_finance_settings_page_refuses_to_offer_delete_for_a_season_holding_only_cancelled_rows(): void
    {
        $tx = $this->cancelledTx();
        FiscalYear::where('year', $tx->fiscal_year)->firstOrFail();

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get(route('finance.settings'))
            ->assertOk();

        $year = collect($response->inertiaProps('years'))->firstWhere('year', $tx->fiscal_year);
        $this->assertNotNull($year);
        $this->assertFalse($year['can_delete']);
    }

    #[Test]
    public function the_finance_settings_page_offers_delete_for_an_empty_open_season(): void
    {
        FiscalYear::query()->delete();
        FiscalYear::create(['year' => 2030, 'status' => 'open', 'opening_balance' => 0]);

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get(route('finance.settings'))
            ->assertOk();

        $year = collect($response->inertiaProps('years'))->firstWhere('year', 2030);
        $this->assertNotNull($year);
        $this->assertTrue($year['can_delete']);
    }

    #[Test]
    public function a_player_with_a_cancelled_payment_is_not_permanently_deleted(): void
    {
        $player = $this->makePlayer();
        $tx = $this->cancelledTx(['related_entity_type' => 'Player', 'related_entity_id' => $player->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($player->id));
        $this->assertNotNull(Transaction::find($tx->id));
        $this->assertTrue(Transaction::find($tx->id)->archived);
    }

    #[Test]
    public function a_row_linked_by_the_full_player_class_name_also_blocks_the_delete(): void
    {
        $player = $this->makePlayer();
        $tx = $this->cancelledTx(['related_entity_type' => Player::class, 'related_entity_id' => $player->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($player->id));
        $this->assertNotNull(Transaction::find($tx->id));
    }

    #[Test]
    public function bulk_permanent_delete_is_all_or_nothing(): void
    {
        $clean = $this->makePlayer();
        $paid = $this->makePlayer();
        $tx = $this->cancelledTx(['related_entity_type' => 'Player', 'related_entity_id' => $paid->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('players.bulkForceDelete'), ['ids' => [$clean->id, $paid->id]])
            ->assertSessionHas('error', 'flash.player_has_transactions');

        $this->assertNotNull(Player::find($clean->id));
        $this->assertNotNull(Transaction::find($tx->id));
        $this->assertTrue(Transaction::find($tx->id)->archived);
    }

    #[Test]
    public function a_player_without_transactions_is_still_deleted(): void
    {
        $player = $this->makePlayer();
        $contact = PlayerEmergencyContact::create(['player_id' => $player->id, 'name' => 'Karim Test', 'relationship' => 'father']);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('players.forceDelete', $player))
            ->assertSessionHas('success');

        $this->assertNull(Player::find($player->id));
        $this->assertNull(PlayerEmergencyContact::find($contact->id));
    }
}
