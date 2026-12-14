<?php

namespace Tests\Feature\Competitions;

use App\Models\DocumentType;
use App\Models\PlayerSubscription;
use App\Models\Role;
use App\Models\Suspension;
use App\Models\User;
use App\Services\Competitions\PlayerFlags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class PlayerFlagsTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function charge(\App\Models\Player $player, float $owed): void
    {
        PlayerSubscription::create([
            'player_id' => $player->id, 'subscription_id' => null, 'label' => 'Fee', 'year' => 2026,
            'status_at_time' => 'student', 'is_mandatory' => true, 'amount_owed' => $owed, 'amount_paid' => 0,
        ]);
    }

    #[Test]
    public function flags_cover_licence_documents_debt_and_suspension(): void
    {
        $team = $this->team();
        DocumentType::create(['code' => 'medical', 'name' => 'Medical', 'validity' => 'none', 'is_required' => false, 'required_for_matches' => true, 'is_active' => true]);
        $p = $this->player($this->categoryOf($team));
        $this->charge($p, 1500);
        $ok = $this->player($this->categoryOf($team), ['licence_number' => 'L-1']);
        Suspension::create(['player_id' => $p->id, 'team_id' => $team->id, 'source' => 'manual', 'kind' => 'dates', 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(), 'reason' => 'Discipline']);

        $flags = app(PlayerFlags::class)->for([$p->id, $ok->id], $this->admin());

        $this->assertTrue($flags[$p->id]['no_licence']);
        $this->assertTrue($flags[$p->id]['documents_missing']);
        $this->assertSame(['Medical'], $flags[$p->id]['documents']);
        $this->assertTrue($flags[$p->id]['unpaid']);
        $this->assertSame(1500.0, $flags[$p->id]['debt']);
        $this->assertTrue($flags[$p->id]['suspended']);
        $this->assertSame('Discipline', $flags[$p->id]['suspension']['reason']);
        $this->assertFalse($flags[$ok->id]['no_licence']);
        $this->assertFalse($flags[$ok->id]['unpaid']);
        $this->assertFalse($flags[$ok->id]['suspended']);
    }

    #[Test]
    public function unpaid_and_the_debt_are_dropped_without_finance_view_and_the_call_up_carries_flags(): void
    {
        $team = $this->team();
        $p = $this->player($this->categoryOf($team));
        $this->charge($p, 900);
        $this->onRoster($team, 2026, [$p]);
        $game = $this->game($team);
        $viewer = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['games' => ['view']]])->id]);

        // Money gate (D3): neither the amount nor the "unpaid" status without Finance → view.
        $flags = app(PlayerFlags::class)->for([$p->id], $viewer)[$p->id];
        $this->assertArrayNotHasKey('unpaid', $flags);
        $this->assertArrayNotHasKey('debt', $flags);

        $this->actingAs($viewer)->get(route('games.show', $game))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('candidates.0.flags.injured')
                ->missing('candidates.0.flags.unpaid')
                ->missing('candidates.0.flags.debt'));
    }
}
