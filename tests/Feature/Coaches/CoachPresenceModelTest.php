<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachPresence;
use App\Enums\CoachRole;
use App\Models\TrainingSession;
use App\Support\CoachMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPresenceModelTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function a_session_line_casts_its_values_and_goes_with_its_session(): void
    {
        $session = $this->training($this->category(), '2026-10-05');
        $line = $this->line($session, $this->coach(), ['presence' => 'present', 'rate' => '1500']);

        $fresh = $line->fresh();
        $this->assertSame(CoachPresence::Present, $fresh->presence);
        $this->assertSame(CoachRole::Head, $fresh->role);
        $this->assertSame('1500.00', $fresh->rate);
        $this->assertTrue($session->coachLines()->whereKey($line->id)->exists());

        $session->delete();
        $this->assertDatabaseMissing('session_coaches', ['id' => $line->id]);
    }

    #[Test]
    public function a_replacement_line_loses_its_link_when_the_replaced_line_goes(): void
    {
        $session = $this->training($this->category(), '2026-10-05');
        $usual = $this->line($session, $this->coach(), ['presence' => 'absent']);
        $stand_in = $this->line($session, $this->coach(), ['presence' => 'present', 'replaces_id' => $usual->id]);
        $this->assertSame($usual->id, $stand_in->replaces->id);

        $usual->delete();
        $this->assertNull($stand_in->fresh()->replaces_id);
    }

    #[Test]
    public function a_coach_on_a_slot_or_a_session_is_in_use(): void
    {
        $u15 = $this->category();
        [$onSlot, $onSession, $free] = [$this->coach(), $this->coach(), $this->coach()];
        $this->slot($u15, 1)->coaches()->attach($onSlot->id, ['role' => 'head', 'rate' => '1800']);
        $this->line($this->training($u15, '2026-10-05'), $onSession);

        $this->assertTrue($onSlot->isInUse());
        $this->assertTrue($onSession->isInUse());
        $this->assertFalse($free->isInUse());
        $this->assertEquals(1800, (float) $onSlot->schedules()->sole()->pivot->rate);
        $this->assertSame(1, $onSession->sessionLines()->count());
    }

    #[Test]
    public function a_planned_session_with_an_answered_coach_line_is_not_unmarked(): void
    {
        $u15 = $this->category();
        $blank = $this->training($u15, '2026-10-05');
        $this->line($blank, $this->coach());
        $answered = $this->training($u15, '2026-10-06');
        $this->line($answered, $this->coach(), ['presence' => 'absent']);

        $this->assertSame([$blank->id], TrainingSession::unmarkedPlanned()->pluck('id')->all());
    }

    #[Test]
    public function prices_are_seen_with_finance_view_and_edited_with_view_and_edit(): void
    {
        $viewer = $this->userWith(['finance' => ['view']]);
        $editor = $this->userWith(['finance' => ['view', 'edit']]);
        $blind = $this->userWith(['finance' => ['edit']]);

        $this->assertTrue(CoachMoney::canSee($viewer));
        $this->assertFalse(CoachMoney::canEdit($viewer));
        $this->assertTrue(CoachMoney::canEdit($editor));
        $this->assertFalse(CoachMoney::canEdit($blind));
        $this->assertFalse(CoachMoney::canSee(null));
    }
}
