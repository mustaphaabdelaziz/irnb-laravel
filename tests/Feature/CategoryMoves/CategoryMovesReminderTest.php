<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\Player\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CategoryMovesReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-10 09:00:00');
        $foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $minime = Category::create(['name' => 'Minime', 'branch_id' => $foot->id, 'min_age' => 13, 'max_age' => 14]);
        $player = Player::create(['membership_id' => 'RM-1', 'firstname' => 'Ali', 'lastname' => 'Test', 'join_year' => 2020, 'birthdate' => '2011-03-01']);
        app(RegistrationService::class)->register($player, ['branch_id' => $foot->id, 'category_id' => $minime->id]);
    }

    private function user(array $actions): User
    {
        return User::factory()->create([
            'privileges' => ['user'], 'approved' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => $actions]])->id,
        ]);
    }

    #[Test]
    public function an_editor_gets_the_count(): void
    {
        $this->actingAs($this->user(['view', 'edit']));
        $this->get(route('players.index'))->assertInertia(fn (Assert $page) => $page->where('categoryMovesCount', 1));
    }

    #[Test]
    public function a_viewer_gets_zero(): void
    {
        $this->actingAs($this->user(['view']));
        $this->get(route('players.index'))->assertInertia(fn (Assert $page) => $page->where('categoryMovesCount', 0));
    }
}
