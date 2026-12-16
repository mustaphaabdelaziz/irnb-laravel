<?php

namespace Tests\Feature\Handouts;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Handout;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\PlayerStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HandoutAssignTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function makePlayer(?Category $category, array $branches = [], ?int $statusId = null): Player
    {
        $player = Player::create([
            'membership_id' => '93'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'Kit', 'lastname' => 'Player'.$this->seq,
            'is_student' => true, 'outstanding_debt' => 0,
            'category_id' => $category?->id, 'status_id' => $statusId,
        ]);
        $player->branches()->attach(collect($branches)->pluck('id'));

        return $player;
    }

    /** @return list<int> */
    private function listed(Handout $handout): array
    {
        return PlayerHandout::where('handout_id', $handout->id)->pluck('player_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    #[Test]
    public function assign_adds_every_eligible_player_once_and_never_removes(): void
    {
        $u13 = Category::create(['name' => 'U13']);
        $u15 = Category::create(['name' => 'U15']);
        $a = $this->makePlayer($u13);
        $this->makePlayer($u15);
        $gone = $this->makePlayer($u13, statusId: (int) PlayerStatus::where('code', 'left')->value('id'));
        $handout = Handout::create(['name' => 'Kit']);
        $handout->categories()->attach($u13->id);

        $this->actingAs($this->admin())->post(route('handouts.assign', $handout))->assertRedirect(route('handouts.show', $handout));
        $this->assertSame([$a->id], $this->listed($handout));
        $this->assertNotContains($gone->id, $this->listed($handout));

        // A new joiner, then assign again: added; nobody duplicated or removed.
        $b = $this->makePlayer($u13);
        $this->actingAs($this->admin())->post(route('handouts.assign', $handout));
        $this->assertSame([$a->id, $b->id], $this->listed($handout));
    }

    #[Test]
    public function assign_is_idempotent_with_a_pre_existing_row(): void
    {
        $u13 = Category::create(['name' => 'U13']);
        $a = $this->makePlayer($u13);
        $b = $this->makePlayer($u13);
        $handout = Handout::create(['name' => 'Kit']);
        $handout->categories()->attach($u13->id);
        PlayerHandout::create(['player_id' => $a->id, 'handout_id' => $handout->id]);

        $admin = $this->admin();
        $this->actingAs($admin)->post(route('handouts.assign', $handout))->assertRedirect(route('handouts.show', $handout))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('handouts.assign', $handout))->assertRedirect(route('handouts.show', $handout))->assertSessionHasNoErrors();

        $this->assertSame([$a->id, $b->id], $this->listed($handout));
        $this->assertSame(2, PlayerHandout::where('handout_id', $handout->id)->count());
    }

    #[Test]
    public function hand_add_allows_another_category_but_not_another_branch(): void
    {
        $football = Branch::create(['name' => 'Football']);
        $swim = Branch::create(['name' => 'Swim']);
        $u13 = Category::create(['name' => 'U13', 'branch_id' => $football->id]);
        $u15 = Category::create(['name' => 'U15', 'branch_id' => $football->id]);
        $swimmers = Category::create(['name' => 'Swim A', 'branch_id' => $swim->id]);
        $otherCategory = $this->makePlayer($u15, [$football]);
        $otherBranch = $this->makePlayer($swimmers, [$swim]);
        $handout = Handout::create(['name' => 'Kit']);
        $handout->branches()->attach($football->id);
        $handout->categories()->attach($u13->id);

        $this->actingAs($this->admin())->post(route('handouts.assignOne', $handout), ['player_id' => $otherCategory->id])
            ->assertSessionHas('error', 'flash.handout_player_not_eligible');
        $this->actingAs($this->admin())->post(route('handouts.assignOne', $handout), ['player_id' => $otherCategory->id, 'outside_category' => true])
            ->assertSessionHas('success');
        $this->actingAs($this->admin())->post(route('handouts.assignOne', $handout), ['player_id' => $otherBranch->id, 'outside_category' => true])
            ->assertSessionHas('error', 'flash.handout_player_not_eligible');
        $this->actingAs($this->admin())->post(route('handouts.assignOne', $handout), ['player_id' => $otherCategory->id, 'outside_category' => true])
            ->assertSessionHas('error', 'flash.handout_player_already_on');

        $this->assertSame([$otherCategory->id], $this->listed($handout));
    }
}
