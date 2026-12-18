<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Parents status (owner 2026-12-18): father and mother alive or deceased, the
 * parents married, divorced or separated. Null = not filled in. The player
 * form posts multipart FormData: an emptied select arrives as '' (null after
 * ConvertEmptyStringsToNull).
 */
class PlayerFamilySituationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email_verified_at' => now()]);
    }

    private function player(array $attributes = []): Player
    {
        return Player::create(array_merge([
            'membership_id' => '202600001',
            'firstname' => 'Ali',
            'lastname' => 'Benali',
        ], $attributes));
    }

    #[Test]
    public function a_new_player_is_saved_with_the_family_situation(): void
    {
        $this->actingAs($this->admin())->post(route('players.store'), [
            'firstname' => 'Ali',
            'lastname' => 'Brahimi',
            'father_status' => 'deceased',
            'mother_status' => 'alive',
            'parents_status' => 'married',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player = Player::query()->sole();
        $this->assertSame('deceased', $player->father_status);
        $this->assertSame('alive', $player->mother_status);
        $this->assertSame('married', $player->parents_status);
    }

    #[Test]
    public function a_new_player_without_a_family_situation_keeps_it_empty(): void
    {
        $this->actingAs($this->admin())->post(route('players.store'), [
            'firstname' => 'Ali',
            'lastname' => 'Brahimi',
            'father_status' => '',
            'mother_status' => '',
            'parents_status' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player = Player::query()->sole();
        $this->assertNull($player->father_status);
        $this->assertNull($player->mother_status);
        $this->assertNull($player->parents_status);
    }

    #[Test]
    public function the_family_situation_is_changed_and_cleared_on_edit(): void
    {
        $player = $this->player(['father_status' => 'alive', 'mother_status' => 'alive', 'parents_status' => 'married']);

        $this->actingAs($this->admin())->put(route('players.update', $player), [
            'firstname' => 'Ali',
            'lastname' => 'Benali',
            'father_status' => 'deceased',
            'mother_status' => '',
            'parents_status' => 'divorced',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player->refresh();
        $this->assertSame('deceased', $player->father_status);
        $this->assertNull($player->mother_status);
        $this->assertSame('divorced', $player->parents_status);
    }

    #[Test]
    public function an_update_that_never_mentions_the_family_situation_keeps_it(): void
    {
        $player = $this->player(['father_status' => 'deceased', 'parents_status' => 'separated']);

        $this->actingAs($this->admin())->put(route('players.update', $player), [
            'firstname' => 'Ali',
            'lastname' => 'Benali',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $player->refresh();
        $this->assertSame('deceased', $player->father_status);
        $this->assertSame('separated', $player->parents_status);
    }

    #[Test]
    public function unknown_values_are_refused(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('players.store'), [
            'firstname' => 'Ali',
            'lastname' => 'Brahimi',
            'father_status' => 'unknown',
            // A parent is alive or deceased; "divorced" belongs to the parents.
            'mother_status' => 'divorced',
            'parents_status' => 'deceased',
        ])->assertSessionHasErrors(['father_status', 'mother_status', 'parents_status']);
        $this->assertSame(0, Player::count());

        $player = $this->player();
        $this->actingAs($admin)->put(route('players.update', $player), [
            'firstname' => 'Ali',
            'lastname' => 'Benali',
            'parents_status' => 'widowed',
        ])->assertSessionHasErrors(['parents_status']);
        $this->assertNull($player->refresh()->parents_status);
    }

    #[Test]
    public function the_player_page_receives_the_family_situation(): void
    {
        $player = $this->player(['father_status' => 'deceased', 'parents_status' => 'separated']);

        $this->actingAs($this->admin())->get(route('players.show', $player))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Players/Show')
                ->where('player.father_status', 'deceased')
                ->where('player.mother_status', null)
                ->where('player.parents_status', 'separated'));
    }
}
