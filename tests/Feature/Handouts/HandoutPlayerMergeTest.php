<?php

namespace Tests\Feature\Handouts;

use App\Models\Player;
use App\Models\User;
use App\Services\Player\Merge\PlayerMerger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsDuplicatePlayers;
use Tests\TestCase;

class HandoutPlayerMergeTest extends TestCase
{
    use BuildsDuplicatePlayers;
    use RefreshDatabase;

    private int $handout;

    /** @var list<int> */
    private array $pieces = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->handout = DB::table('handouts')->insertGetId(['name' => 'Kit', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1, 2, 3] as $i) {
            $this->pieces[] = DB::table('handout_pieces')->insertGetId([
                'handout_id' => $this->handout, 'name' => 'P'.$i, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @param  list<int>  $ticked indexes into $this->pieces */
    private function row(Player $player, array $ticked, array $extra = []): int
    {
        $id = DB::table('player_handouts')->insertGetId(array_merge([
            'player_id' => $player->id, 'handout_id' => $this->handout, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
        foreach ($ticked as $i) {
            DB::table('player_handout_pieces')->insert(['player_handout_id' => $id, 'handout_piece_id' => $this->pieces[$i]]);
        }

        return $id;
    }

    private function merge(Player $keeper, Player $duplicate): void
    {
        app(PlayerMerger::class)->merge($keeper, $duplicate, [], User::factory()->admin()->create());
    }

    private function assertNoOrphanTicks(): void
    {
        $this->assertSame(0, DB::table('player_handout_pieces')->whereNotIn('player_handout_id', DB::table('player_handouts')->select('id'))->count());
    }

    #[Test]
    public function a_row_only_the_removed_player_has_moves_with_its_ticks(): void
    {
        [$keeper, $duplicate] = [$this->player(), $this->player()];
        $row = $this->row($duplicate, [0, 2]);

        $this->merge($keeper, $duplicate);

        $this->assertSame($keeper->id, (int) DB::table('player_handouts')->where('id', $row)->value('player_id'));
        $this->assertEqualsCanonicalizing([$this->pieces[0], $this->pieces[2]], DB::table('player_handout_pieces')->where('player_handout_id', $row)->pluck('handout_piece_id')->all());
    }

    #[Test]
    public function the_row_with_more_ticks_wins_and_the_other_leaves_no_orphans(): void
    {
        [$keeper, $duplicate] = [$this->player(), $this->player()];
        $mine = $this->row($keeper, [0]);
        $theirs = $this->row($duplicate, [0, 1, 2]);

        $this->merge($keeper, $duplicate);

        $rows = DB::table('player_handouts')->where('player_id', $keeper->id)->where('handout_id', $this->handout)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($theirs, (int) $rows[0]->id);
        $this->assertSame(0, DB::table('player_handouts')->where('id', $mine)->count());
        $this->assertSame(3, DB::table('player_handout_pieces')->where('player_handout_id', $theirs)->count());
        $this->assertSame(3, DB::table('player_handout_pieces')->count());
        $this->assertNoOrphanTicks();
    }

    #[Test]
    public function on_a_tie_the_kept_players_row_wins(): void
    {
        [$keeper, $duplicate] = [$this->player(), $this->player()];
        $mine = $this->row($keeper, [0, 1]);
        $theirs = $this->row($duplicate, [1, 2]);

        $this->merge($keeper, $duplicate);

        $rows = DB::table('player_handouts')->where('player_id', $keeper->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($mine, (int) $rows[0]->id);
        $this->assertSame(0, DB::table('player_handouts')->where('id', $theirs)->count());
        $this->assertEqualsCanonicalizing([$this->pieces[0], $this->pieces[1]], DB::table('player_handout_pieces')->where('player_handout_id', $mine)->pluck('handout_piece_id')->all());
        $this->assertNoOrphanTicks();
    }

    #[Test]
    public function the_surviving_row_keeps_its_details(): void
    {
        [$keeper, $duplicate] = [$this->player(), $this->player()];
        $user = User::factory()->admin()->create();
        $this->row($keeper, [0]);
        $theirs = $this->row($duplicate, [0, 1], ['size' => 'M', 'shirt_number' => '10A', 'taken_at' => '2026-10-05', 'handed_by' => $user->id, 'note' => 'ok']);

        $this->merge($keeper, $duplicate);

        $row = DB::table('player_handouts')->where('id', $theirs)->first();
        $this->assertSame($keeper->id, (int) $row->player_id);
        $this->assertSame('M', $row->size);
        $this->assertSame('10A', $row->shirt_number);
        $this->assertSame('2026-10-05', substr((string) $row->taken_at, 0, 10));
        $this->assertSame($user->id, (int) $row->handed_by);
        $this->assertSame('ok', $row->note);
    }
}
