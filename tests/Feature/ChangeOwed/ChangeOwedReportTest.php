<?php

namespace Tests\Feature\ChangeOwed;

use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\Finance\PlayerChangeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\Support\BuildsDuplicatePlayers;
use Tests\TestCase;

class ChangeOwedReportTest extends TestCase
{
    use BuildsChangeOwed;
    use BuildsDuplicatePlayers;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->changeAdmin();
    }

    /** A player with $change of open change. */
    private function owing(float $change): Player
    {
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 1000);
        $this->payWithSurplus($this->admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 1000 + $change])
            ->assertSessionHasNoErrors();

        return $player->fresh();
    }

    private function report(User $user, array $query = []): array
    {
        $props = [];
        $this->actingAs($user)->get(route('reports.view', ['finance', 'change_owed', ...$query]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    #[Test]
    public function it_lists_players_with_open_change_and_the_total(): void
    {
        $open = $this->owing(500);
        $settled = $this->owing(300);
        app(PlayerChangeLedger::class)->giveBack($settled, 300, null, null, $this->admin);

        $props = $this->report($this->admin);

        $this->assertSame(1, $props['rows']['total']);
        $row = collect($props['rows']['data'])->first();
        $this->assertSame($open->membership_id, $row['membership_id']);
        $this->assertEquals(500, $row['remaining']);
        $this->assertEquals(500, $row['owed']);
        $this->assertEquals(0, $row['settled']);
        $this->assertEquals(1, $row['lines']);
        $kpi = collect($props['summary'])->pluck('value', 'label');
        $this->assertEquals(1, $kpi['reports.kpi.change_players']);
        $this->assertEquals(500, $kpi['reports.kpi.change_total']);
    }

    #[Test]
    public function the_branch_filter_keeps_that_branchs_players(): void
    {
        $a = $this->branch('Football');
        $b = $this->branch('Handball');
        $this->registration($this->owing(500), $a);
        $this->registration($this->owing(300), $b);

        $props = $this->report($this->admin, ['branch_id' => [$a]]);

        $this->assertSame(1, $props['rows']['total']);
        $this->assertEquals(500, collect($props['rows']['data'])->first()['remaining']);
    }

    #[Test]
    public function it_needs_finance_view(): void
    {
        $user = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['subscriptions' => ['view']]])->id,
        ]);

        $this->actingAs($user)->get(route('reports.view', ['finance', 'change_owed']))->assertForbidden();
    }
}
