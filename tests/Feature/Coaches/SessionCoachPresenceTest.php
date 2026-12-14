<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\SessionCoach;
use App\Models\TrainingSession;
use App\Services\Activity\ActivityAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionCoachPresenceTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-10-15 12:00');
    }

    private function save(TrainingSession $session, array $lines, ?array $permissions = null)
    {
        $user = $permissions === null ? $this->admin() : $this->userWith($permissions);

        return $this->actingAs($user)->put(route('attendance.sessions.coaches', $session), ['lines' => $lines]);
    }

    #[Test]
    public function present_on_a_past_planned_session_makes_it_held_and_freezes_the_slot_price(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach('1500');
        $slot = $this->slot($u15, 1);
        $slot->coaches()->attach($coach->id, ['role' => 'head', 'rate' => '1800']);
        $session = $this->training($u15, '2026-10-12', ['schedule_id' => $slot->id]);
        $this->line($session, $coach);

        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present']])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_presence_saved');

        $line = $session->coachLines()->sole();
        $this->assertSame(CoachPresence::Present, $line->presence);
        $this->assertSame('1800.00', $line->rate);
        $this->assertNotNull($line->recorded_by);
        $this->assertSame(SessionState::Held, $session->fresh()->state);

        // Frozen: a later slot price change does not move it.
        $slot->coaches()->updateExistingPivot($coach->id, ['rate' => '2500']);
        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present']]);
        $this->assertSame('1800.00', $session->coachLines()->sole()->rate);
    }

    #[Test]
    public function absent_alone_keeps_the_session_planned_and_has_no_price(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        $coach = $this->paidCoach();

        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])->assertSessionHasNoErrors();

        $this->assertSame(SessionState::Planned, $session->fresh()->state);
        $this->assertNull($session->coachLines()->sole()->rate);
    }

    #[Test]
    public function presence_is_refused_before_the_day_and_on_a_cancelled_session(): void
    {
        $u15 = $this->category();
        $coach = $this->coach();
        $future = $this->training($u15, '2026-10-19');
        $cancelled = $this->training($u15, '2026-10-12', ['state' => SessionState::Cancelled]);

        $this->save($future, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present']])
            ->assertSessionHasErrors(['lines' => 'att.error.coach_future']);
        $this->save($future, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => null]])->assertSessionHasNoErrors();
        $this->assertSame(1, $future->coachLines()->count());

        $this->save($cancelled, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => null]])
            ->assertSessionHasErrors(['lines' => 'att.error.cancelled']);
    }

    #[Test]
    public function a_replacement_stands_in_for_an_absent_coach_at_its_own_price(): void
    {
        $u15 = $this->category();
        [$usual, $standIn, $volunteer] = [$this->paidCoach('1500'), $this->paidCoach('1200'), $this->coach()];
        $slot = $this->slot($u15, 1);
        $slot->coaches()->attach($standIn->id, ['role' => 'assistant', 'rate' => '9000']); // a slot price is not a replacement's price
        $session = $this->training($u15, '2026-10-12', ['schedule_id' => $slot->id]);

        $this->save($session, [
            ['coach_id' => $usual->id, 'role' => 'head', 'presence' => 'absent'],
            ['coach_id' => $standIn->id, 'role' => 'head', 'presence' => 'present', 'replaces_coach_id' => $usual->id],
        ])->assertSessionHasNoErrors();

        $lines = $session->coachLines()->get()->keyBy('coach_id');
        $this->assertSame($lines[$usual->id]->id, $lines[$standIn->id]->replaces_id);
        $this->assertSame('1200.00', $lines[$standIn->id]->rate);
        $this->assertNull($lines[$usual->id]->rate);

        $other = $this->training($u15, '2026-10-13');
        $this->save($other, [
            ['coach_id' => $usual->id, 'role' => 'head', 'presence' => 'absent'],
            ['coach_id' => $volunteer->id, 'role' => 'head', 'presence' => 'present', 'replaces_coach_id' => $usual->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $other->coachLines()->where('coach_id', $volunteer->id)->sole()->rate);
    }

    #[Test]
    public function a_replacement_needs_an_absent_coach_in_the_same_session(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        [$a, $b] = [$this->coach(), $this->coach()];

        $this->save($session, [
            ['coach_id' => $a->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $b->id, 'role' => 'head', 'presence' => 'present', 'replaces_coach_id' => $a->id],
        ])->assertSessionHasErrors(['lines' => 'att.error.coach_replacement']);
        $this->assertSame(0, SessionCoach::count());
    }

    #[Test]
    public function the_price_changes_by_hand_only_with_finance_edit_and_leaves_with_presence(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        $coach = $this->paidCoach('1500');
        $line = ['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'present', 'rate' => '3000'];

        $this->save($session, [$line], ['attendance' => ['view', 'edit']])->assertSessionHasNoErrors();
        $this->assertSame('1500.00', $session->coachLines()->sole()->rate);

        $this->save($session, [$line], ['attendance' => ['view', 'edit'], 'finance' => ['view', 'edit']])->assertSessionHasNoErrors();
        $this->assertSame('3000.00', $session->coachLines()->sole()->rate);

        $this->save($session, [['coach_id' => $coach->id, 'role' => 'head', 'presence' => 'absent']])->assertSessionHasNoErrors();
        $this->assertNull($session->coachLines()->sole()->rate);
    }

    #[Test]
    public function a_kept_line_is_updated_in_place_when_line_ids_and_coach_ids_differ(): void
    {
        // Line ids and coach ids drift apart in real data (MySQL never reuses ids).
        $session = $this->training($this->category(), '2026-10-12');
        $this->coach();
        [$a, $b] = [$this->coach(), $this->coach(['name' => 'Walid'])];
        $kept = $this->line($session, $b); // no coach sent below has this line's id
        $this->assertNotContains($kept->id, [$a->id, $b->id]);

        $this->save($session, [
            ['coach_id' => $b->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $a->id, 'role' => 'assistant', 'presence' => null],
        ])->assertSessionHasNoErrors();

        $lines = $session->coachLines()->get()->keyBy('coach_id');
        $this->assertCount(2, $lines);
        $this->assertSame($kept->id, $lines[$b->id]->id);
        $this->assertSame(CoachPresence::Present, $lines[$b->id]->presence);
        $changes = ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->sole()->properties['changes'];
        $this->assertSame([['Walid', null, 'present']], array_map(fn (array $c) => [$c['coach'], $c['from'], $c['to']], array_slice($changes, 0, 1)));
        $this->assertNotContains('removed', array_column($changes, 'to'));
    }

    #[Test]
    public function an_inactive_coach_can_stay_on_a_session_but_not_be_added(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        $kept = $this->coach();
        $this->line($session, $kept);
        $kept->update(['is_active' => false]);
        $inactive = $this->coach(['is_active' => false]);

        $this->save($session, [
            ['coach_id' => $kept->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $inactive->id, 'role' => 'assistant', 'presence' => null],
        ])->assertSessionHasErrors(['lines' => 'att.error.coach_inactive']);

        $this->save($session, [['coach_id' => $kept->id, 'role' => 'head', 'presence' => 'present']])->assertSessionHasNoErrors();
    }

    #[Test]
    public function saving_logs_what_changed_and_needs_attendance_edit(): void
    {
        $session = $this->training($this->category(), '2026-10-12');
        [$a, $b] = [$this->coach(['name' => 'Walid']), $this->coach(['name' => 'Karim'])];
        $this->line($session, $a);

        $this->save($session, [['coach_id' => $a->id, 'role' => 'head', 'presence' => 'present']], ['attendance' => ['view']])->assertForbidden();

        $this->save($session, [
            ['coach_id' => $a->id, 'role' => 'head', 'presence' => 'present'],
            ['coach_id' => $b->id, 'role' => 'assistant', 'presence' => null],
        ])->assertSessionHasNoErrors();

        $changes = ActivityLog::where('action', ActivityAction::COACH_PRESENCE_SAVED)->sole()->properties['changes'];
        $this->assertSame(['Walid', null, 'present'], [$changes[0]['coach'], $changes[0]['from'], $changes[0]['to']]);
        $this->assertSame(['Karim', 'added', null], [$changes[1]['coach'], $changes[1]['from'], $changes[1]['to']]);
    }

    #[Test]
    public function reset_clears_answers_and_replacements_cancel_keeps_lines_delete_removes_them(): void
    {
        $session = $this->training($this->category(), '2026-10-12', ['state' => SessionState::Held]);
        [$usual, $standIn] = [$this->paidCoach(), $this->coach()];
        $absent = $this->line($session, $usual, ['presence' => 'absent']);
        $this->line($session, $standIn, ['presence' => 'present', 'rate' => '0', 'replaces_id' => $absent->id]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('attendance.sessions.reset', $session))->assertSessionHasNoErrors();
        $line = $session->coachLines()->sole();
        $this->assertSame([$usual->id, null, null, null], [$line->coach_id, $line->presence, $line->rate, $line->recorded_at]);

        $this->actingAs($admin)->post(route('attendance.sessions.cancel', $session), ['reason' => 'Rain']);
        $this->assertSame(1, $session->coachLines()->count());

        $this->actingAs($admin)->delete(route('attendance.sessions.destroy', $session));
        $this->assertSame(0, SessionCoach::count());
    }

    #[Test]
    public function the_session_page_sends_lines_and_options_with_prices_only_for_finance(): void
    {
        $session = $this->training($this->category(), '2026-10-12', ['coach' => 'Old name']);
        $coach = $this->paidCoach('1500', ['name' => 'Walid']);
        $this->coach(['is_active' => false]);
        $this->line($session, $coach, ['presence' => 'present', 'rate' => '1500']);

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit']]))->get(route('attendance.sessions.show', $session))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Attendance/Session')
                ->where('coachLines.0.name', 'Walid')
                ->where('coachLines.0.presence', 'present')
                ->missing('coachLines.0.rate')
                ->has('coachOptions', 1)
                ->where('legacyCoach', 'Old name')
                ->where('future', false)
                ->missing('lastCoach'));

        $this->actingAs($this->userWith(['attendance' => ['view'], 'finance' => ['view']]))->get(route('attendance.sessions.show', $session))
            ->assertInertia(fn (Assert $page) => $page->where('coachLines.0.rate', '1500.00')->where('canSeeMoney', true));
    }

    #[Test]
    public function marks_and_the_edit_dialog_no_longer_write_the_typed_coach(): void
    {
        $u15 = $this->category();
        $player = $this->player($u15);
        $session = $this->training($u15, '2026-10-12', ['coach' => 'Old name']);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('attendance.sessions.marks', $session), [
            'coach' => 'Karim', 'marks' => [['player_id' => $player->id, 'status' => 'present']],
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('attendance.sessions.update', $session), ['coach' => 'Karim', 'title' => 'Speed'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Old name', 'Speed'], [$session->fresh()->coach, $session->fresh()->title]);
    }
}
