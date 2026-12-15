<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlayerSearchTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create([
            'privileges' => ['admin'],
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // fullname renders as: "Khelifi Sami بن Mohamed Ahmed"
        Player::create([
            'membership_id' => '9000000001',
            'firstname' => 'Sami',
            'lastname' => 'Khelifi',
            'father' => 'Mohamed',
            'grandfather' => 'Ahmed',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);

        Player::create([
            'membership_id' => '9000000002',
            'firstname' => 'Yacine',
            'lastname' => 'Boudiaf',
            'father' => 'Karim',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);
    }

    private function search(string $term): array
    {
        $names = [];
        $this->actingAs($this->admin())
            ->get(route('players.index', ['search' => $term]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$names) {
                foreach ($page->toArray()['props']['players']['data'] as $p) {
                    $names[] = $p['firstname'].' '.$p['lastname'];
                }
            });

        return $names;
    }

    #[Test]
    public function it_finds_by_lastname_alone(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Khelifi'));
    }

    #[Test]
    public function it_finds_by_firstname_alone(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Sami'));
    }

    #[Test]
    public function it_finds_by_fullname_in_lastname_firstname_order(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Khelifi Sami'));
    }

    #[Test]
    public function it_finds_by_fullname_in_firstname_lastname_order(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Sami Khelifi'));
    }

    #[Test]
    public function it_finds_by_name_plus_father_without_the_connector(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Sami Mohamed'));
    }

    #[Test]
    public function it_finds_by_full_name_including_the_ben_connector(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Khelifi Sami بن Mohamed'));
    }

    #[Test]
    public function it_finds_by_father_alone(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Mohamed'));
    }

    #[Test]
    public function it_finds_by_grandfather(): void
    {
        $this->assertSame(['Sami Khelifi'], $this->search('Ahmed'));
    }

    #[Test]
    public function it_still_finds_by_membership_id(): void
    {
        $this->assertSame(['Yacine Boudiaf'], $this->search('9000000002'));
    }

    #[Test]
    public function it_returns_nothing_for_a_non_matching_term(): void
    {
        $this->assertSame([], $this->search('Zzzz'));
    }

    #[Test]
    public function it_does_not_match_names_split_across_different_people(): void
    {
        // "Khelifi" (player 1) + "Karim" (player 2's father) must match nobody.
        $this->assertSame([], $this->search('Khelifi Karim'));
    }

    #[Test]
    public function a_search_of_only_the_connector_matches_no_players(): void
    {
        // بن alone leaves no usable token: this must match nobody, not everybody
        // (the scope also feeds an id subquery elsewhere, where "everybody" would widen it).
        $this->assertSame([], $this->search('بن'));
        $this->assertSame([], $this->search('بن بن'));
    }

    #[Test]
    public function a_lower_case_membership_id_finds_the_player(): void
    {
        $player = Player::create([
            'membership_id' => 'FB-2010-00001',
            'firstname' => 'Lina',
            'lastname' => 'Saidi',
            'is_student' => true,
            'outstanding_debt' => 0,
        ]);

        $this->assertEquals([$player->id], Player::query()->search('fb-2010-00001')->pluck('id')->all());
    }

    private function arabicPlayer(array $names): Player
    {
        static $n = 0;

        return Player::create($names + ['membership_id' => 'AR-'.++$n, 'is_student' => true, 'outstanding_debt' => 0]);
    }

    private function found(string $term): array
    {
        return Player::query()->search($term)->orderBy('id')->pluck('id')->all();
    }

    #[Test]
    public function hamza_or_none_finds_the_same_player(): void
    {
        $withHamza = $this->arabicPlayer(['firstname' => 'إبراهيم', 'lastname' => 'حني']);
        $without = $this->arabicPlayer(['firstname' => 'انيس', 'lastname' => 'بكير']);

        $this->assertEquals([$withHamza->id], $this->found('ابراهيم'));
        $this->assertEquals([$withHamza->id], $this->found('إبراهيم'));
        $this->assertEquals([$without->id], $this->found('أنيس'));
        $this->assertEquals([$without->id], $this->found('انيس'));
    }

    #[Test]
    public function taa_marbuta_alef_maqsura_and_harakat_do_not_count(): void
    {
        $player = $this->arabicPlayer(['firstname' => 'حمزة', 'lastname' => 'موسى', 'father' => 'عبد الله']);

        $this->assertEquals([$player->id], $this->found('حمزه'));
        $this->assertEquals([$player->id], $this->found('موسي'));
        $this->assertEquals([$player->id], $this->found('حَمْزَة'));
        $this->assertEquals([$player->id], $this->found('حمزة بن عبد الله'));
        $this->assertEquals([$player->id], $this->found('موسى حمزة (عبد)'));
    }

    #[Test]
    public function the_search_name_follows_a_renamed_player(): void
    {
        $player = $this->arabicPlayer(['firstname' => 'أنيس', 'lastname' => 'حني']);
        $player->update(['firstname' => 'آدم']);

        $this->assertSame('حني ادم', $player->fresh()->search_name);
        $this->assertEquals([$player->id], $this->found('ادم'));
        $this->assertEquals([], $this->found('انيس'));
    }

    #[Test]
    public function a_rename_through_narrowed_columns_keeps_the_other_parts(): void
    {
        $player = $this->arabicPlayer(['firstname' => 'أنيس', 'lastname' => 'حني', 'father' => 'داود']);

        Player::query()->select(['id', 'firstname'])->find($player->id)->update(['firstname' => 'آدم']);

        $this->assertSame('حني ادم داود', $player->fresh()->search_name);
    }

    #[Test]
    public function the_search_name_is_never_sent_to_the_page(): void
    {
        $this->assertArrayNotHasKey('search_name', Player::first()->toArray());
    }

    #[Test]
    public function the_migration_fills_players_written_without_the_model(): void
    {
        $id = DB::table('players')->insertGetId([
            'membership_id' => 'RAW-1', 'firstname' => 'إسحاق', 'lastname' => 'حني', 'is_student' => true,
            'outstanding_debt' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertEquals([], $this->found('اسحاق'));

        (require database_path('migrations/2026_12_15_200000_add_search_name_to_players.php'))->up();

        $this->assertEquals([$id], $this->found('اسحاق'));
    }

    #[Test]
    public function search_asks_postgresql_to_ignore_letter_case(): void
    {
        $query = Player::query()->search('fb-2010');
        $query->getQuery()->grammar = new PostgresGrammar(DB::connection());

        $this->assertStringContainsString(' ilike ', $query->toSql());
        $this->assertStringNotContainsString(' like ', $query->toSql());
    }
}
