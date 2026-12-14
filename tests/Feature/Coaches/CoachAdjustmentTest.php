<?php

namespace Tests\Feature\Coaches;

use App\Models\ActivityLog;
use App\Models\CoachAdjustment;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Coaches\CoachLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachAdjustmentTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function a_bonus_and_a_deduction_are_recorded_and_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();

        $this->actingAs($admin)->post(route('coaches.adjustments.store', $coach), ['date' => '2026-11-20', 'amount' => '500', 'reason' => 'Tournament'])
            ->assertRedirect()->assertSessionHas('success', 'flash.coach_adjustment_added');
        $this->actingAs($admin)->post(route('coaches.adjustments.store', $coach), ['date' => '2026-11-21', 'amount' => '-250.5', 'reason' => 'Late twice']);

        $this->assertSame(['500.00', '-250.50'], CoachAdjustment::orderBy('id')->pluck('amount')->all());
        $this->assertSame($admin->id, CoachAdjustment::first()->created_by);
        $this->assertSame(2, ActivityLog::where('action', ActivityAction::COACH_ADJUSTMENT_ADDED)->count());
    }

    #[Test]
    public function zero_and_missing_fields_are_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.adjustments.store', $this->paidCoach()), ['date' => '20-11-2026', 'amount' => '0', 'reason' => ''])
            ->assertSessionHasErrors(['date', 'amount', 'reason']);
        $this->assertSame(0, CoachAdjustment::count());
    }

    #[Test]
    public function a_volunteer_has_no_adjustments(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.adjustments.store', $this->coach()), ['date' => '2026-11-20', 'amount' => '500', 'reason' => 'x'])
            ->assertNotFound();
    }

    #[Test]
    public function an_adjustment_is_deleted_only_through_its_own_coach(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();
        $adjustment = $this->adjustment($coach, '2026-11-20', '500');

        $this->actingAs($admin)->delete(route('coaches.adjustments.destroy', [$this->paidCoach(), $adjustment]))->assertNotFound();
        $this->actingAs($admin)->delete(route('coaches.adjustments.destroy', [$coach, $adjustment]))
            ->assertSessionHas('success', 'flash.coach_adjustment_deleted');

        $this->assertSame(0, CoachAdjustment::count());
        $this->assertSame(1, ActivityLog::where('action', ActivityAction::COACH_ADJUSTMENT_DELETED)->count());
    }

    #[Test]
    public function rights_are_finance_add_and_delete_plus_coaches_view(): void
    {
        $coach = $this->paidCoach();
        $adjustment = $this->adjustment($coach, '2026-11-20', '500');
        $body = ['date' => '2026-11-20', 'amount' => '500', 'reason' => 'x'];

        $this->actingAs($this->userWith(['finance' => ['view'], 'coaches' => ['view']]))->post(route('coaches.adjustments.store', $coach), $body)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add']]))->post(route('coaches.adjustments.store', $coach), $body)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['add'], 'coaches' => ['view']]))->post(route('coaches.adjustments.store', $coach), $body)->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'add'], 'coaches' => ['view']]))->delete(route('coaches.adjustments.destroy', [$coach, $adjustment]))->assertForbidden();
        $this->actingAs($this->userWith(['finance' => ['view', 'delete'], 'coaches' => ['view']]))->delete(route('coaches.adjustments.destroy', [$coach, $adjustment]))->assertRedirect();

        $this->assertSame(0, CoachAdjustment::count());
    }

    #[Test]
    public function more_than_two_decimals_are_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('coaches.adjustments.store', $this->paidCoach()), ['date' => '2026-11-20', 'amount' => '10.005', 'reason' => 'x'])
            ->assertSessionHasErrors('amount');
        $this->assertSame(0, CoachAdjustment::count());
    }

    #[Test]
    public function deleting_a_deduction_gives_the_sessions_their_unpaid_status_back(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = $this->paidCoach();
        $session = $this->training($this->category(), '2026-11-10', ['state' => \App\Enums\SessionState::Held]);
        $line = $this->line($session, $coach, ['presence' => 'present', 'rate' => '1000']);
        $deduction = $this->adjustment($coach, '2026-11-20', '-1000', 'Fine');
        $ledger = fn () => app(CoachLedger::class)->build($coach->fresh());
        $this->assertSame(CoachLedger::PAID, $ledger()['statuses']['s'.$line->id]);

        $this->actingAs($admin)->delete(route('coaches.adjustments.destroy', [$coach, $deduction]))->assertRedirect();

        $this->assertSame(CoachLedger::UNPAID, $ledger()['statuses']['s'.$line->id]);
        $this->assertSame('1000.00', $ledger()['totals']['balance']);
    }
}
