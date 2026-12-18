<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Category;
use App\Models\User;
use App\Services\Player\CategoryHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class PlayerPageCategoryHistoryTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    #[Test]
    public function each_registration_carries_its_category_lines_and_lock(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->twoSportClub();
        $junior = Category::create(['name' => 'Junior', 'branch_id' => $this->foot->id]);
        $player = $this->bothActive();
        $registration = $player->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
        app(CategoryHistory::class)->record($registration, $junior->id, $this->senior->id, '2026-09-01');

        $this->get(route('players.show', $player))->assertInertia(fn (Assert $page) => $page
            ->where('player.registrations', fn ($regs) => collect($regs)->firstWhere('id', $registration->id)['category_history'][0]['changed_on'] === '2026-09-01'
                && collect($regs)->firstWhere('id', $registration->id)['category_locked'] === false));
    }
}
