<?php

namespace Tests\Feature\CategoryMoves;

use App\Models\BranchRegistration;
use App\Models\Category;
use App\Models\Player;
use App\Models\RegistrationCategoryChange;
use App\Models\TrainingGroup;
use App\Models\TrainingGroupMember;
use App\Models\User;
use App\Services\Player\CategoryHistory;
use App\Services\Player\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RegistrationFixtures;
use Tests\TestCase;

class CategoryHistoryTest extends TestCase
{
    use RefreshDatabase;
    use RegistrationFixtures;

    private Category $junior;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->twoSportClub();
        $this->junior = Category::create(['name' => 'Junior', 'branch_id' => $this->foot->id]);
    }

    private function football(Player $player): BranchRegistration
    {
        return $player->registrations()->where('branch_id', $this->foot->id)->firstOrFail();
    }

    #[Test]
    public function a_hand_move_writes_a_manual_line_dated_today_by_the_user(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $player = $this->bothActive();

        app(RegistrationService::class)->setField($player, 'category_id', $this->junior->id);

        $line = RegistrationCategoryChange::sole();
        $this->assertSame($this->senior->id, $line->from_category_id);
        $this->assertSame($this->junior->id, $line->to_category_id);
        $this->assertSame('2026-10-05', $line->changed_on->toDateString());
        $this->assertSame(RegistrationCategoryChange::ORIGIN_MANUAL, $line->origin);
        $this->assertSame($user->id, $line->user_id);
    }

    #[Test]
    public function a_move_inside_a_review_context_carries_its_origin_and_date(): void
    {
        $registration = $this->football($this->bothActive());

        app(CategoryHistory::class)->during(RegistrationCategoryChange::ORIGIN_REVIEW, '2026-09-01', function () use ($registration) {
            $registration->category_id = $this->junior->id;
            $registration->save();
        });

        $line = RegistrationCategoryChange::sole();
        $this->assertSame('review', $line->origin);
        $this->assertSame('2026-09-01', $line->changed_on->toDateString());
        $this->assertSame(now()->toDateString(), app(CategoryHistory::class)->moveDate(), 'the context ends with the callback');
    }

    #[Test]
    public function the_training_group_ends_the_day_before_the_change_is_applied(): void
    {
        $player = $this->bothActive();
        $registration = $this->football($player);
        $group = TrainingGroup::create(['branch_id' => $this->foot->id, 'category_id' => $this->senior->id, 'name' => 'A']);
        $old = TrainingGroupMember::create(['training_group_id' => $group->id, 'player_id' => $player->id, 'from_date' => '2025-09-01', 'to_date' => null]);
        $recent = TrainingGroupMember::create(['training_group_id' => $group->id, 'player_id' => $player->id, 'from_date' => '2026-09-15', 'to_date' => null]);

        app(CategoryHistory::class)->during(RegistrationCategoryChange::ORIGIN_REVIEW, '2026-09-01', function () use ($registration) {
            $registration->category_id = $this->junior->id;
            $registration->save();
        });

        $this->assertSame('2026-10-04', (string) $old->fresh()->to_date);
        $this->assertNotNull($recent->fresh(), 'a membership started since season start is kept');
        $this->assertSame('2026-10-04', (string) $recent->fresh()->to_date);
        $this->assertSame('2026-09-01', RegistrationCategoryChange::sole()->changed_on->toDateString());
    }

    #[Test]
    public function applying_next_season_early_still_ends_the_group_today_but_dates_the_line_next_season(): void
    {
        $player = $this->bothActive();
        $registration = $this->football($player);
        $group = TrainingGroup::create(['branch_id' => $this->foot->id, 'category_id' => $this->senior->id, 'name' => 'A']);
        $member = TrainingGroupMember::create(['training_group_id' => $group->id, 'player_id' => $player->id, 'from_date' => '2025-09-01', 'to_date' => null]);

        app(CategoryHistory::class)->during(RegistrationCategoryChange::ORIGIN_REVIEW, '2027-09-01', function () use ($registration) {
            $registration->category_id = $this->junior->id;
            $registration->save();
        });

        $this->assertSame('2026-10-04', (string) $member->fresh()->to_date);
        $this->assertSame('2027-09-01', RegistrationCategoryChange::sole()->changed_on->toDateString());
    }

    #[Test]
    public function creating_a_registration_or_saving_without_a_category_change_writes_nothing(): void
    {
        $registration = $this->football($this->bothActive());
        $registration->licence_number = 'L-1';
        $registration->save();

        $this->assertSame(0, RegistrationCategoryChange::count());
    }

    #[Test]
    public function the_player_page_gets_lines_newest_first_with_names(): void
    {
        $player = $this->bothActive();
        $registration = $this->football($player);
        $history = app(CategoryHistory::class);
        $history->record($registration, $this->senior->id, $this->junior->id, '2025-09-01');
        $history->record($registration, $this->junior->id, $this->senior->id, '2026-09-01');

        $registrations = $player->registrations()->get();
        $history->attachTo($registrations);
        $lines = $registrations->firstWhere('branch_id', $this->foot->id)->category_history;

        $this->assertSame(['2026-09-01', '2025-09-01'], array_column($lines, 'changed_on'));
        $this->assertSame('Junior', $lines[0]['from_category']['localized_name']);
    }
}
