<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

class ChangeOwedPlayerPageTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    #[Test]
    public function the_player_page_sends_the_change_and_its_settlements(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();
        app(PlayerChangeLedger::class)->giveBack($player, 200, null, null, $admin);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('changeOwed.total', fn ($v) => (float) $v === 300.0)
                ->has('changeOwed.lines', 1)
                ->where('changeOwed.lines.0.status', 'open')
                ->where('changeOwed.lines.0.remaining', fn ($v) => (float) $v === 300.0)
                ->where('changeOwed.lines.0.settlements.0.kind', 'cash_back')
                ->where('changeOwed.lines.0.settlements.0.amount', fn ($v) => (float) $v === 200.0)
                ->missing('player.change_owed'));
    }

    #[Test]
    public function without_money_rights_no_change_is_sent(): void
    {
        $player = $this->changePlayer();
        $viewer = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id,
        ]);

        $this->actingAs($viewer)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page->missing('changeOwed'));
    }

    #[Test]
    public function cancelled_change_is_not_listed(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();
        $line = Transaction::where('category', 'change_owed')->sole();
        $this->actingAs($admin)->post(route('players.transactions.cancel', [$player, $line]), ['reason' => 'Mistake'])->assertSessionHasNoErrors();

        $summary = app(PlayerChangeLedger::class)->summary($player);

        $this->assertSame(0.0, $summary['total']);
        $this->assertSame([], $summary['lines']);
    }
}
