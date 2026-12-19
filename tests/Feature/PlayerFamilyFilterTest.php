<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The players list filter "Family situation" (owner 2026-12-18): orphan of
 * father, orphan of mother, orphan (either), parents divorced or separated.
 * Several values = any of them; with other filters = all of them.
 */
class PlayerFamilyFilterTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->player('Fatherless', ['father_status' => 'deceased', 'mother_status' => 'alive']);
        $this->player('Motherless', ['father_status' => 'alive', 'mother_status' => 'deceased']);
        $this->player('Both', ['father_status' => 'deceased', 'mother_status' => 'deceased']);
        $this->player('Divorced', ['father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'divorced'], 'Other');
        $this->player('Separated', ['parents_status' => 'separated']);
        $this->player('Married', ['father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'married']);
        $this->player('Empty');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email_verified_at' => now()]);
    }

    private function player(string $firstname, array $attributes = [], string $lastname = 'Test'): Player
    {
        $this->sequence++;

        return Player::create([
            'membership_id' => '2024'.str_pad((string) $this->sequence, 5, '0', STR_PAD_LEFT),
            'join_year' => 2024,
            'firstname' => $firstname,
            'lastname' => $lastname,
            ...$attributes,
        ]);
    }

    /** @return list<string> the first names the list shows, sorted */
    private function names(array $query): array
    {
        $names = [];
        $this->actingAs($this->admin())
            ->get(route('players.index', $query))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$names) {
                $page->where('players.data', function ($rows) use (&$names) {
                    $names = collect($rows)->pluck('firstname')->sort()->values()->all();

                    return true;
                });
            });

        return $names;
    }

    #[Test]
    public function orphans_of_father_of_mother_or_either(): void
    {
        $this->assertSame(['Both', 'Fatherless'], $this->names(['family_situation' => ['orphan_father']]));
        $this->assertSame(['Both', 'Motherless'], $this->names(['family_situation' => ['orphan_mother']]));
        $this->assertSame(['Both', 'Fatherless', 'Motherless'], $this->names(['family_situation' => ['orphan']]));
    }

    #[Test]
    public function parents_divorced_or_separated(): void
    {
        $this->assertSame(['Divorced', 'Separated'], $this->names(['family_situation' => ['parents_apart']]));
    }

    #[Test]
    public function several_values_match_any_of_them(): void
    {
        $this->assertSame(
            ['Both', 'Divorced', 'Fatherless', 'Separated'],
            $this->names(['family_situation' => ['orphan_father', 'parents_apart']]),
        );
    }

    #[Test]
    public function it_combines_with_the_other_filters(): void
    {
        $this->assertSame(['Separated'], $this->names(['family_situation' => ['parents_apart'], 'lastname' => ['Test']]));
    }

    #[Test]
    public function the_filter_is_echoed_and_an_unknown_value_filters_nothing(): void
    {
        $this->actingAs($this->admin())
            ->get(route('players.index', ['family_situation' => ['orphan', 'junk']]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.family_situation', ['orphan'])
                ->has('players.data', 3));

        $this->actingAs($this->admin())
            ->get(route('players.index', ['family_situation' => ['junk']]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('filters.family_situation')
                ->has('players.data', 7));
    }

    #[Test]
    public function a_single_value_link_still_filters(): void
    {
        // Old links and drill-downs send key=value, not key[]=value.
        $this->assertSame(['Divorced', 'Separated'], $this->names(['family_situation' => 'parents_apart']));
    }
}
