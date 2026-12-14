<?php

namespace Tests\Feature\MoneyGate;

use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\Category;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

/**
 * Money gate (D3): paid / volunteer and "this session is already paid" are
 * money statuses. Without Finance → view they never reach the browser, and a
 * change to a paid line is refused with a neutral message instead of asked.
 */
class CoachesAttendanceMoneyGateTest extends TestCase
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

    private function cat(): Category
    {
        return $this->cat ??= $this->category();
    }

    /** @return array{0: TrainingSession, 1: Coach, 2: SessionCoach} */
    private function paidSession(): array
    {
        $coach = $this->paidCoach('1000');
        $session = $this->training($this->cat(), '2026-12-01', ['state' => SessionState::Held]);
        $line = $this->line($session, $coach, ['presence' => 'present', 'rate' => '1000']);
        $this->expensePayment($coach, '2026-12-05', '1000');

        return [$session, $coach, $line];
    }

    #[Test]
    public function the_coaches_list_and_page_send_no_paid_status_without_finance_view(): void
    {
        $coach = $this->paidCoach('1000');

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('coaches.0.id', $coach->id)
                ->missing('coaches.0.is_paid')
                ->missing('coaches.0.default_rate'));

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.show', $coach))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('coach.is_paid'));

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))->get(route('coaches.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('coaches.0.is_paid', true));

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))->get(route('coaches.show', $coach))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('coach.is_paid', true));
    }

    #[Test]
    public function the_old_names_page_sends_no_paid_status_without_finance_view(): void
    {
        $this->paidCoach('1000');

        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.legacy-names.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('coachOptions.0.value')->missing('coachOptions.0.is_paid'));

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))->get(route('coaches.legacy-names.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('coachOptions.0.is_paid', true));
    }

    #[Test]
    public function a_coach_edit_without_finance_keeps_the_stored_paid_status(): void
    {
        $coach = $this->paidCoach('1000');

        $this->actingAs($this->userWith(['coaches' => ['view', 'edit']]))
            ->put(route('coaches.update', $coach), ['kind' => 'external', 'name' => 'Renamed', 'is_paid' => false])
            ->assertSessionHasNoErrors();

        $this->assertTrue($coach->fresh()->is_paid);
        $this->assertSame('Renamed', $coach->fresh()->name);
    }

    #[Test]
    public function the_session_page_sends_no_paid_status_on_coach_lines_or_options_without_finance_view(): void
    {
        [$session, $coach] = $this->paidSession();

        $this->actingAs($this->userWith(['attendance' => ['view']]))->get(route('attendance.sessions.show', $session))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('coachLines.0.coach_id', $coach->id)
                ->missing('coachLines.0.is_paid')
                ->missing('coachLines.0.rate')
                ->missing('coachOptions.0.is_paid'));

        $this->actingAs($this->userWith(['attendance' => ['view'], 'finance' => ['view']]))->get(route('attendance.sessions.show', $session))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('coachLines.0.is_paid', true)
                ->where('coachOptions.0.is_paid', true));
    }

    #[Test]
    public function changing_a_paid_line_without_finance_view_is_refused_neutrally_even_when_confirmed(): void
    {
        [$session, $coach, $line] = $this->paidSession();
        $marker = $this->userWith(['attendance' => ['view', 'edit']]);
        $absent = [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']];

        $this->actingAs($marker)->put(route('attendance.sessions.coaches', $session), ['lines' => $absent])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_lines_finance_only']);
        $this->actingAs($marker)->put(route('attendance.sessions.coaches', $session), ['lines' => $absent, 'confirm_paid' => true])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_lines_finance_only']);
        $this->actingAs($marker)->put(route('attendance.sessions.coaches', $session), ['lines' => []])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_lines_finance_only']);

        $this->assertSame('present', $line->fresh()->presence->value);
        $this->assertSame(0, ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->count());
    }

    #[Test]
    public function without_finance_view_unpaid_lines_still_save(): void
    {
        $coach = $this->paidCoach('1000');
        $session = $this->training($this->cat(), '2026-12-01', ['state' => SessionState::Held]);
        $line = $this->line($session, $coach, ['presence' => 'present', 'rate' => '1000']);

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit']]))
            ->put(route('attendance.sessions.coaches', $session), ['lines' => [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']]])
            ->assertSessionHasNoErrors();

        $this->assertSame('absent', $line->fresh()->presence->value);
    }

    #[Test]
    public function with_finance_view_the_paid_line_is_asked_then_saved(): void
    {
        [$session, $coach, $line] = $this->paidSession();
        $marker = $this->userWith(['attendance' => ['view', 'edit'], 'finance' => ['view']]);
        $absent = [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']];

        $this->actingAs($marker)->put(route('attendance.sessions.coaches', $session), ['lines' => $absent])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_paid_confirm']);
        $this->actingAs($marker)->put(route('attendance.sessions.coaches', $session), ['lines' => $absent, 'confirm_paid' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame('absent', $line->fresh()->presence->value);
    }
}
