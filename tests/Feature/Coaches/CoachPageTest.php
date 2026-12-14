<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPageTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-10-20 12:00');
    }

    #[Test]
    public function the_coach_page_lists_the_sessions_of_the_range_and_what_counts(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach('1500');
        $usual = $this->coach(['name' => 'Usual']);
        $held = $this->training($u15, '2026-10-05', ['state' => SessionState::Held]);
        $absent = $this->training($u15, '2026-10-12', ['state' => SessionState::Held]);
        $standIn = $this->training($u15, '2026-10-13', ['state' => SessionState::Held]);
        $open = $this->training($u15, '2026-10-14');
        $outside = $this->training($u15, '2026-08-01', ['state' => SessionState::Held]);
        $future = $this->training($u15, '2026-10-27'); // in range, not yet due: not "not answered"
        $this->line($future, $coach);
        $this->line($held, $coach, ['presence' => 'present', 'rate' => '1500']);
        $this->line($absent, $coach, ['presence' => 'absent']);
        $replaced = $this->line($standIn, $usual, ['presence' => 'absent']);
        $this->line($standIn, $coach, ['presence' => 'present', 'rate' => '1500', 'replaces_id' => $replaced->id]);
        $this->line($open, $coach);
        $this->line($outside, $coach, ['presence' => 'present', 'rate' => '1500']);

        $this->actingAs($this->userWith(['coaches' => ['view']]))
            ->get(route('coaches.show', ['coach' => $coach->id, 'from' => '2026-10-01', 'to' => '2026-10-31']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/Show')
                ->has('sessions', 5)
                ->where('sessions.0.session_id', $held->id)
                ->where('sessions.0.counted', true)
                ->missing('sessions.0.rate')
                ->where('sessions.2.replaces', 'Usual')
                ->where('totals', ['counted' => 2, 'absent' => 1, 'replacements' => 1, 'unanswered' => 1])
                ->has('unanswered', 1)
                ->where('unanswered.0.session_id', $open->id)
                ->where('canSeeMoney', false));
    }

    #[Test]
    public function with_finance_view_the_page_shows_prices_and_the_slots(): void
    {
        $u15 = $this->category();
        $coach = $this->paidCoach('1500');
        $this->slot($u15, 2)->coaches()->attach($coach->id, ['role' => 'assistant', 'rate' => '1700']);
        $this->slot($u15, 4, ['valid_to' => '2026-09-30'])->coaches()->attach($coach->id, ['role' => 'head']); // ended
        $this->line($this->training($u15, '2026-10-05', ['state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '1700']);

        $this->actingAs($this->userWith(['coaches' => ['view'], 'finance' => ['view']]))
            ->get(route('coaches.show', $coach))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sessions.0.rate', '1700.00')
                ->has('slots', 1)
                ->where('slots.0.weekday', 2)
                ->where('slots.0.role', 'assistant')
                ->where('slots.0.rate', '1700.00')
                ->where('canSeeMoney', true));
    }

    #[Test]
    public function the_coach_page_needs_the_coaches_right(): void
    {
        $this->actingAs($this->userWith(['attendance' => ['view']]))->get(route('coaches.show', $this->coach()))->assertForbidden();
    }
}
