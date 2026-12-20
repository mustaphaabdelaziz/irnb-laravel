<?php

namespace Tests\Feature;

use App\Models\CoachPayment;
use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\PlayerPaymentRecorder;
use App\Services\Finance\RecalculatePlayerDebtService;
use App\Support\PlayerTab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class TransactionCancelRoutesTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    private FinanceCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = FinanceCategory::updateOrCreate(['type' => 'income', 'name' => 'Donation'], ['is_active' => true]);
    }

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

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function userWith(array $permissions): User
    {
        $role = Role::factory()->create(['permissions' => $permissions]);

        return User::factory()->create([
            'privileges' => ['user'], 'approved' => true, 'email_verified_at' => now(), 'role_id' => $role->id,
        ]);
    }

    private function tx(array $extra = []): Transaction
    {
        return Transaction::create(array_merge([
            'title' => 'Gift', 'amount' => 100, 'transaction_date' => '2026-03-01', 'transaction_type' => 'income',
            'category' => 'donation', 'finance_category_id' => $this->category->id,
            'payment_method' => 'cash', 'status' => 'Paid',
        ], $extra));
    }

    private function copyFields(Transaction $tx, array $override = []): array
    {
        return array_merge([
            'title' => 'Gift fixed', 'amount' => 250, 'transaction_date' => '2026-03-01',
            'transaction_type' => 'income', 'finance_category_id' => $this->category->id,
            'payment_method' => 'cash',
        ], $override);
    }

    #[Test]
    public function no_route_deletes_a_transaction(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (in_array('DELETE', $route->methods(), true)) {
                $this->assertStringNotContainsString('transactions', $route->uri(), $route->uri());
            }
        }
        $this->assertFalse(Route::has('transactions.destroy'));
        $this->assertFalse(Route::has('transactions.bulkDestroy'));
        $this->assertFalse(Route::has('players.transactions.destroy'));
    }

    #[Test]
    public function cancel_needs_a_reason(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), [])
            ->assertSessionHasErrors('reason');
        $this->assertFalse($tx->fresh()->archived);
    }

    #[Test]
    public function cancel_without_copy_keeps_the_row_with_its_reason(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), ['reason' => 'Duplicate'])
            ->assertRedirect()->assertSessionHas('success', 'flash.transaction_archived');

        $this->assertDatabaseHas('transactions', ['id' => $tx->id, 'archived' => true, 'cancel_reason' => 'Duplicate']);
    }

    #[Test]
    public function cancel_with_copy_records_the_corrected_transaction(): void
    {
        $tx = $this->tx();

        $response = $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), array_merge(
            ['reason' => 'Wrong amount', 'with_copy' => true], $this->copyFields($tx),
        ));

        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $response->assertRedirect(route('transactions.show', $copy))->assertSessionHas('success', 'flash.transaction_replaced');
        $this->assertEquals(250, $copy->amount);
        $this->assertTrue($tx->fresh()->archived);
    }

    #[Test]
    public function the_correct_page_payload_as_multipart_creates_the_copy(): void
    {
        Storage::fake('local');
        $tx = $this->tx();

        // Inertia forceFormData sends booleans as "1" and every value as a string, plus the receipt file.
        $payload = array_map(fn ($v) => (string) $v, $this->copyFields($tx)) + [
            'reason' => 'Wrong amount', 'with_copy' => '1', 'status' => 'Paid',
            'description' => '', 'related_entity_id' => '', 'supplier_id' => '',
            'receipt' => UploadedFile::fake()->image('r.jpg'),
        ];

        $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), $payload)
            ->assertSessionHasNoErrors();

        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $this->assertEquals(250, $copy->amount);
        $this->assertTrue($tx->fresh()->archived);
        $this->assertSame('Wrong amount', $tx->fresh()->cancel_reason);
    }

    #[Test]
    public function a_copy_needs_the_add_right_too(): void
    {
        $tx = $this->tx();
        $user = $this->userWith(['transactions' => ['view', 'delete']]);

        $this->actingAs($user)->post(route('transactions.cancel', $tx), array_merge(
            ['reason' => 'x', 'with_copy' => true], $this->copyFields($tx),
        ))->assertForbidden();
        $this->assertFalse($tx->fresh()->archived);
    }

    #[Test]
    public function a_player_payment_gets_no_general_copy(): void
    {
        $player = $this->makePlayer();
        $payment = $this->pay($this->makeSub($player, 2000), 500);

        $this->actingAs($this->admin())->post(route('transactions.cancel', $payment), array_merge(
            ['reason' => 'x', 'with_copy' => true], $this->copyFields($payment),
        ))->assertSessionHas('error', 'flash.transaction_copy_player_page');
        $this->assertFalse($payment->fresh()->archived);
    }

    #[Test]
    public function the_correct_page_prefills_the_original_and_the_reason(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->get(route('transactions.correct', [$tx, 'reason' => 'Typo']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Transactions/Correct')
            ->where('transaction.id', $tx->id)->where('reason', 'Typo'));
    }

    #[Test]
    public function bulk_cancel_stores_one_reason_on_every_row(): void
    {
        $a = $this->tx();
        $b = $this->tx();

        $this->actingAs($this->admin())
            ->post(route('transactions.bulkCancel'), ['ids' => [$a->id, $b->id], 'reason' => 'Imported twice'])
            ->assertSessionHas('success', fn ($flash) => $flash['params']['count'] === 2);

        $this->assertSame(2, Transaction::where('cancel_reason', 'Imported twice')->count());
    }

    #[Test]
    public function the_cancel_right_is_the_delete_right(): void
    {
        $tx = $this->tx();
        $user = $this->userWith(['transactions' => ['view', 'edit']]);

        $this->actingAs($user)->post(route('transactions.cancel', $tx), ['reason' => 'x'])->assertForbidden();
    }

    #[Test]
    public function player_cancel_with_and_without_copy(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player, 2000);
        $first = $this->pay($sub, 1200);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('players.transactions.cancel', [$player, $first]), [
            'reason' => 'Typo', 'with_copy' => true, 'amount' => 1000,
        ])->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY));
        $this->assertEquals(1000, $player->fresh()->outstanding_debt);

        $copy = Transaction::where('replaces_transaction_id', $first->id)->firstOrFail();
        $this->actingAs($admin)->post(route('players.transactions.cancel', [$player, $copy]), ['reason' => 'Refund'])
            ->assertSessionHas('success', 'flash.payment_removed');
        $this->assertEquals(2000, $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function editing_the_amount_cancels_and_replaces(): void
    {
        $tx = $this->tx();

        $response = $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->copyFields($tx, ['title' => 'Gift']));

        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $response->assertRedirect(route('transactions.show', $copy))->assertSessionHas('success', 'flash.transaction_edit_replaced');
        $this->assertTrue($tx->fresh()->archived);
        $this->assertNotEmpty($tx->fresh()->cancel_reason);
    }

    #[Test]
    public function an_amount_edit_with_a_receipt_stores_the_upload_once(): void
    {
        Storage::fake('local');
        $tx = $this->tx();

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->copyFields($tx, [
            'receipt' => UploadedFile::fake()->create('r.pdf', 10, 'application/pdf'),
        ]))->assertSessionHasNoErrors();

        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $this->assertNotEmpty($copy->receipt_filename);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    #[Test]
    public function editing_only_the_description_stays_in_place(): void
    {
        $tx = $this->tx();

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->copyFields($tx, [
            'amount' => 100, 'title' => 'Gift', 'description' => 'note',
        ]))->assertRedirect(route('transactions.show', $tx));

        $this->assertFalse($tx->fresh()->archived);
        $this->assertSame('note', $tx->fresh()->description);
    }

    #[Test]
    public function a_cancelled_transaction_cannot_be_edited(): void
    {
        $tx = $this->tx();
        $tx->update(['archived' => true]);

        $this->actingAs($this->admin())->get(route('transactions.edit', $tx))
            ->assertRedirect(route('transactions.show', $tx));
    }

    private function lockedCoachTx(User $admin): Transaction
    {
        $coach = $this->paidCoach('1500', ['name' => 'Karim Coach', 'bank_name' => 'BNA', 'rib' => '00100000000000009999']);
        $this->actingAs($admin)->post(route('coaches.payments.store', $coach), [
            'payment_date' => '2026-12-14', 'gross' => '10000', 'withholding_rate' => '10', 'method' => 'expense',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        return Transaction::findOrFail(CoachPayment::sole()->transaction_id);
    }

    private function formFrom(Transaction $tx, array $extra = []): array
    {
        return array_merge([
            'title' => $tx->title ?? 'Payment', 'amount' => $tx->amount, 'transaction_type' => $tx->transaction_type,
            'finance_category_id' => $tx->finance_category_id, 'finance_account_id' => $tx->finance_account_id,
            'transaction_date' => $tx->transaction_date->format('Y-m-d'), 'payment_method' => $tx->payment_method,
            'related_entity_type' => null, 'related_entity_id' => null,
        ], $extra);
    }

    #[Test]
    public function a_player_payment_keeps_its_category(): void
    {
        Storage::fake('local');
        $tx = $this->pay($this->makeSub($this->makePlayer()), 500);
        $other = FinanceCategory::create(['type' => 'income', 'name' => 'Other', 'is_active' => true]);
        $before = Transaction::count();

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->formFrom($tx, [
            'finance_category_id' => $other->id,
            'receipt' => UploadedFile::fake()->create('r.pdf', 10, 'application/pdf'),
        ]))->assertSessionHasErrors(['finance_category_id' => __('validation.player_payment_kind_locked')]);

        $this->assertFalse($tx->fresh()->archived);
        $this->assertNotSame($other->id, $tx->fresh()->finance_category_id);
        $this->assertSame($before, Transaction::count());
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    #[Test]
    public function a_player_payment_keeps_its_type_even_with_a_new_amount(): void
    {
        $tx = $this->pay($this->makeSub($this->makePlayer()), 500);
        $expense = FinanceCategory::create(['type' => 'expense', 'name' => 'Refunds', 'is_active' => true]);
        $before = Transaction::count();

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->formFrom($tx, [
            'amount' => 300, 'transaction_type' => 'expense', 'finance_category_id' => $expense->id,
        ]))->assertSessionHasErrors(['transaction_type' => __('validation.player_payment_kind_locked')]);

        $this->assertFalse($tx->fresh()->archived);
        $this->assertSame('income', $tx->fresh()->transaction_type);
        $this->assertSame($before, Transaction::count());
    }

    #[Test]
    public function the_edit_page_locks_type_and_category_of_a_player_payment(): void
    {
        $payment = $this->pay($this->makeSub($this->makePlayer()), 500);
        $general = $this->tx();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('transactions.edit', $payment))
            ->assertInertia(fn ($page) => $page->where('playerPayment', true));
        $this->actingAs($admin)->get(route('transactions.edit', $general))
            ->assertInertia(fn ($page) => $page->where('playerPayment', false)->where('moneyLock', null));
    }

    #[Test]
    public function an_amount_edit_on_a_player_payment_goes_through_the_player_path(): void
    {
        $player = $this->makePlayer();
        $sub = $this->makeSub($player);
        $tx = $this->pay($sub, 500);

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->formFrom($tx, ['amount' => 300]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($tx->fresh()->archived);
        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $this->assertSame($sub->id, $copy->player_subscription_id);
        $this->assertEquals(300, $copy->amount);
        $this->assertEquals(1700, $player->fresh()->outstanding_debt);
    }

    #[Test]
    public function a_cancelled_transaction_update_redirects_and_changes_nothing(): void
    {
        $tx = $this->tx();
        $tx->update(['archived' => true]);

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->copyFields($tx))
            ->assertRedirect(route('transactions.show', $tx))
            ->assertSessionHas('error', 'flash.transaction_already_cancelled');

        $this->assertEquals(100, $tx->fresh()->amount);
        $this->assertSame(1, Transaction::count());
    }

    #[Test]
    public function a_copy_of_a_coach_locked_transaction_is_refused(): void
    {
        $admin = $this->admin();
        $tx = $this->lockedCoachTx($admin);
        $before = Transaction::count();

        $this->actingAs($admin)->post(route('transactions.cancel', $tx), array_merge(
            ['reason' => 'Oops', 'with_copy' => true], $this->copyFields($tx),
        ))->assertSessionHas('error', 'flash.transaction_copy_coach_locked');

        $this->assertFalse($tx->fresh()->archived);
        $this->assertSame($before, Transaction::count());
    }

    #[Test]
    public function an_amount_edit_on_a_coach_locked_row_is_refused(): void
    {
        $admin = $this->admin();
        $tx = $this->lockedCoachTx($admin);

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->formFrom($tx, ['amount' => '5000']))
            ->assertSessionHasErrors('amount');

        $this->assertFalse($tx->fresh()->archived);
        $this->assertNull(Transaction::where('replaces_transaction_id', $tx->id)->first());
    }

    private function expenseCategory(): FinanceCategory
    {
        return FinanceCategory::updateOrCreate(['type' => 'expense', 'name' => 'Transport'], ['is_active' => true]);
    }

    private function expense(array $extra = []): Transaction
    {
        return $this->tx(array_merge([
            'title' => 'Bus', 'amount' => 1000, 'transaction_type' => 'expense', 'category' => 'transport',
            'finance_category_id' => $this->expenseCategory()->id,
        ], $extra));
    }

    private function playerExpense(Player $player): Transaction
    {
        return $this->expense(['related_entity_type' => 'Player', 'related_entity_id' => $player->id]);
    }

    /** An expense paid through a payment order: the order points at it by id. */
    private function orderExpense(): Transaction
    {
        $tx = $this->expense();
        PaymentOrder::create([
            'year' => 2026, 'number' => 7, 'status' => PaymentOrder::PAID, 'order_date' => '2026-03-01',
            'subject' => 'Bus', 'amount' => 1000, 'transaction_id' => $tx->id,
        ]);

        return $tx;
    }

    /** An expense that bought equipment: the lot points at it by id. */
    private function equipmentExpense(): Transaction
    {
        $tx = $this->expense(['title' => 'Balls']);
        $catalog = EquipmentCatalog::create(['name' => 'Ballons', 'category' => 'Balls']);
        EquipmentItem::create([
            'catalog_id' => $catalog->id, 'purchase_date' => '2026-03-01', 'quantity' => 10,
            'designation' => 'Ballon T5', 'purchase_transaction_id' => $tx->id,
        ]);

        return $tx;
    }

    /** A flash given as a key or as ['key' => …, 'params' => …]. */
    private function flashKey(string $key): \Closure
    {
        return fn ($flash) => (is_array($flash) ? $flash['key'] : $flash) === $key;
    }

    private function expenseCopy(Transaction $tx): array
    {
        return $this->copyFields($tx, ['transaction_type' => 'expense', 'finance_category_id' => $tx->finance_category_id]);
    }

    #[Test]
    public function a_player_linked_expense_gets_no_copy_from_the_player_page(): void
    {
        $player = $this->makePlayer();
        $expense = $this->playerExpense($player);
        $before = Transaction::count();

        $this->actingAs($this->admin())->post(route('players.transactions.cancel', [$player, $expense]), [
            'reason' => 'Typo', 'with_copy' => true, 'amount' => 1200,
        ])->assertSessionHas('error', 'flash.transaction_copy_transactions_page');

        $this->assertFalse($expense->fresh()->archived);
        $this->assertSame($before, Transaction::count());
        $this->assertSame(0, Transaction::where('transaction_type', 'income')->count());
    }

    #[Test]
    public function a_player_linked_expense_is_not_edited_from_the_player_page(): void
    {
        $player = $this->makePlayer();
        $expense = $this->playerExpense($player);

        $this->actingAs($this->admin())->put(route('players.transactions.update', [$player, $expense]), ['amount' => 1200])
            ->assertSessionHas('error', 'flash.transaction_copy_transactions_page');

        $this->assertFalse($expense->fresh()->archived);
        $this->assertSame(0, Transaction::where('transaction_type', 'income')->count());
    }

    #[Test]
    public function a_player_linked_expense_can_still_be_cancelled_from_the_player_page(): void
    {
        $player = $this->makePlayer();
        $expense = $this->playerExpense($player);

        $this->actingAs($this->admin())->post(route('players.transactions.cancel', [$player, $expense]), ['reason' => 'Wrong player'])
            ->assertSessionHas('success', 'flash.payment_removed');

        $this->assertTrue($expense->fresh()->archived);
    }

    #[Test]
    public function the_player_page_tells_player_payments_from_other_rows(): void
    {
        $player = $this->makePlayer();
        $payment = $this->pay($this->makeSub($player), 500);
        $expense = $this->playerExpense($player);

        $rows = collect($this->actingAs($this->admin())->get(route('players.show', $player))->inertiaProps('transactions'))->keyBy('id');

        $this->assertTrue($rows[$payment->id]['is_player_payment']);
        $this->assertFalse($rows[$expense->id]['is_player_payment']);
    }

    #[Test]
    public function a_new_receipt_on_a_copy_keeps_the_cancelled_originals_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('receipts/a.pdf', 'pdf');
        $tx = $this->tx(['receipt_filename' => 'receipts/a.pdf']);
        $admin = $this->admin();

        // Amount change: cancel + copy, and the copy shares the original's file.
        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->copyFields($tx, ['title' => 'Gift']))
            ->assertSessionHasNoErrors();
        $copy = Transaction::where('replaces_transaction_id', $tx->id)->firstOrFail();
        $this->assertSame('receipts/a.pdf', $copy->receipt_filename);

        // Same amount, new file: edited in place.
        $this->actingAs($admin)->put(route('transactions.update', $copy), $this->copyFields($copy, [
            'receipt' => UploadedFile::fake()->create('b.pdf', 10, 'application/pdf'),
        ]))->assertSessionHasNoErrors();

        $this->assertNotSame('receipts/a.pdf', $copy->fresh()->receipt_filename);
        Storage::disk('local')->assertExists('receipts/a.pdf');
        Storage::disk('local')->assertExists($copy->fresh()->receipt_filename);
    }

    #[Test]
    public function a_payment_order_expense_gets_no_copy(): void
    {
        $tx = $this->orderExpense();
        $before = Transaction::count();

        $this->actingAs($this->admin())->post(route('transactions.cancel', $tx), array_merge(
            ['reason' => 'Oops', 'with_copy' => true], $this->expenseCopy($tx),
        ))->assertSessionHas('error', $this->flashKey('flash.transaction_locked_payment_order'));

        $this->assertFalse($tx->fresh()->archived);
        $this->assertSame($before, Transaction::count());
    }

    #[Test]
    public function the_correct_page_refuses_a_payment_order_expense(): void
    {
        $tx = $this->orderExpense();

        $this->actingAs($this->admin())->get(route('transactions.correct', [$tx, 'reason' => 'x']))
            ->assertRedirect(route('transactions.show', $tx))
            ->assertSessionHas('error', $this->flashKey('flash.transaction_locked_payment_order'));
    }

    #[Test]
    public function money_edits_on_a_payment_order_expense_are_refused(): void
    {
        $tx = $this->orderExpense();
        $other = FinanceCategory::create(['type' => 'expense', 'name' => 'Fuel', 'is_active' => true]);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->formFrom($tx, ['amount' => 900]))
            ->assertSessionHas('error', $this->flashKey('flash.transaction_locked_payment_order'));
        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->formFrom($tx, ['finance_category_id' => $other->id]))
            ->assertSessionHas('error', $this->flashKey('flash.transaction_locked_payment_order'));

        $fresh = $tx->fresh();
        $this->assertFalse($fresh->archived);
        $this->assertEquals(1000, $fresh->amount);
        $this->assertSame($this->expenseCategory()->id, $fresh->finance_category_id);
        $this->assertNull(Transaction::where('replaces_transaction_id', $tx->id)->first());
    }

    #[Test]
    public function a_payment_order_expense_keeps_its_other_edits_and_plain_cancel(): void
    {
        $tx = $this->orderExpense();
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->formFrom($tx, ['description' => 'Paid by cheque']))
            ->assertRedirect(route('transactions.show', $tx))->assertSessionHas('success', 'flash.transaction_updated');
        $this->assertSame('Paid by cheque', $tx->fresh()->description);

        $this->actingAs($admin)->post(route('transactions.cancel', $tx), ['reason' => 'Order cancelled'])
            ->assertSessionHas('success', 'flash.transaction_archived');
        $this->assertTrue($tx->fresh()->archived);
    }

    #[Test]
    public function an_equipment_purchase_gets_no_copy_and_no_money_edit(): void
    {
        $tx = $this->equipmentExpense();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('transactions.cancel', $tx), array_merge(
            ['reason' => 'Oops', 'with_copy' => true], $this->expenseCopy($tx),
        ))->assertSessionHas('error', $this->flashKey('flash.transaction_locked_equipment'));
        $this->actingAs($admin)->put(route('transactions.update', $tx), $this->formFrom($tx, ['amount' => 900]))
            ->assertSessionHas('error', $this->flashKey('flash.transaction_locked_equipment'));

        $this->assertFalse($tx->fresh()->archived);
        $this->assertEquals(1000, $tx->fresh()->amount);
        $this->assertNull(Transaction::where('replaces_transaction_id', $tx->id)->first());
    }

    #[Test]
    public function the_edit_page_locks_the_money_of_a_linked_expense(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('transactions.edit', $this->orderExpense()))
            ->assertInertia(fn ($page) => $page->where('moneyLock', 'payment_order'));
        $this->actingAs($admin)->get(route('transactions.edit', $this->equipmentExpense()))
            ->assertInertia(fn ($page) => $page->where('moneyLock', 'equipment'));
    }

    #[Test]
    public function an_expense_with_a_player_payment_slug_is_not_a_player_payment(): void
    {
        $player = $this->makePlayer();
        $expense = $this->playerExpense($player);
        $expense->update(['category' => 'donation']);
        $before = Transaction::count();

        $this->assertFalse($expense->fresh()->is_player_payment);
        $this->actingAs($this->admin())->post(route('players.transactions.cancel', [$player, $expense]), [
            'reason' => 'Typo', 'with_copy' => true, 'amount' => 1200,
        ])->assertSessionHas('error', 'flash.transaction_copy_transactions_page');

        $this->assertFalse($expense->fresh()->archived);
        $this->assertSame($before, Transaction::count());
    }

    #[Test]
    public function a_player_payment_description_edit_keeps_it_a_player_payment(): void
    {
        $player = $this->makePlayer();
        // An Arabic category name slugs to a transliteration, never to «donation».
        $arabic = FinanceCategory::create(['type' => 'income', 'name' => 'تبرعات', 'is_active' => true]);
        $tx = $this->tx(['related_entity_type' => 'Player', 'related_entity_id' => $player->id, 'finance_category_id' => $arabic->id]);
        $this->assertTrue($tx->fresh()->is_player_payment);

        $this->actingAs($this->admin())->put(route('transactions.update', $tx), $this->formFrom($tx, [
            'description' => 'note', 'related_entity_type' => 'Player', 'related_entity_id' => $player->id,
        ]))->assertRedirect(route('transactions.show', $tx));

        $fresh = $tx->fresh();
        $this->assertSame('note', $fresh->description);
        $this->assertSame('donation', $fresh->category);
        $this->assertTrue($fresh->is_player_payment);
    }

    #[Test]
    public function rows_carry_copy_locked_for_payment_order_equipment_and_coach_rows(): void
    {
        $admin = $this->admin();
        $order = $this->orderExpense();
        $equipment = $this->equipmentExpense();
        $coach = $this->lockedCoachTx($admin);
        $plain = $this->expense(['title' => 'Plain']);

        $rows = $this->actingAs($admin)->get(route('transactions.index', ['fiscal_year' => 'all', 'per_page' => 100]))->viewData('page')['props']['transactions']['data'];
        $flags = collect($rows)->pluck('copy_locked', 'id');

        $this->assertTrue($flags[$order->id]);
        $this->assertTrue($flags[$equipment->id]);
        $this->assertTrue($flags[$coach->id]);
        $this->assertFalse($flags[$plain->id]);

        $this->actingAs($admin)->get(route('transactions.show', $order))
            ->assertInertia(fn ($page) => $page->where('transaction.copy_locked', true));
        $this->actingAs($admin)->get(route('transactions.show', $plain))
            ->assertInertia(fn ($page) => $page->where('transaction.copy_locked', false));
    }
}
