<?php

namespace Tests\Feature;

use App\Exceptions\ClosedFiscalYearException;
use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Finance\PlayerPaymentRecorder;
use App\Services\Finance\RecalculatePlayerDebtService;
use App\Services\Finance\TransactionCanceller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCancellerTest extends TestCase
{
    use RefreshDatabase;

    private function makePlayer(): Player
    {
        return Player::create([
            'membership_id' => '9000000001',
            'firstname' => 'Ali',
            'lastname' => 'Test',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    private function makeSub(Player $player, float $owed = 2000): PlayerSubscription
    {
        $sub = PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'transaction_id' => null,
            'year' => (int) now()->year, 'status_at_time' => 'student',
            'is_mandatory' => true, 'amount_owed' => $owed, 'amount_paid' => 0,
        ]);
        app(RecalculatePlayerDebtService::class)->forPlayer($player->fresh());

        return $sub;
    }

    private function pay(PlayerSubscription $sub, float $amount): Transaction
    {
        $player = Player::find($sub->player_id);

        return app(PlayerPaymentRecorder::class)->subscription($sub->refresh(), $player, $amount, 'cash', null, null, null)[0];
    }

    private function canceller(): TransactionCanceller
    {
        return app(TransactionCanceller::class);
    }

    private function tx(float $amount = 100, string $date = '2026-03-01', array $extra = []): Transaction
    {
        return Transaction::create(array_merge([
            'amount' => $amount, 'transaction_date' => $date, 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid',
        ], $extra));
    }

    #[Test]
    public function cancel_archives_with_who_when_why_and_logs_without_the_reason(): void
    {
        $user = User::factory()->admin()->create();
        $tx = $this->tx();

        $this->canceller()->cancel($tx, $user, 'Duplicate entry');

        $tx->refresh();
        $this->assertTrue($tx->archived);
        $this->assertSame($user->id, $tx->cancelled_by);
        $this->assertSame('Duplicate entry', $tx->cancel_reason);
        $this->assertNotNull($tx->cancelled_at);
        $log = DB::table('activity_logs')->where('action', ActivityAction::TRANSACTION_CANCELLED)->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('Duplicate', (string) $log->properties);
    }

    #[Test]
    public function a_second_cancel_is_refused(): void
    {
        $tx = $this->tx();
        $this->canceller()->cancel($tx, null, 'once');

        $this->expectException(ValidationException::class);
        $this->canceller()->cancel(Transaction::find($tx->id), null, 'twice');
    }

    #[Test]
    public function a_closed_season_cannot_be_cancelled(): void
    {
        $tx = $this->tx(date: '2025-10-01');
        FiscalYear::where('year', $tx->fiscal_year)->update(['status' => 'closed']);

        $this->expectException(ClosedFiscalYearException::class);
        $this->canceller()->cancel($tx->fresh(), null, 'late');
    }

    #[Test]
    public function replace_records_a_linked_copy_that_keeps_the_receipt_file(): void
    {
        $user = User::factory()->admin()->create();
        $tx = $this->tx(100, '2026-03-01', ['payment_group' => 'g-1', 'receipt_filename' => 'receipts/a.pdf']);

        $copy = $this->canceller()->replace($tx, [
            'title' => 'Fixed', 'amount' => 150, 'transaction_date' => '2026-03-01',
            'transaction_type' => 'income', 'category' => 'donation',
            'finance_category_id' => $tx->finance_category_id,
        ], $user, 'Wrong amount');

        $this->assertTrue($tx->fresh()->archived);
        $this->assertSame($tx->id, $copy->replaces_transaction_id);
        $this->assertSame('g-1', $copy->payment_group);
        $this->assertSame('receipts/a.pdf', $copy->receipt_filename);
        $this->assertSame($user->id, $copy->recorded_by_user_id);
        $this->assertSame('150.00', $copy->amount);
    }

    #[Test]
    public function replace_player_payment_resplits_and_fixes_the_debt(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 1200);

        $created = $this->canceller()->replacePlayerPayment($payment, $player, ['amount' => 500], null, 'Typo');

        $this->assertTrue($payment->fresh()->archived);
        $this->assertSame('Typo', $payment->fresh()->cancel_reason);
        $this->assertSame($payment->id, $created[0]->fresh()->replaces_transaction_id);
        $this->assertSame(1500.0, (float) $player->fresh()->outstanding_debt);
        $this->assertSame(1, DB::table('activity_logs')->where('action', ActivityAction::PAYMENT_EDITED)->count());
        $this->assertSame(0, DB::table('activity_logs')->where('action', ActivityAction::TRANSACTION_CANCELLED)->count());
    }

    #[Test]
    public function replace_player_payment_keeps_the_payment_group_on_the_new_rows(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 1200);
        $payment->update(['payment_group' => 'grp-1']);

        $created = $this->canceller()->replacePlayerPayment($payment->fresh(), $player, ['amount' => 500], null, 'Typo');

        $this->assertNotEmpty($created);
        foreach ($created as $row) {
            $this->assertSame('grp-1', $row->fresh()->payment_group);
            $this->assertSame($payment->id, $row->fresh()->replaces_transaction_id);
        }
    }

    #[Test]
    public function cancelling_a_debt_payment_raises_the_player_debt_again(): void
    {
        $player = $this->makePlayer();
        $this->makeSub($player, 2000);
        $rows = app(PlayerPaymentRecorder::class)->debt($player->fresh(), 800, 'cash', null, null, null);
        app(RecalculatePlayerDebtService::class)->forPlayer($player->fresh());
        $this->assertSame(1200.0, (float) $player->fresh()->outstanding_debt);

        $this->canceller()->cancel($rows[0], null, 'Wrong player');

        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function cancelling_a_player_level_row_refreshes_the_player_debt(): void
    {
        $player = $this->makePlayer();
        $this->makeSub($player, 2000);
        $donation = app(PlayerPaymentRecorder::class)->playerLevel($player->fresh(), 'donation', 50, 'cash', null, null, null);
        // A stale figure: only a recompute for the player can bring it back.
        DB::table('players')->where('id', $player->id)->update(['outstanding_debt' => 999]);

        $this->canceller()->cancel($donation, null, 'Oops');

        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function cancel_many_refreshes_the_debt_of_each_player(): void
    {
        $player = $this->makePlayer();
        $this->makeSub($player, 2000);
        $donation = app(PlayerPaymentRecorder::class)->playerLevel($player->fresh(), 'donation', 50, 'cash', null, null, null);
        DB::table('players')->where('id', $player->id)->update(['outstanding_debt' => 999]);

        $this->canceller()->cancelMany([$donation->id], null, 'Oops');

        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function cancel_many_skips_closed_season_rows_and_stores_the_reason(): void
    {
        // Seasons are keyed by end year: 2026-10-01 is season 2027, 2025-10-01 season 2026.
        $open = $this->tx(date: '2026-10-01');
        $closed = $this->tx(date: '2025-10-01');
        FiscalYear::where('year', $closed->fiscal_year)->update(['status' => 'closed']);

        [$done, $skipped] = $this->canceller()->cancelMany([$open->id, $closed->id], null, 'Cleanup');

        $this->assertSame([1, 1], [$done, $skipped]);
        $this->assertSame('Cleanup', $open->fresh()->cancel_reason);
        $this->assertFalse($closed->fresh()->archived);
        $logged = DB::table('activity_logs')->where('action', ActivityAction::TRANSACTION_CANCELLED)->pluck('subject_id')->all();
        $this->assertSame([$open->id], array_map('intval', $logged));
    }

    #[Test]
    public function cancel_many_recomputes_the_subscription_and_the_player_debt(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $payment = $this->pay($sub, 1200);
        $this->assertSame(800.0, (float) $player->fresh()->outstanding_debt);

        [$done] = $this->canceller()->cancelMany([$payment->id], null, 'Bulk');

        $this->assertSame(1, $done);
        $this->assertSame(0.0, (float) $sub->fresh()->amount_paid);
        $this->assertSame(2000.0, (float) $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function an_eloquent_delete_is_forbidden(): void
    {
        $tx = $this->tx();

        $this->expectException(\App\Exceptions\TransactionDeletionForbidden::class);
        $tx->delete();
    }
}
