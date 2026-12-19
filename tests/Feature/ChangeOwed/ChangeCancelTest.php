<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\FiscalYear;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\PlayerChangeSettlement;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use App\Services\Finance\TransactionCanceller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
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

    private function sourcePayment(): Transaction
    {
        return Transaction::where('category', 'subscription')->where('archived', false)->sole();
    }

    #[Test]
    public function release_refuses_change_that_got_settled_after_the_check(): void
    {
        $line = $this->changeLine();
        // The give-back lands between the refusal check and the release.
        $this->giveBack(100);

        try {
            app(PlayerChangeLedger::class)->release($line);
            $this->fail('A settled change row must not be cancelled.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $this->assertSame(PlayerChangeOwed::OPEN, PlayerChangeOwed::sole()->status);
    }

    #[Test]
    public function cancel_many_counts_change_refusals_apart_from_closed_years(): void
    {
        $this->giveBack(100);

        $result = app(TransactionCanceller::class)->cancelMany([$this->changeLine()->id], $this->admin, 'Bulk');

        $this->assertSame([0, 0, 1], $result);
    }

    #[Test]
    public function bulk_flash_names_the_change_refusal(): void
    {
        $this->giveBack(100);

        $this->actingAs($this->admin)->post(route('transactions.bulkCancel'), ['ids' => [$this->changeLine()->id], 'reason' => 'Bulk'])
            ->assertSessionHas('error', ['key' => 'flash.transactions_archived_some_change_refused', 'params' => ['count' => 0, 'skipped' => 0, 'refused' => 1]]);
    }

    #[Test]
    public function bulk_flash_names_both_reasons_together(): void
    {
        $this->giveBack(100);
        $old = Transaction::create([
            'amount' => 50, 'transaction_date' => now()->subYears(2)->format('Y-m-d'), 'transaction_type' => 'income',
            'category' => 'donation', 'payment_method' => 'cash', 'status' => 'Paid', 'finance_account_id' => $this->caisse->id,
        ]);
        FiscalYear::where('year', $old->fiscal_year)->update(['status' => 'closed']);

        $this->actingAs($this->admin)->post(route('transactions.bulkCancel'), ['ids' => [$this->changeLine()->id, $old->id], 'reason' => 'Bulk'])
            ->assertSessionHas('error', ['key' => 'flash.transactions_archived_some_skipped_and_refused', 'params' => ['count' => 0, 'skipped' => 1, 'refused' => 1]]);
    }

    #[Test]
    public function cancelling_the_source_payment_cancels_its_unsettled_change(): void
    {
        $this->cancelOnPlayerPage($this->sourcePayment())->assertSessionHasNoErrors();

        $this->assertSame(0, Transaction::where('archived', false)->count());
        $this->assertSame(PlayerChangeOwed::CANCELLED, PlayerChangeOwed::sole()->status);
        $this->assertSame(0.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(0.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function the_source_payment_of_settled_change_cannot_be_cancelled(): void
    {
        $this->giveBack(100);
        $payment = $this->sourcePayment();

        $this->cancelOnPlayerPage($payment)->assertSessionHasErrors(['reason' => __('validation.change_source_settled')]);

        $this->assertFalse((bool) $payment->fresh()->archived);
        $this->assertFalse((bool) $this->changeLine()->archived);
        $this->assertSame(PlayerChangeOwed::OPEN, PlayerChangeOwed::sole()->status);
    }

    #[Test]
    public function bulk_cancel_of_a_source_payment_follows_its_change(): void
    {
        $payment = $this->sourcePayment();

        $this->actingAs($this->admin)->post(route('transactions.bulkCancel'), ['ids' => [$payment->id], 'reason' => 'Bulk'])
            ->assertSessionHas('success');

        $this->assertTrue((bool) $payment->fresh()->archived);
        $this->assertTrue((bool) $this->changeLine()->archived);
        $this->assertSame(PlayerChangeOwed::CANCELLED, PlayerChangeOwed::sole()->status);
        $this->assertSame(0.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function bulk_cancel_refuses_the_source_payment_of_settled_change(): void
    {
        $this->giveBack(100);
        $payment = $this->sourcePayment();

        $this->actingAs($this->admin)->post(route('transactions.bulkCancel'), ['ids' => [$payment->id], 'reason' => 'Bulk'])
            ->assertSessionHas('error', ['key' => 'flash.transactions_archived_some_change_refused', 'params' => ['count' => 0, 'skipped' => 0, 'refused' => 1]]);

        $this->assertFalse((bool) $payment->fresh()->archived);
        $this->assertFalse((bool) $this->changeLine()->archived);
    }

    #[Test]
    public function correcting_the_source_payment_keeps_the_surplus_as_change(): void
    {
        $this->actingAs($this->admin)->put(route('players.transactions.update', [$this->player, $this->sourcePayment()]), ['amount' => 2500])
            ->assertSessionHasNoErrors();

        $live = Transaction::where('archived', false)->get();
        $this->assertSame(0, $live->where('category', 'donation')->count());
        $change = $live->where('category', Transaction::CHANGE_OWED);
        $this->assertCount(1, $change);
        $this->assertSame(500.0, (float) $change->first()->amount);
        $this->assertSame(2000.0, (float) $live->firstWhere('category', 'subscription')->amount);
        $this->assertSame(1, PlayerChangeOwed::where('status', PlayerChangeOwed::OPEN)->count());
        $open = PlayerChangeOwed::where('status', PlayerChangeOwed::OPEN)->sole();
        $this->assertSame($change->first()->id, (int) $open->source_transaction_id);
        $this->assertSame($change->first()->payment_group, $open->payment_group);
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2500.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function correcting_the_source_payment_of_settled_change_is_refused(): void
    {
        $this->giveBack(100);
        $payment = $this->sourcePayment();

        $this->actingAs($this->admin)->put(route('players.transactions.update', [$this->player, $payment]), ['amount' => 2200])
            ->assertSessionHasErrors(['amount' => __('validation.change_source_settled')]);

        $this->assertFalse((bool) $payment->fresh()->archived);
        $this->assertFalse((bool) $this->changeLine()->archived);
        $this->assertSame(1, Transaction::where('category', 'subscription')->count());
    }

    #[Test]
    public function a_change_line_keeps_its_date_on_the_transactions_page(): void
    {
        $line = $this->changeLine();
        $date = $line->transaction_date->format('Y-m-d');

        $this->actingAs($this->admin)->put(route('transactions.update', $line), [
            'title' => 'Change', 'amount' => $line->amount, 'transaction_type' => $line->transaction_type,
            'finance_category_id' => $line->finance_category_id, 'finance_account_id' => $line->finance_account_id,
            'transaction_date' => now()->subYear()->format('Y-m-d'), 'payment_method' => $line->payment_method,
            'description' => 'Note only', 'related_entity_type' => 'Player', 'related_entity_id' => $this->player->id,
        ])->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame([$date, 'Note only'], [$line->transaction_date->format('Y-m-d'), $line->description]);
    }

    #[Test]
    public function the_player_page_marks_a_payment_made_with_change_as_locked(): void
    {
        $next = $this->changeDebt($this->player, 'Next', 800);
        [$payment] = $this->applyTo($next, 500);

        $this->actingAs($this->admin)->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page->where(
                'transactions',
                fn ($rows) => (bool) collect($rows)->firstWhere('id', $payment->id)['copy_locked'],
            ));
    }
}
