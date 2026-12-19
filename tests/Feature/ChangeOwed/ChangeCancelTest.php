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

    private function correctOnPlayerPage(Transaction $transaction, float $amount, ?Player $player = null)
    {
        return $this->actingAs($this->admin)->put(route('players.transactions.update', [$player ?? $this->player, $transaction]), ['amount' => $amount]);
    }

    /** The one live change line. */
    private function liveChange(): Transaction
    {
        return Transaction::where('category', Transaction::CHANGE_OWED)->where('archived', false)->sole();
    }

    #[Test]
    public function correcting_at_the_same_amount_keeps_exactly_the_change(): void
    {
        $oldChange = $this->changeLine();

        $this->correctOnPlayerPage($this->sourcePayment(), 2000)->assertSessionHasNoErrors();

        $change = $this->liveChange();
        $this->assertSame(500.0, (float) $change->amount);
        $this->assertSame($oldChange->id, (int) $change->replaces_transaction_id);
        $open = PlayerChangeOwed::where('status', '!=', PlayerChangeOwed::CANCELLED)->sole();
        $this->assertSame($change->id, (int) $open->source_transaction_id);
        $this->assertSame($change->payment_group, $open->payment_group);
        $this->assertSame($oldChange->payment_group, $change->payment_group);
        $this->assertSame(2000.0, (float) $this->sourcePayment()->amount);
        $this->assertSame(0, Transaction::where('category', 'donation')->count());
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2500.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function correcting_down_keeps_the_change_and_lowers_the_payment(): void
    {
        $this->correctOnPlayerPage($this->sourcePayment(), 1800)->assertSessionHasNoErrors();

        $this->assertSame(1800.0, (float) $this->sourcePayment()->amount);
        $this->assertSame(500.0, (float) $this->liveChange()->amount);
        $this->assertSame(500.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(200.0, (float) $this->player->fresh()->outstanding_debt);
        $this->assertSame(2300.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function correcting_above_what_is_due_adds_to_the_same_change_line(): void
    {
        $this->correctOnPlayerPage($this->sourcePayment(), 2200)->assertSessionHasNoErrors();

        $this->assertSame(2000.0, (float) $this->sourcePayment()->amount);
        $this->assertSame(700.0, (float) $this->liveChange()->amount);
        $this->assertSame(1, PlayerChangeOwed::where('status', '!=', PlayerChangeOwed::CANCELLED)->count());
        $this->assertSame(700.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2700.0, (float) $this->caisse->fresh()->current_balance);
    }

    /**
     * Another player pays 2500 for two 1000 debts: lines A and B, change C (500), one group.
     *
     * @return array{0: Player, 1: Transaction, 2: Transaction, 3: Transaction}
     */
    private function multiPayment(): array
    {
        $player = $this->changePlayer();
        $a = $this->changeDebt($player, 'A', 1000);
        $b = $this->changeDebt($player, 'B', 1000);
        $this->payWithSurplus($this->admin, $player, [
            'payables' => [['player_subscription_id' => $a->id], ['player_subscription_id' => $b->id]],
            'amount' => 2500, 'finance_account_id' => $this->caisse->id,
        ])->assertSessionHasNoErrors();

        $lines = Transaction::where('related_entity_id', $player->id)->where('archived', false)->get();
        $this->assertCount(1, $lines->pluck('payment_group')->unique());

        return [
            $player,
            $lines->firstWhere('player_subscription_id', $a->id),
            $lines->firstWhere('player_subscription_id', $b->id),
            $lines->firstWhere('category', Transaction::CHANGE_OWED),
        ];
    }

    private function changeRowOf(Transaction $line): PlayerChangeOwed
    {
        return PlayerChangeOwed::where('source_transaction_id', $line->id)->sole();
    }

    #[Test]
    public function a_groups_change_goes_only_with_its_last_live_payment(): void
    {
        [$player, $a, $b, $c] = $this->multiPayment();

        $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$player, $a]), ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $c->fresh()->archived);
        $this->assertSame(PlayerChangeOwed::OPEN, $this->changeRowOf($c)->status);
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);

        $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$player, $b]), ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $c->fresh()->archived);
        $this->assertSame(PlayerChangeOwed::CANCELLED, $this->changeRowOf($c)->status);
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function settled_group_change_refuses_only_the_last_payment(): void
    {
        [$player, $a, $b, $c] = $this->multiPayment();
        app(PlayerChangeLedger::class)->giveBack($player, 100, $this->caisse->id, null, $this->admin);

        $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$player, $a]), ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$player, $b]), ['reason' => 'Mistake'])
            ->assertSessionHasErrors(['reason' => __('validation.change_source_settled')]);

        $this->assertFalse((bool) $b->fresh()->archived);
        $this->assertFalse((bool) $c->fresh()->archived);
    }

    #[Test]
    public function bulk_cancel_of_a_whole_group_takes_its_change(): void
    {
        [, $a, $b, $c] = $this->multiPayment();

        $this->assertSame([3, 0, 0], app(TransactionCanceller::class)->cancelMany([$a->id, $b->id], $this->admin, 'Bulk'));

        $this->assertTrue((bool) $c->fresh()->archived);
        $this->assertSame(PlayerChangeOwed::CANCELLED, $this->changeRowOf($c)->status);
    }

    #[Test]
    public function bulk_cancel_of_part_of_a_group_keeps_its_change(): void
    {
        [, $a, , $c] = $this->multiPayment();

        $this->assertSame([1, 0, 0], app(TransactionCanceller::class)->cancelMany([$a->id], $this->admin, 'Bulk'));

        $this->assertFalse((bool) $c->fresh()->archived);
    }

    #[Test]
    public function bulk_cancel_of_a_whole_group_with_settled_change_is_refused(): void
    {
        [$player, $a, $b, $c] = $this->multiPayment();
        app(PlayerChangeLedger::class)->giveBack($player, 100, $this->caisse->id, null, $this->admin);

        $this->assertSame([0, 0, 2], app(TransactionCanceller::class)->cancelMany([$a->id, $b->id], $this->admin, 'Bulk'));

        $this->assertFalse((bool) $a->fresh()->archived);
        $this->assertFalse((bool) $c->fresh()->archived);
    }

    #[Test]
    public function correcting_one_line_of_a_group_leaves_its_change_alone(): void
    {
        [$player, $a, , $c] = $this->multiPayment();

        $this->correctOnPlayerPage($a, 900, $player)->assertSessionHasNoErrors();

        $this->assertFalse((bool) $c->fresh()->archived);
        $this->assertSame(1, Transaction::where('related_entity_id', $player->id)->where('category', Transaction::CHANGE_OWED)->count());
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function rows_say_when_cancelling_takes_the_change_along(): void
    {
        [$player, $a] = $this->multiPayment();
        $source = $this->sourcePaymentOf($this->player);

        $this->actingAs($this->admin)->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page->where('transactions', fn ($rows) => collect($rows)->firstWhere('id', $source->id)['cancels_change'] === true
                && collect($rows)->firstWhere('category', Transaction::CHANGE_OWED)['cancels_change'] === false));
        $this->actingAs($this->admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page->where('transactions', fn ($rows) => collect($rows)->firstWhere('id', $a->id)['cancels_change'] === false));
        $this->actingAs($this->admin)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('transactions.data', fn ($rows) => collect($rows)->firstWhere('id', $source->id)['cancels_change'] === true));
        $this->actingAs($this->admin)->get(route('transactions.show', $source))
            ->assertInertia(fn (Assert $page) => $page->where('transaction.cancels_change', true));
    }

    #[Test]
    public function rows_say_when_cancelling_the_change_line_itself_takes_the_cash_out(): void
    {
        $change = $this->changeLine();
        $source = $this->sourcePaymentOf($this->player);

        $this->actingAs($this->admin)->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page->where('transactions', fn ($rows) => collect($rows)->firstWhere('id', $change->id)['cancels_change_direct'] === true
                && collect($rows)->firstWhere('id', $source->id)['cancels_change_direct'] === false));
        $this->actingAs($this->admin)->get(route('transactions.index'))
            ->assertInertia(fn (Assert $page) => $page->where('transactions.data', fn ($rows) => collect($rows)->firstWhere('id', $change->id)['cancels_change_direct'] === true));
        $this->actingAs($this->admin)->get(route('transactions.show', $change))
            ->assertInertia(fn (Assert $page) => $page->where('transaction.cancels_change_direct', true)->where('transaction.cancels_change', false));
    }

    #[Test]
    public function settled_change_shows_no_cancel_hint(): void
    {
        $this->giveBack(100);
        $change = $this->changeLine();
        $source = $this->sourcePaymentOf($this->player);

        $this->actingAs($this->admin)->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page->where('transactions', fn ($rows) => collect($rows)->firstWhere('id', $source->id)['cancels_change'] === false
                && collect($rows)->firstWhere('id', $change->id)['cancels_change_direct'] === false));
        $this->actingAs($this->admin)->get(route('transactions.show', $source))
            ->assertInertia(fn (Assert $page) => $page->where('transaction.cancels_change', false));
    }

    private function sourcePaymentOf(Player $player): Transaction
    {
        return Transaction::where('related_entity_id', $player->id)->where('category', 'subscription')->where('archived', false)->sole();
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

    #[Test]
    public function correcting_a_payment_without_change_above_what_is_due_records_change(): void
    {
        // 1500 on a 2000 debt: no surplus, no change. Corrected to 2500.
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($this->admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 1500, 'finance_account_id' => $this->caisse->id])
            ->assertSessionHasNoErrors();
        $original = Transaction::where('related_entity_id', $player->id)->sole();

        $this->correctOnPlayerPage($original, 2500, $player)->assertSessionHasNoErrors();

        $live = Transaction::where('related_entity_id', $player->id)->where('archived', false)->get();
        $this->assertSame(0, $live->where('category', 'donation')->count());
        $change = $live->where('category', Transaction::CHANGE_OWED)->sole();
        $this->assertSame(500.0, (float) $change->amount);
        $this->assertSame(500.0, (float) PlayerChangeOwed::where('player_id', $player->id)->where('status', '!=', PlayerChangeOwed::CANCELLED)->sole()->amount);
        $this->assertSame(2000.0, (float) $live->firstWhere('category', 'subscription')->amount);
        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function correcting_a_payment_whose_surplus_was_a_donation_keeps_a_donation(): void
    {
        // 2300 on a 2000 debt, surplus chosen as a donation (300). The payment corrected to 2500.
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($this->admin, $player, [
            'player_subscription_id' => $debt->id, 'amount' => 2300, 'surplus_mode' => 'donation', 'finance_account_id' => $this->caisse->id,
        ])->assertSessionHasNoErrors();
        $original = Transaction::where('related_entity_id', $player->id)->where('category', 'subscription')->sole();

        $this->correctOnPlayerPage($original, 2500, $player)->assertSessionHasNoErrors();

        $live = Transaction::where('related_entity_id', $player->id)->where('archived', false)->get();
        $this->assertSame(0, $live->where('category', Transaction::CHANGE_OWED)->count());
        $this->assertSame([300.0, 500.0], $live->where('category', 'donation')->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all());
        $this->assertSame(0, PlayerChangeOwed::where('player_id', $player->id)->count());
        $this->assertSame(0.0, (float) $player->fresh()->change_owed);
    }
}
