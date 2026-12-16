<?php

namespace Tests\Feature\Handouts;

use App\Models\Category;
use App\Models\Handout;
use App\Models\HandoutPiece;
use App\Models\Player;
use App\Models\PlayerHandout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HandoutListOutputTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private Handout $handout;

    private function makeRow(string $lastname, ?Category $category, int $ticked): PlayerHandout
    {
        $player = Player::create([
            'membership_id' => '95'.str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT),
            'firstname' => 'P', 'lastname' => $lastname,
            'is_student' => true, 'outstanding_debt' => 0, 'category_id' => $category?->id,
        ]);
        $row = PlayerHandout::create(['player_id' => $player->id, 'handout_id' => $this->handout->id]);
        $row->pieces()->attach($this->handout->pieces->take($ticked)->pluck('id'));

        return $row;
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Task 6 removes these two lines once the Vue pages and the build exist.
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);

        $this->handout = Handout::create(['name' => 'Kit 2026']);
        foreach (['Shirt', 'Shorts'] as $i => $name) {
            HandoutPiece::create(['handout_id' => $this->handout->id, 'name' => $name, 'sort_order' => $i]);
        }
        $this->handout->load('pieces');
    }

    #[Test]
    public function the_page_lists_rows_a_to_z_with_their_state_and_counts(): void
    {
        $u13 = Category::create(['name' => 'U13']);
        $this->makeRow('Zed', $u13, 2);
        $this->makeRow('Amar', $u13, 1);
        $this->makeRow('Bey', null, 0);
        // An eligible player not yet listed is offered by the add dialog.
        Player::create(['membership_id' => '9599999999', 'firstname' => 'New', 'lastname' => 'Comer', 'is_student' => true, 'outstanding_debt' => 0]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('handouts.show', $this->handout))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Handouts/Show')
                ->has('rows', 3)
                ->where('rows.0.state', 'partial')
                ->where('rows.1.state', 'not_taken')
                ->where('rows.2.state', 'taken')
                ->where('rows.0.category.name', 'U13')
                ->where('stats', ['total' => 3, 'not_taken' => 1, 'partial' => 1, 'taken' => 1])
                ->has('availablePlayers', 1)
                ->where('availablePlayers.0.membership_id', '9599999999'));
    }

    #[Test]
    public function export_and_print_follow_the_filters(): void
    {
        // Names that never appear in a state label, in any language.
        $this->makeRow('Omar', null, 2);
        $this->makeRow('Waiting', null, 0);
        $admin = User::factory()->admin()->create();

        $csv = $this->actingAs($admin)
            ->get(route('handouts.export', ['handout' => $this->handout, 'format' => 'csv', 'state' => ['not_taken']]))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Waiting', $csv);
        $this->assertStringNotContainsString('Omar', $csv);

        $this->actingAs($admin)
            ->get(route('handouts.print-list', ['handout' => $this->handout, 'state' => ['taken']]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
