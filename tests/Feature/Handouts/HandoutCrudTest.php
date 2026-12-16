<?php

namespace Tests\Feature\Handouts;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\PlayerStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HandoutCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The Vue pages arrive in a later task; the built manifest does not list them yet.
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function kit(): Handout
    {
        $handout = Handout::create(['name' => 'Kit 2026']);
        foreach (['Shirt', 'Shorts'] as $i => $name) {
            HandoutPiece::create(['handout_id' => $handout->id, 'name' => $name, 'sort_order' => $i]);
        }

        return $handout;
    }

    private function tick(Handout $handout, string $piece): void
    {
        $player = Player::create([
            'membership_id' => '9200000001', 'firstname' => 'A', 'lastname' => 'B',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        $row = PlayerHandout::create(['player_id' => $player->id, 'handout_id' => $handout->id]);
        $row->pieces()->attach($handout->pieces()->where('name', $piece)->value('id'));
    }

    #[Test]
    public function it_creates_a_handout_with_ordered_pieces_and_targeting(): void
    {
        $branch = Branch::create(['name' => 'Football']);
        $category = Category::create(['name' => 'U13', 'branch_id' => $branch->id]);
        $allButLeft = PlayerStatus::where('code', '!=', 'left')->pluck('id')->all();

        $this->actingAs($this->admin())->post(route('handouts.store'), [
            'name' => 'Kit 2026',
            'details' => 'Home kit',
            'pieces' => [['name' => 'Shirt'], ['name' => 'Shorts'], ['name' => 'Socks']],
            'branch_ids' => [$branch->id],
            'category_ids' => [$category->id],
            'status_ids' => $allButLeft,
        ])->assertRedirect();

        $handout = Handout::firstOrFail();
        $this->assertSame(['Shirt', 'Shorts', 'Socks'], $handout->pieces->pluck('name')->all());
        $this->assertSame([$category->id], $handout->categories->pluck('id')->all());
        $this->assertSame([$branch->id], $handout->branches->pluck('id')->all());
        // Every status but left ticked is stored as none (a status added later is covered too).
        $this->assertCount(0, $handout->statuses);
    }

    #[Test]
    public function it_needs_a_piece_and_never_targets_left(): void
    {
        $left = PlayerStatus::where('code', 'left')->value('id');

        $this->actingAs($this->admin())->post(route('handouts.store'), ['name' => 'Gift', 'pieces' => []])
            ->assertSessionHasErrors('pieces');
        $this->actingAs($this->admin())->post(route('handouts.store'), [
            'name' => 'Gift', 'pieces' => [['name' => 'Cap']], 'status_ids' => [$left],
        ])->assertSessionHasErrors('status_ids.0');
        $this->assertSame(0, Handout::count());
    }

    #[Test]
    public function it_renames_adds_and_removes_untaken_pieces(): void
    {
        $handout = $this->kit();
        [$shirt] = $handout->pieces->all();

        $this->actingAs($this->admin())->put(route('handouts.update', $handout), [
            'name' => 'Kit 2026',
            'pieces' => [['id' => $shirt->id, 'name' => 'Jersey'], ['name' => 'Socks']],
        ])->assertRedirect(route('handouts.show', $handout));

        $this->assertSame(['Jersey', 'Socks'], $handout->fresh()->pieces->pluck('name')->all());
        $this->assertSame($shirt->id, $handout->fresh()->pieces->first()->id);
    }

    #[Test]
    public function a_taken_piece_cannot_be_removed(): void
    {
        $handout = $this->kit();
        $this->tick($handout, 'Shorts');
        $shirt = $handout->pieces->first();

        $this->actingAs($this->admin())->put(route('handouts.update', $handout), [
            'name' => 'Kit 2026',
            'pieces' => [['id' => $shirt->id, 'name' => 'Shirt']],
        ])->assertSessionHasErrors('pieces');

        $this->assertSame(['Shirt', 'Shorts'], $handout->fresh()->pieces->pluck('name')->all());
    }

    #[Test]
    public function a_handout_with_ticks_cannot_be_deleted(): void
    {
        $taken = $this->kit();
        $this->tick($taken, 'Shirt');
        $untouched = Handout::create(['name' => 'Gift']);

        $this->actingAs($this->admin())->delete(route('handouts.destroy', $taken))->assertSessionHas('error');
        $this->actingAs($this->admin())->delete(route('handouts.destroy', $untouched))->assertRedirect(route('handouts.index'));

        $this->assertNotNull($taken->fresh());
        $this->assertNull($untouched->fresh());
    }

    #[Test]
    public function the_list_counts_each_state(): void
    {
        $handout = $this->kit();
        $this->tick($handout, 'Shirt');

        $this->actingAs($this->admin())->get(route('handouts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Handouts/Index')
                ->where('handouts.data.0.name', 'Kit 2026')
                ->where('handouts.data.0.pieces_count', 2)
                ->where('handouts.data.0.counts', ['not_taken' => 0, 'partial' => 1, 'taken' => 0]));
    }
}
