<?php

namespace Tests\Feature\Coaches;

use App\Models\TrainingSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class ScheduleCoachesHttpTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function payload(int $categoryId, array $coaches): array
    {
        return ['category_id' => $categoryId, 'weekday' => 2, 'start_time' => '18:00', 'end_time' => '19:30', 'valid_from' => '2026-09-01', 'coaches' => $coaches];
    }

    #[Test]
    public function several_ticked_days_add_one_line_per_day_with_the_same_coaches(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach();
        $payload = ['weekdays' => [5, 1, 3]] + $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '1500']]);
        unset($payload['weekday']);

        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit'], 'finance' => ['view', 'edit']]))
            ->post(route('attendance.schedules.store'), $payload)
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.training_schedule_saved');

        $lines = TrainingSchedule::orderBy('weekday')->get();
        $this->assertSame([1, 3, 5], $lines->pluck('weekday')->map(fn ($d) => (int) $d)->all());
        foreach ($lines as $line) {
            $this->assertSame('18:00', $line->start_time);
            $this->assertEquals(1500, (float) $line->coaches()->sole()->pivot->rate);
        }
    }

    #[Test]
    public function no_ticked_day_is_refused(): void
    {
        $u15 = $this->category();
        $payload = ['weekdays' => []] + $this->payload($u15->id, []);
        unset($payload['weekday']);

        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit']]))
            ->post(route('attendance.schedules.store'), $payload)
            ->assertSessionHasErrors(['weekdays' => 'att.error.weekday_required']);
        $this->assertSame(0, TrainingSchedule::count());
    }

    #[Test]
    public function editing_a_line_with_more_days_keeps_its_day_and_copies_it_to_the_others(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach();
        $finance = $this->userWith(['attendance' => ['view', 'add', 'edit'], 'finance' => ['view', 'edit']]);
        $this->actingAs($finance)->post(route('attendance.schedules.store'),
            $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '900']]))->assertSessionHasNoErrors();
        $slot = TrainingSchedule::sole(); // Tuesday

        // A user without Finance ticks Monday too: the new line still copies the saved price.
        $payload = ['weekdays' => [1, 2], 'start_time' => '17:00', 'end_time' => '18:30'] + $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '']]);
        unset($payload['weekday']);
        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit']]))
            ->put(route('attendance.schedules.update', $slot), $payload)->assertSessionHasNoErrors();

        $this->assertSame(2, (int) $slot->fresh()->weekday);
        $this->assertSame('17:00', $slot->fresh()->start_time);
        $new = TrainingSchedule::whereKeyNot($slot->id)->sole();
        $this->assertSame(1, (int) $new->weekday);
        $this->assertSame('17:00', $new->start_time);
        $this->assertEquals(900, (float) $new->coaches()->sole()->pivot->rate);

        // Unticking its own day moves the line to the first ticked one.
        $payload['weekdays'] = [4];
        $this->actingAs($finance)->put(route('attendance.schedules.update', $slot), $payload)->assertSessionHasNoErrors();
        $this->assertSame(4, (int) $slot->fresh()->weekday);
        $this->assertSame(2, TrainingSchedule::count());
    }

    #[Test]
    public function the_weekly_plan_saves_coaches_and_prices_only_for_finance_editors(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach();
        $payload = $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '2200']]);

        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit']]))
            ->post(route('attendance.schedules.store'), $payload)->assertSessionHasNoErrors();
        $slot = TrainingSchedule::sole();
        $this->assertNull($slot->coaches()->sole()->pivot->rate);

        $this->actingAs($this->userWith(['attendance' => ['view', 'add', 'edit'], 'finance' => ['view', 'edit']]))
            ->put(route('attendance.schedules.update', $slot), $payload)->assertSessionHasNoErrors();
        $this->assertEquals(2200, (float) $slot->coaches()->sole()->pivot->rate);
    }

    #[Test]
    public function a_new_inactive_coach_is_refused_but_one_already_on_the_slot_stays(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 2);
        $kept = $this->coach();
        $slot->coaches()->attach($kept->id, ['role' => 'head']);
        $kept->update(['is_active' => false]);
        $inactive = $this->coach(['is_active' => false]);
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('attendance.schedules.update', $slot), $this->payload($u15->id, [
            ['coach_id' => $kept->id, 'role' => 'head'], ['coach_id' => $inactive->id, 'role' => 'assistant'],
        ]))->assertSessionHasErrors(['coaches' => 'att.error.coach_inactive']);

        $this->actingAs($admin)->put(route('attendance.schedules.update', $slot), $this->payload($u15->id, [
            ['coach_id' => $kept->id, 'role' => 'assistant'],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('assistant', $slot->coaches()->sole()->pivot->role);
    }

    #[Test]
    public function an_update_without_coaches_leaves_them(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 2);
        $slot->coaches()->attach($this->coach()->id, ['role' => 'head']);
        $payload = $this->payload($u15->id, []);
        unset($payload['coaches']);

        $this->actingAs($this->admin())->put(route('attendance.schedules.update', $slot), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, $slot->coaches()->count());
    }

    #[Test]
    public function the_settings_page_lists_slot_coaches_and_hides_prices_without_finance(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach();
        $this->slot($u15, 2)->coaches()->attach($coach->id, ['role' => 'head', 'rate' => '1700']);
        $this->coach(['is_active' => false]); // not offered

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit']]))->get(route('attendance.settings'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Attendance/Settings')
                ->where('schedules.0.coaches.0.coach_id', $coach->id)
                ->where('schedules.0.coaches.0.role', 'head')
                ->missing('schedules.0.coaches.0.rate')
                ->has('coachOptions', 1)
                ->where('canSeeMoney', false));

        $this->actingAs($this->userWith(['attendance' => ['view', 'edit'], 'finance' => ['view']]))->get(route('attendance.settings'))
            ->assertInertia(fn (Assert $page) => $page->where('schedules.0.coaches.0.rate', '1700.00')
                ->where('canSeeMoney', true)->where('canEditMoney', false));
    }

    #[Test]
    public function an_invalid_role_or_negative_rate_is_refused(): void
    {
        $u15 = $this->category();
        $coach = $this->coach();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('attendance.schedules.store'), $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'boss']]))
            ->assertSessionHasErrors('coaches.0.role');
        $this->actingAs($admin)->post(route('attendance.schedules.store'), $this->payload($u15->id, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '-5']]))
            ->assertSessionHasErrors('coaches.0.rate');
        $this->assertSame(0, TrainingSchedule::count());
    }
}
