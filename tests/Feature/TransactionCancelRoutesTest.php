<?php

namespace Tests\Feature;

use App\Models\FinanceCategory;
use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\PlayerPaymentRecorder;
use App\Services\Finance\RecalculatePlayerDebtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TransactionCancelRoutesTest extends TestCase
{
    use RefreshDatabase;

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
        // Correct.vue arrives with the UI tasks: no Vite manifest entry yet.
        $tx = $this->tx();

        $this->withoutVite()->actingAs($this->admin())->get(route('transactions.correct', [$tx, 'reason' => 'Typo']))
            ->assertOk()->assertInertia(fn ($page) => $page->component('Transactions/Correct', false)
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
        ])->assertRedirect(route('players.show', $player));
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
}
