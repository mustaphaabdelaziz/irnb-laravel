<?php

namespace Tests\Feature\Handouts;

use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlayerHandoutRowTest extends TestCase
{
    use RefreshDatabase;

    private Handout $handout;

    private PlayerHandout $row;

    /** @var list<int> */
    private array $pieces;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handout = Handout::create(['name' => 'Kit']);
        $this->pieces = collect(['Shirt', 'Shorts', 'Socks'])
            ->map(fn ($name, $i) => HandoutPiece::create(['handout_id' => $this->handout->id, 'name' => $name, 'sort_order' => $i])->id)
            ->all();
        $player = Player::create([
            'membership_id' => '9400000001', 'firstname' => 'A', 'lastname' => 'B',
            'is_student' => true, 'outstanding_debt' => 0,
        ]);
        $this->row = PlayerHandout::create(['player_id' => $player->id, 'handout_id' => $this->handout->id]);
    }

    private function save(User $user, array $data)
    {
        return $this->actingAs($user)->put(route('handouts.players.update', [$this->handout, $this->row]), $data);
    }

    #[Test]
    public function the_first_tick_fills_today_and_who_handed_it(): void
    {
        $admin = User::factory()->admin()->create();

        $this->save($admin, ['piece_ids' => [$this->pieces[0]], 'size' => 'M', 'shirt_number' => '10'])->assertSessionHas('success');

        $row = $this->row->fresh();
        $this->assertSame(now()->toDateString(), $row->taken_at->toDateString());
        $this->assertSame($admin->id, $row->handed_by);
        $this->assertSame('M', $row->size);
        $this->assertSame('10', $row->shirt_number);
        $this->assertSame([$this->pieces[0]], $row->pieces()->pluck('handout_pieces.id')->all());
    }

    #[Test]
    public function a_sent_date_wins_and_a_later_tick_keeps_the_first_hander(): void
    {
        $first = User::factory()->admin()->create();
        $second = User::factory()->admin()->create();

        $this->save($first, ['piece_ids' => [$this->pieces[0]], 'taken_at' => '2026-09-01']);
        $this->save($second, ['piece_ids' => $this->pieces, 'taken_at' => '2026-09-01']);

        $row = $this->row->fresh();
        $this->assertSame('2026-09-01', $row->taken_at->toDateString());
        $this->assertSame($first->id, $row->handed_by);
        $this->assertCount(3, $row->pieces);
    }

    #[Test]
    public function unticking_everything_clears_the_date_and_the_hander(): void
    {
        $admin = User::factory()->admin()->create();
        $this->save($admin, ['piece_ids' => [$this->pieces[1]]]);

        $this->save($admin, ['piece_ids' => [], 'note' => 'came back later']);

        $row = $this->row->fresh();
        $this->assertNull($row->taken_at);
        $this->assertNull($row->handed_by);
        $this->assertSame('came back later', $row->note);
    }

    #[Test]
    public function a_piece_of_another_handout_is_refused(): void
    {
        $other = Handout::create(['name' => 'Gift']);
        $cap = HandoutPiece::create(['handout_id' => $other->id, 'name' => 'Cap', 'sort_order' => 0]);

        $this->save(User::factory()->admin()->create(), ['piece_ids' => [$cap->id]])->assertSessionHasErrors('piece_ids.0');
    }

    #[Test]
    public function a_row_of_another_handout_is_not_found(): void
    {
        $other = Handout::create(['name' => 'Gift']);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('handouts.players.update', [$other, $this->row]), ['piece_ids' => []])
            ->assertNotFound();
    }

    #[Test]
    public function a_player_is_removed_from_the_list_only_while_nothing_is_taken(): void
    {
        $admin = User::factory()->admin()->create();
        $this->save($admin, ['piece_ids' => [$this->pieces[0]]]);

        $this->actingAs($admin)->delete(route('handouts.players.destroy', [$this->handout, $this->row]))
            ->assertSessionHas('error', 'flash.handout_player_has_ticks');
        $this->assertNotNull($this->row->fresh());

        $this->save($admin, ['piece_ids' => []]);
        $this->actingAs($admin)->delete(route('handouts.players.destroy', [$this->handout, $this->row]))
            ->assertSessionHas('success');
        $this->assertNull($this->row->fresh());
    }
}
