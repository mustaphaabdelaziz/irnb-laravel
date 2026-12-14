<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\SessionCoach;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionCoachPaidWarningTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    private ?Category $cat = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** One category for every session of a test (category names are unique). */
    private function cat(): Category
    {
        return $this->cat ??= $this->category();
    }

    /** @return array{0: \App\Models\TrainingSession, 1: \App\Models\Coach, 2: SessionCoach} */
    private function paidSession(bool $paid = true, string $date = '2026-12-01'): array
    {
        $coach = $this->paidCoach('1000');
        $session = $this->training($this->cat(), $date, ['state' => SessionState::Held]);
        $line = $this->line($session, $coach, ['presence' => 'present', 'rate' => '1000']);
        if ($paid) {
            $this->expensePayment($coach, '2026-12-05', '1000');
        }

        return [$session, $coach, $line];
    }

    private function saveLines(User $user, $session, array $lines, bool $confirm = false)
    {
        return $this->actingAs($user)->put(route('attendance.sessions.coaches', $session), ['lines' => $lines] + ($confirm ? ['confirm_paid' => true] : []));
    }

    #[Test]
    public function changing_a_paid_line_asks_first_and_changes_nothing(): void
    {
        [$session, $coach, $line] = $this->paidSession();
        // Finance → view sees money, so it is asked; without it the change is refused neutrally (MoneyGate tests).
        $marker = $this->userWith(['attendance' => ['view', 'edit'], 'finance' => ['view']]);

        $this->saveLines($marker, $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);

        $this->assertSame('present', $line->fresh()->presence->value);
    }

    #[Test]
    public function a_confirmed_change_is_saved_and_logged_as_touching_a_paid_item(): void
    {
        [$session, $coach, $line] = $this->paidSession();

        $this->saveLines(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']], true)
            ->assertSessionHasNoErrors();

        $this->assertSame('absent', $line->fresh()->presence->value);
        $log = ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->sole();
        $this->assertTrue($log->properties['paid_changed'] ?? false);
    }

    #[Test]
    public function removing_a_paid_line_asks_first(): void
    {
        [$session] = $this->paidSession();

        $this->saveLines(User::factory()->admin()->create(), $session, [])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);
        $this->assertSame(1, SessionCoach::count());
    }

    #[Test]
    public function a_new_price_on_a_paid_line_asks_first(): void
    {
        [$session, $coach] = $this->paidSession();

        $this->saveLines(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present', 'rate' => '1200']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);
    }

    #[Test]
    public function a_partly_paid_line_also_asks_first(): void
    {
        $coach = $this->paidCoach('1000');
        $session = $this->training($this->cat(), '2026-12-01', ['state' => SessionState::Held]);
        $this->line($session, $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->expensePayment($coach, '2026-12-05', '400');

        $this->saveLines(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);
    }

    #[Test]
    public function an_echoed_unchanged_rate_on_a_paid_line_saves_without_asking(): void
    {
        [$session, $coach] = $this->paidSession();

        $this->saveLines(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present', 'rate' => '1000.00']])
            ->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_refused_save_leaves_the_rate_and_writes_no_activity(): void
    {
        [$session, $coach, $line] = $this->paidSession();

        $this->saveLines(User::factory()->admin()->create(), $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present', 'rate' => '1200']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);

        $this->assertSame('1000.00', $line->fresh()->rate);
        $this->assertSame(0, ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->count());
    }

    #[Test]
    public function unpaid_lines_and_unchanged_paid_lines_save_without_asking(): void
    {
        [$session, $coach] = $this->paidSession(false);
        $admin = User::factory()->admin()->create();

        $this->saveLines($admin, $session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])->assertSessionHasNoErrors();

        [$paidSession, $paidCoach] = $this->paidSession(true, '2026-12-02');
        $this->saveLines($admin, $paidSession, [['coach_id' => $paidCoach->id, 'role' => 'assistant', 'presence' => 'present']])->assertSessionHasNoErrors();
    }
}
