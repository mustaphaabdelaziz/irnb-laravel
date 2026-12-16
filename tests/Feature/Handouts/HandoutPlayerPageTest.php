<?php

namespace Tests\Feature\Handouts;

use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\PlayerSubscription;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HandoutPlayerPageTest extends TestCase
{
    use RefreshDatabase;

    private Player $player;

    private PlayerHandout $row;

    private int $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        $handout = Handout::create(['name' => 'Kit 2026']);
        $this->shirt = HandoutPiece::create(['handout_id' => $handout->id, 'name' => 'Shirt', 'sort_order' => 0])->id;
        HandoutPiece::create(['handout_id' => $handout->id, 'name' => 'Shorts', 'sort_order' => 1]);
        $this->player = Player::create([
            'membership_id' => '9600000001', 'firstname' => 'A', 'lastname' => 'B',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        $this->row = PlayerHandout::create(['player_id' => $this->player->id, 'handout_id' => $handout->id]);
    }

    #[Test]
    public function the_player_page_lists_the_handouts_with_the_right(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('handouts.0.handout.name', 'Kit 2026')
                ->where('handouts.0.state', 'not_taken')
                ->has('handouts.0.handout.pieces', 2));
    }

    #[Test]
    public function without_the_right_nothing_is_sent(): void
    {
        $viewer = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id]);

        $this->actingAs($viewer)
            ->get(route('players.show', $this->player))
            ->assertInertia(fn (Assert $page) => $page->where('handouts', null));
        $this->actingAs($viewer)
            ->put(route('players.handouts.update', [$this->player, $this->row]), ['piece_ids' => [$this->shirt]])
            ->assertForbidden();
    }

    #[Test]
    public function the_row_is_saved_from_the_player_page_and_touches_no_money(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put(route('players.handouts.update', [$this->player, $this->row]), ['piece_ids' => [$this->shirt], 'size' => 'S'])
            ->assertSessionHas('success');

        $this->assertSame('S', $this->row->fresh()->size);
        $this->assertSame(0, PlayerSubscription::count());
        $this->assertSame(0, Transaction::count());
        $this->assertEquals(0, (float) $this->player->fresh()->outstanding_debt);
    }

    #[Test]
    public function a_row_of_another_player_is_not_found(): void
    {
        $other = Player::create([
            'membership_id' => '9600000002', 'firstname' => 'C', 'lastname' => 'D',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('players.handouts.update', [$other, $this->row]), ['piece_ids' => []])
            ->assertNotFound();
    }
}
