<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachMoneyFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachFeesSummaryTest extends TestCase
{
    use AttendanceFixtures, CoachMoneyFixtures, CoachPresenceFixtures, RefreshDatabase;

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

    #[Test]
    public function each_paid_coach_gets_a_row_with_totals(): void
    {
        $u15 = $this->category();
        $karim = $this->paidCoach('1000', ['name' => 'Karim']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-11-12', ['state' => SessionState::Held]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $this->expensePayment($karim, '2026-11-20', '1500', '10');
        $this->adjustment($karim, '2026-11-25', '-100');
        $walid = $this->paidCoach('800', ['name' => 'Walid']);
        $this->line($this->training($u15, '2026-11-11', ['state' => SessionState::Held]), $walid, ['presence' => 'present', 'rate' => '800']);
        $this->paidCoach('900', ['name' => 'Idle']);
        $this->coach(['name' => 'Volunteer']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 2)
                ->where('rows.data.0.name', 'Karim')
                ->where('rows.data.0.sessions', 2)
                ->where('rows.data.0.earned', 2000)
                ->where('rows.data.0.deductions', 100)
                ->where('rows.data.0.paid_gross', 1500)
                ->where('rows.data.0.withheld', 150)
                ->where('rows.data.0.net_paid', 1350)
                ->where('rows.data.0.balance', 400)
                ->where('rows.data.1.name', 'Walid')
                ->where('rows.data.1.balance', 800)
                ->where('totals.earned', 2800)
                ->where('totals.balance', 1200));
    }

    #[Test]
    public function the_branch_filter_lists_only_that_branch_coaches(): void
    {
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $u15 = $this->category();
        $karim = $this->paidCoach('1000', ['name' => 'Karim']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held, 'branch_id' => $swim->id]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $walid = $this->paidCoach('800', ['name' => 'Walid']);
        $this->line($this->training($u15, '2026-11-11', ['state' => SessionState::Held]), $walid, ['presence' => 'present', 'rate' => '800']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30', 'branch_id' => $swim->id]))
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 1)->where('rows.data.0.name', 'Karim'));
    }

    #[Test]
    public function the_note_is_the_i18n_key_only_with_a_branch_filter(): void
    {
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('reports.view', ['finance', 'coach_fees', 'branch_id' => $swim->id]))
            ->assertInertia(fn (Assert $page) => $page->where('note', 'reports.finance.coach_fees.branch_note'));
        $this->actingAs($admin)->get(route('reports.view', ['finance', 'coach_fees']))
            ->assertInertia(fn (Assert $page) => $page->where('note', null));
    }

    #[Test]
    public function a_slot_starting_after_the_range_does_not_list_the_coach(): void
    {
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $u15 = $this->category();
        $late = $this->paidCoach('1000', ['name' => 'Late']);
        $this->adjustment($late, '2026-11-05', '50');
        $late->schedules()->attach($this->slot($u15, 2, ['branch_id' => $swim->id, 'valid_from' => '2026-12-01'])->id, ['role' => 'head']);
        $running = $this->paidCoach('1000', ['name' => 'Running']);
        $this->adjustment($running, '2026-11-05', '50');
        $running->schedules()->attach($this->slot($u15, 3, ['branch_id' => $swim->id, 'valid_from' => '2026-09-01'])->id, ['role' => 'head']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30', 'branch_id' => $swim->id]))
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 1)->where('rows.data.0.name', 'Running'));
    }

    #[Test]
    public function a_coach_with_only_a_pending_payment_and_no_balance_gets_no_row(): void
    {
        $quiet = $this->paidCoach('1000', ['name' => 'Quiet']);
        $this->orderPayment($quiet, '2026-11-10', '500', 'approved');
        $this->orderPayment($this->paidCoach('1000', ['name' => 'Paid']), '2026-11-10', '500', 'paid');

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 1)->where('rows.data.0.name', 'Paid'));
    }

    #[Test]
    public function a_volunteer_with_a_present_line_is_not_listed(): void
    {
        $u15 = $this->category();
        $volunteer = $this->coach(['name' => 'Volunteer']);
        $this->line($this->training($u15, '2026-11-10', ['state' => SessionState::Held]), $volunteer, ['presence' => 'present', 'rate' => '1000']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees', 'from' => '2026-11-01', 'to' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page->has('rows.data', 0));
    }

    #[Test]
    public function without_dates_the_current_season_applies(): void
    {
        $u15 = $this->category();
        $karim = $this->paidCoach('1000', ['name' => 'Karim']);
        $this->line($this->training($u15, '2026-10-05', ['state' => SessionState::Held]), $karim, ['presence' => 'present', 'rate' => '1000']);
        $this->line($this->training($u15, '2026-08-01', ['state' => SessionState::Held]), $karim, ['presence' => 'present', 'rate' => '1000']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('reports.view', ['finance', 'coach_fees']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.sessions', 1)
                ->where('rows.data.0.earned', 1000)
                ->where('rows.data.0.balance', 2000));
    }

    #[Test]
    public function the_report_needs_finance_view(): void
    {
        $this->actingAs($this->userWith(['coaches' => ['view'], 'reports' => ['view']]))
            ->get(route('reports.view', ['finance', 'coach_fees']))->assertForbidden();
    }
}
