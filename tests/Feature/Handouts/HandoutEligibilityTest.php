<?php

namespace Tests\Feature\Handouts;

use App\Models\Category;
use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\PlayerStatus;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Handouts reach players by the subscriptions' own rule (Player::scopeEligibleFor). */
class HandoutEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function makePlayer(?Category $category, ?int $statusId = null): Player
    {
        return Player::create([
            'membership_id' => '91'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'Kit', 'lastname' => 'Player'.$this->seq,
            'is_student' => true, 'outstanding_debt' => 0,
            'category_id' => $category?->id,
            'status_id' => $statusId,
        ]);
    }

    /** @return list<int> */
    private static function ids($query): array
    {
        return $query->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    #[Test]
    public function a_handout_and_a_subscription_with_the_same_targeting_reach_the_same_players(): void
    {
        $a = Category::create(['name' => 'U13']);
        $b = Category::create(['name' => 'U15']);
        $inA = $this->makePlayer($a);
        $this->makePlayer($b);

        $handout = Handout::create(['name' => 'Kit 2026']);
        $handout->categories()->attach($a->id);
        $sub = Subscription::create([
            'name' => 'Season', 'year' => (int) now()->year,
            'amount_student' => 100, 'amount_worker' => 100,
            'is_mandatory' => false, 'is_active' => true,
        ]);
        $sub->categories()->attach($a->id);

        $this->assertSame([$inA->id], self::ids(Player::query()->eligibleFor($handout)));
        $this->assertSame(self::ids(Player::query()->eligibleFor($sub)), self::ids(Player::query()->eligibleFor($handout)));
    }

    #[Test]
    public function a_player_who_left_is_never_eligible_and_never_covered(): void
    {
        $left = (int) PlayerStatus::where('code', 'left')->value('id');
        $registered = (int) PlayerStatus::where('code', 'registered')->value('id');
        $gone = $this->makePlayer(null, $left);
        $here = $this->makePlayer(null, $registered);
        $handout = Handout::create(['name' => 'Gift']);

        $this->assertFalse($handout->appliesTo($gone));
        $this->assertTrue($handout->appliesTo($here));
        $this->assertFalse($handout->coversStatus($left));
        $this->assertTrue($handout->coversStatus($registered));
        $this->assertTrue($handout->coversStatus(null));
    }

    #[Test]
    public function the_state_follows_the_ticked_pieces(): void
    {
        $this->assertSame('not_taken', PlayerHandout::stateFor(0, 3));
        $this->assertSame('partial', PlayerHandout::stateFor(2, 3));
        $this->assertSame('taken', PlayerHandout::stateFor(3, 3));
        $this->assertSame('not_taken', PlayerHandout::stateFor(0, 0));
    }

    #[Test]
    public function ticks_are_seen_on_the_piece_and_the_handout(): void
    {
        $handout = Handout::create(['name' => 'Kit']);
        $shirt = HandoutPiece::create(['handout_id' => $handout->id, 'name' => 'Shirt', 'sort_order' => 0]);
        $row = PlayerHandout::create(['player_id' => $this->makePlayer(null)->id, 'handout_id' => $handout->id]);

        $this->assertFalse($handout->hasTicks());
        $row->pieces()->attach($shirt->id);

        $this->assertTrue($shirt->isTicked());
        $this->assertTrue($handout->hasTicks());
    }
}
