<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceCategory;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\Transaction;
use App\Services\Finance\RecalculatePlayerDebtService;
use App\Support\LegacyFinanceCategory;
use App\Support\TransactionTitle;
use App\Support\UiLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChangeOwedDataTest extends TestCase
{
    use RefreshDatabase;

    private function player(): Player
    {
        return Player::create(['membership_id' => '8600000001', 'firstname' => 'Data', 'lastname' => 'Change']);
    }

    private function changeLine(Player $player, float $amount): Transaction
    {
        return Transaction::create([
            'amount' => $amount, 'transaction_date' => now(), 'transaction_type' => 'income',
            'category' => Transaction::CHANGE_OWED, 'payment_method' => 'cash', 'status' => 'Paid',
            'related_entity_type' => 'Player', 'related_entity_id' => $player->id,
        ]);
    }

    private function row(Player $player, Transaction $line, float $amount): PlayerChangeOwed
    {
        return PlayerChangeOwed::create([
            'player_id' => $player->id, 'amount' => $amount, 'settled_amount' => 0,
            'source_transaction_id' => $line->id, 'status' => PlayerChangeOwed::OPEN,
        ]);
    }

    #[Test]
    public function the_tables_and_the_cached_column_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('player_change_owed', [
            'player_id', 'amount', 'settled_amount', 'source_transaction_id', 'payment_group', 'status',
        ]));
        $this->assertTrue(Schema::hasColumns('player_change_settlements', [
            'player_change_owed_id', 'kind', 'amount', 'transaction_id', 'applied_transaction_id', 'user_id',
        ]));
        $this->assertTrue(Schema::hasColumn('players', 'change_owed'));
    }

    #[Test]
    public function the_three_change_categories_are_inactive_system_categories(): void
    {
        foreach ([['income', 'change_owed', 'CHO'], ['expense', 'change_returned', 'CHR'], ['expense', 'change_applied', 'CHA']] as [$type, $slug, $code]) {
            $category = LegacyFinanceCategory::resolve($type, $slug);
            $this->assertSame($code, $category->code, $slug);
            $this->assertFalse((bool) $category->is_active, $slug);
            $this->assertTrue((bool) $category->is_system, $slug);
        }
    }

    #[Test]
    public function the_category_migration_is_idempotent_and_restores_a_lost_category(): void
    {
        $migration = require database_path('migrations/2026_12_18_500002_ensure_change_finance_categories.php');

        $migration->up();
        $this->assertSame(1, FinanceCategory::where('code', 'CHO')->count());

        DB::table('finance_categories')->where('code', 'CHR')->delete();
        $migration->up();
        $this->assertSame(1, DB::table('finance_categories')->where('code', 'CHR')->count());
    }

    #[Test]
    public function a_change_line_is_filed_under_its_category_and_labelled(): void
    {
        $line = $this->changeLine($this->player(), 500);

        $this->assertSame('CHO', $line->fresh()->financeCategory->code);
        $bare = new Transaction(['category' => 'change_owed', 'transaction_type' => 'income']);
        $this->assertSame(UiLang::get('change_owed'), TransactionTitle::categoryLabel($bare));
    }

    #[Test]
    public function remaining_settled_and_the_open_total(): void
    {
        $player = $this->player();
        $row = $this->row($player, $this->changeLine($player, 500), 500);
        $this->assertSame(500.0, $row->remaining());

        PlayerChangeSettlement::create(['player_change_owed_id' => $row->id, 'kind' => PlayerChangeSettlement::CASH_BACK, 'amount' => 200]);
        $row->refreshSettled();
        $this->assertSame(300.0, $row->remaining());
        $this->assertSame(PlayerChangeOwed::OPEN, $row->status);
        $this->assertSame(300.0, PlayerChangeOwed::openTotalFor($player->id));

        PlayerChangeSettlement::create(['player_change_owed_id' => $row->id, 'kind' => PlayerChangeSettlement::CASH_BACK, 'amount' => 300]);
        $row->refreshSettled();
        $this->assertSame(PlayerChangeOwed::SETTLED, $row->status);
        $this->assertSame(0.0, PlayerChangeOwed::openTotalFor($player->id));
    }

    #[Test]
    public function the_player_cache_follows_the_open_change(): void
    {
        $player = $this->player();
        $row = $this->row($player, $this->changeLine($player, 500), 500);

        app(RecalculatePlayerDebtService::class)->forPlayer($player);
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);

        $row->update(['status' => PlayerChangeOwed::CANCELLED]);
        app(RecalculatePlayerDebtService::class)->forPlayer($player);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function excluding_change_keeps_every_other_row(): void
    {
        $player = $this->player();
        $this->changeLine($player, 500);
        Transaction::create([
            'amount' => 100, 'transaction_date' => now(), 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ]);

        $this->assertSame(100.0, (float) Transaction::countsInResults()->sum('amount'));
        $this->assertSame(100.0, (float) Transaction::excludingChange(DB::table('transactions'))->sum('amount'));
        $this->assertSame(600.0, (float) Transaction::sum('amount'));
    }
}
