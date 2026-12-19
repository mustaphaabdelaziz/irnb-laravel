<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\Branch;
use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Models\RegistrationCategoryChange;
use App\Models\Role;
use App\Models\User;
use App\Services\Player\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CategoryMovesPageTest extends TestCase
{
    use RefreshDatabase;

    private Branch $foot;

    private Category $minime;

    private Category $cadet;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-10 09:00:00'); // season 2026-27, start 2026-09-01
        $this->foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $this->minime = Category::create(['name' => 'Minime', 'branch_id' => $this->foot->id, 'min_age' => 13, 'max_age' => 14]);
        $this->cadet = Category::create(['name' => 'Cadet', 'branch_id' => $this->foot->id, 'min_age' => 15, 'max_age' => 16]);
    }

    private function agedOut(): BranchRegistration
    {
        $player = Player::create(['membership_id' => 'CM-'.uniqid(), 'firstname' => 'Ali', 'lastname' => 'Test', 'join_year' => 2020, 'birthdate' => '2011-03-01']);

        return app(RegistrationService::class)->register($player, ['branch_id' => $this->foot->id, 'category_id' => $this->minime->id]);
    }

    private function move(BranchRegistration $r, ?int $to = null, ?int $from = null): array
    {
        return ['registration_id' => $r->id, 'from_category_id' => $from ?? $this->minime->id, 'category_id' => $to ?? $this->cadet->id];
    }

    private function editor(array $actions = ['view', 'edit']): User
    {
        return User::factory()->create([
            'privileges' => ['user'], 'approved' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => $actions]])->id,
        ]);
    }

    #[Test]
    public function the_page_lists_the_proposals(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());

        $this->get(route('players.category-moves.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Players/CategoryMoves')
            ->where('filters.season', 2026)
            ->where('seasonStart', '2026-09-01')
            ->where('rows.proposals.0.registration_id', $registration->id)
            ->where('rows.proposals.0.target_category_id', $this->cadet->id));
    }

    #[Test]
    public function apply_moves_from_season_start_and_writes_a_review_line(): void
    {
        $registration = $this->agedOut();
        $user = $this->editor();
        $this->actingAs($user);
        $moneyBefore = [DB::table('transactions')->count(), DB::table('player_subscriptions')->count()];

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration)]])
            ->assertRedirect()->assertSessionHas('success', ['key' => 'flash.category_moves_applied', 'params' => ['count' => 1]]);

        $this->assertSame($this->cadet->id, (int) $registration->fresh()->category_id);
        $this->assertSame($this->cadet->id, (int) Player::find($registration->player_id)->category_id, 'main mirror follows');
        $line = RegistrationCategoryChange::sole();
        $this->assertSame(['review', '2026-09-01', $user->id], [$line->origin, $line->changed_on->toDateString(), $line->user_id]);
        $this->assertSame($moneyBefore, [DB::table('transactions')->count(), DB::table('player_subscriptions')->count()]);
    }

    #[Test]
    public function a_row_changed_meanwhile_is_skipped_and_reported(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());
        $registration->forceFill(['category_id' => $this->cadet->id])->save(); // someone else moved him

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration, $this->minime->id, $this->minime->id)]])
            ->assertSessionHas('success', ['key' => 'flash.category_moves_applied_skipped', 'params' => ['count' => 0, 'skipped' => 1]]);
        $this->assertSame($this->cadet->id, (int) $registration->fresh()->category_id);
    }

    #[Test]
    public function a_locked_registration_is_skipped_even_when_posted(): void
    {
        $registration = $this->agedOut();
        $registration->forceFill(['category_locked' => true])->save();
        $this->actingAs($this->editor());

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration)]])
            ->assertSessionHas('success', ['key' => 'flash.category_moves_applied_skipped', 'params' => ['count' => 0, 'skipped' => 1]]);
        $this->assertSame($this->minime->id, (int) $registration->fresh()->category_id);
        $this->assertSame(0, RegistrationCategoryChange::count());
    }

    #[Test]
    public function another_branch_category_or_an_inactive_one_is_refused(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $foreign = Category::create(['name' => 'Swim', 'branch_id' => $swim->id, 'min_age' => 15]);
        $inactive = Category::create(['name' => 'Old', 'branch_id' => $this->foot->id, 'is_active' => false]);

        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration, $foreign->id)]])->assertSessionHasErrors(['moves' => 'هذه الفئة غير صالحة: إما غير مفعّلة أو تابعة لفرع آخر. أعد تحميل الصفحة.']);
        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration, $inactive->id)]])->assertSessionHasErrors(['moves' => 'هذه الفئة غير صالحة: إما غير مفعّلة أو تابعة لفرع آخر. أعد تحميل الصفحة.']);
        $this->assertSame($this->minime->id, (int) $registration->fresh()->category_id);
    }

    #[Test]
    public function only_the_current_or_next_season_is_accepted(): void
    {
        $this->actingAs($this->editor());
        $this->get(route('players.category-moves.index', ['season' => 2020]))->assertSessionHasErrors('season');
        $this->get(route('players.category-moves.index', ['season' => 2027]))->assertOk();
    }

    #[Test]
    public function lock_toggles_and_hides_the_row(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor());

        $this->post(route('players.category-lock', $registration))->assertRedirect();
        $this->assertTrue($registration->fresh()->category_locked);
        $this->get(route('players.category-moves.index'))->assertInertia(fn (Assert $page) => $page->where('rows.proposals', []));

        $this->post(route('players.category-lock', $registration));
        $this->assertFalse($registration->fresh()->category_locked);
    }

    #[Test]
    public function everything_needs_the_players_edit_right(): void
    {
        $registration = $this->agedOut();
        $this->actingAs($this->editor(['view', 'add', 'delete']));

        $this->get(route('players.category-moves.index'))->assertForbidden();
        $this->post(route('players.category-moves.apply'), ['season' => 2026, 'moves' => [$this->move($registration)]])->assertForbidden();
        $this->post(route('players.category-lock', $registration))->assertForbidden();
    }
}
