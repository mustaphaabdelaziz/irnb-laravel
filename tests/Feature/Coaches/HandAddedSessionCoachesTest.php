<?php

namespace Tests\Feature\Coaches;

use App\Models\SessionCoach;
use App\Models\TrainingSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class HandAddedSessionCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    private function store(array $coaches)
    {
        return $this->actingAs($this->admin())->post(route('attendance.sessions.store'), [
            'category_id' => $this->category()->id, 'kind' => 'extra', 'date' => '2026-10-10', 'start_time' => '09:00', 'end_time' => '10:30',
            'coaches' => $coaches,
        ]);
    }

    #[Test]
    public function an_extra_session_is_created_with_its_coaches_unanswered(): void
    {
        [$head, $assistant] = [$this->coach(), $this->coach()];

        $this->store([['coach_id' => $head->id, 'role' => 'head'], ['coach_id' => $assistant->id, 'role' => 'assistant']])
            ->assertSessionHasNoErrors();

        $lines = TrainingSession::sole()->coachLines()->orderBy('coach_id')->get();
        $this->assertSame([$head->id, $assistant->id], $lines->pluck('coach_id')->all());
        $this->assertSame(['head', 'assistant'], $lines->map(fn (SessionCoach $l) => $l->role->value)->all());
        $this->assertTrue($lines->every(fn (SessionCoach $l) => $l->presence === null));
    }

    #[Test]
    public function an_inactive_coach_cannot_be_picked(): void
    {
        $this->store([['coach_id' => $this->coach(['is_active' => false])->id, 'role' => 'head']])
            ->assertSessionHasErrors('coaches.0.coach_id');
        $this->assertSame(0, TrainingSession::count());
    }

    #[Test]
    public function the_calendar_sends_coach_options_only_when_asked(): void
    {
        $this->coach(['name' => 'Walid']);
        $this->coach(['is_active' => false]);
        $user = $this->admin();
        $page = $this->actingAs($user)->get(route('attendance.index'))->viewData('page');
        $this->assertArrayNotHasKey('coachOptions', $page['props']);

        $props = $this->actingAs($user)->get(route('attendance.index'), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $page['version'],
            'X-Inertia-Partial-Component' => 'Attendance/Index',
            'X-Inertia-Partial-Data' => 'coachOptions',
        ])->assertOk()->json('props');

        $this->assertSame(['Walid'], array_column($props['coachOptions'], 'label'));
    }
}
