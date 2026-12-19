<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\PlayerChangeOwed;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

/**
 * Owner 2026-12-19: the pencil on a payment that left change also edits that
 * change (lower it, set it to 0, or raise it), so a wrong hand-over needs no
 * cancel + new payment.
 */
class ChangeEditTest extends TestCase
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

    private function sourcePayment(): Transaction
    {
        return Transaction::where('related_entity_id', $this->player->id)->where('category', 'subscription')->where('archived', false)->sole();
    }

    /** @return Collection<int, Transaction> */
    private function liveChangeLines()
    {
        return Transaction::where('category', Transaction::CHANGE_OWED)->where('archived', false)->get();
    }

    private function edit(array $data)
    {
        return $this->actingAs($this->admin)->put(route('players.transactions.update', [$this->player, $this->sourcePayment()]), $data);
    }

    #[Test]
    public function lowering_the_change_keeps_the_payment_and_owes_less(): void
    {
        $old = $this->liveChangeLines()->sole();

        $this->edit(['amount' => 2000, 'change_amount' => 100])->assertSessionHasNoErrors();

        $this->assertSame(2000.0, (float) $this->sourcePayment()->amount);
        $change = $this->liveChangeLines()->sole();
        $this->assertSame(100.0, (float) $change->amount);
        $this->assertSame($old->id, (int) $change->replaces_transaction_id);
        $this->assertSame(100.0, (float) PlayerChangeOwed::where('status', '!=', PlayerChangeOwed::CANCELLED)->sole()->amount);
        $this->assertSame(100.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2100.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function zero_change_removes_it(): void
    {
        $this->edit(['amount' => 2000, 'change_amount' => 0])->assertSessionHasNoErrors();

        $this->assertCount(0, $this->liveChangeLines());
        $this->assertSame(0, PlayerChangeOwed::where('status', '!=', PlayerChangeOwed::CANCELLED)->count());
        $this->assertSame(0.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2000.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function raising_the_change_owes_more(): void
    {
        $this->edit(['amount' => 2000, 'change_amount' => 800])->assertSessionHasNoErrors();

        $this->assertSame(800.0, (float) $this->liveChangeLines()->sole()->amount);
        $this->assertSame(800.0, (float) $this->player->fresh()->change_owed);
        $this->assertSame(2800.0, (float) $this->caisse->fresh()->current_balance);
    }

    #[Test]
    public function a_payment_above_what_is_due_adds_its_surplus_to_the_typed_change(): void
    {
        $this->edit(['amount' => 2200, 'change_amount' => 100])->assertSessionHasNoErrors();

        $this->assertSame(2000.0, (float) $this->sourcePayment()->amount);
        $this->assertSame(300.0, (float) $this->liveChangeLines()->sole()->amount);
        $this->assertSame(300.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function zero_change_with_a_surplus_keeps_only_the_surplus(): void
    {
        $this->edit(['amount' => 2200, 'change_amount' => 0])->assertSessionHasNoErrors();

        $this->assertSame(200.0, (float) $this->liveChangeLines()->sole()->amount);
        $this->assertSame(200.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function without_the_field_the_change_stays(): void
    {
        $this->edit(['amount' => 2000])->assertSessionHasNoErrors();

        $this->assertSame(500.0, (float) $this->liveChangeLines()->sole()->amount);
    }

    #[Test]
    public function a_negative_change_is_refused(): void
    {
        $this->edit(['amount' => 2000, 'change_amount' => -1])->assertSessionHasErrors('change_amount');

        $this->assertSame(500.0, (float) $this->liveChangeLines()->sole()->amount);
    }

    #[Test]
    public function a_line_that_keeps_no_change_ignores_the_field(): void
    {
        $player = $this->changePlayer();
        $a = $this->changeDebt($player, 'A', 1000);
        $b = $this->changeDebt($player, 'B', 1000);
        $this->payWithSurplus($this->admin, $player, [
            'payables' => [['player_subscription_id' => $a->id], ['player_subscription_id' => $b->id]],
            'amount' => 2500, 'finance_account_id' => $this->caisse->id,
        ])->assertSessionHasNoErrors();
        $lineA = Transaction::where('player_subscription_id', $a->id)->where('archived', false)->sole();

        // Line B stays live, so the group's change is not line A's to edit.
        $this->actingAs($this->admin)->put(route('players.transactions.update', [$player, $lineA]), ['amount' => 1000, 'change_amount' => 0])
            ->assertSessionHasNoErrors();

        $this->assertSame(500.0, (float) $player->fresh()->change_owed);
    }

    #[Test]
    public function cancel_with_a_correction_edits_the_change_too(): void
    {
        $this->actingAs($this->admin)->post(route('players.transactions.cancel', [$this->player, $this->sourcePayment()]), [
            'reason' => 'Wrong cash', 'with_copy' => true, 'amount' => 2000, 'change_amount' => 50,
        ])->assertSessionHasNoErrors();

        $this->assertSame(50.0, (float) $this->liveChangeLines()->sole()->amount);
        $this->assertSame(50.0, (float) $this->player->fresh()->change_owed);
    }

    #[Test]
    public function rows_carry_the_change_their_pencil_edits(): void
    {
        $source = $this->sourcePayment();
        $change = $this->liveChangeLines()->sole();

        $this->actingAs($this->admin)->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page->where('transactions', fn ($rows) => (float) collect($rows)->firstWhere('id', $source->id)['change_amount'] === 500.0
                && collect($rows)->firstWhere('id', $change->id)['change_amount'] === null));
    }
}
