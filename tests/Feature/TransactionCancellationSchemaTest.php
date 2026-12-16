<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCancellationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function tx(array $extra = []): Transaction
    {
        return Transaction::create(array_merge([
            'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ], $extra));
    }

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_16_100001_add_cancellation_to_transactions.php');
        (fn () => $this->backfill())->call($migration);
    }

    #[Test]
    public function the_cancellation_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('transactions', ['cancelled_at', 'cancelled_by', 'cancel_reason']));
    }

    #[Test]
    public function backfill_takes_who_and_when_from_the_cancel_log(): void
    {
        $user = User::factory()->admin()->create();
        $tx = $this->tx();
        $tx->update(['archived' => true]);
        ActivityRecorder::record($user, ActivityAction::TRANSACTION_CANCELLED, $tx, ['amount' => 100.0]);

        $this->runBackfill();

        $row = DB::table('transactions')->find($tx->id);
        $this->assertSame($user->id, (int) $row->cancelled_by);
        $this->assertNotNull($row->cancelled_at);
        $this->assertSame('—', $row->cancel_reason);
    }

    #[Test]
    public function backfill_falls_back_to_the_replacement_then_the_row_clock(): void
    {
        $recorder = User::factory()->admin()->create();
        $replaced = $this->tx();
        $replaced->update(['archived' => true]);
        $this->tx(['replaces_transaction_id' => $replaced->id, 'recorded_by_user_id' => $recorder->id]);
        $silent = $this->tx();
        $silent->update(['archived' => true]);

        $this->runBackfill();

        $this->assertSame($recorder->id, (int) DB::table('transactions')->find($replaced->id)->cancelled_by);
        $silentRow = DB::table('transactions')->find($silent->id);
        $this->assertNull($silentRow->cancelled_by);
        $this->assertNotNull($silentRow->cancelled_at);
    }

    #[Test]
    public function live_rows_are_not_backfilled(): void
    {
        $live = $this->tx();

        $this->runBackfill();

        $this->assertNull(DB::table('transactions')->find($live->id)->cancelled_at);
    }

    #[Test]
    public function a_player_payment_is_recognised(): void
    {
        $this->assertTrue($this->tx(['related_entity_type' => 'Player', 'related_entity_id' => 1, 'category' => 'subscription'])->is_player_payment);
        $this->assertFalse($this->tx(['related_entity_type' => 'Player', 'related_entity_id' => 1, 'category' => 'equipment'])->is_player_payment);
        $this->assertFalse($this->tx(['category' => 'donation'])->is_player_payment);
    }
}
