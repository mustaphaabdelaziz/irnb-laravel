<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachRole;
use App\Models\Coach;
use App\Models\SessionCoach;
use App\Services\Attendance\GenerationMarks;
use App\Services\Attendance\SessionGenerator;
use App\Services\Coaches\SlotCoaches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SlotCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function generated_sessions_take_the_active_slot_coaches_unanswered(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 1); // Mondays
        [$head, $assistant, $gone] = [$this->paidCoach(), $this->coach(), $this->coach(['is_active' => false])];
        $slot->coaches()->attach([
            $head->id => ['role' => 'head', 'rate' => '2000'],
            $assistant->id => ['role' => 'assistant', 'rate' => null],
            $gone->id => ['role' => 'assistant', 'rate' => null],
        ]);

        app(SessionGenerator::class)->forMonth($u15->id, 2026, 10); // 5, 12, 19, 26 October

        $lines = SessionCoach::all();
        $this->assertCount(8, $lines);
        $this->assertEqualsCanonicalizing([$head->id, $assistant->id], $lines->pluck('coach_id')->unique()->values()->all());
        $this->assertTrue($lines->every(fn (SessionCoach $l) => $l->presence === null && $l->rate === null));
        $this->assertSame(CoachRole::Assistant, $lines->firstWhere('coach_id', $assistant->id)->role);
    }

    #[Test]
    public function the_generator_never_touches_sessions_that_already_exist(): void
    {
        $u15 = $this->category();
        $slot = $this->slot($u15, 1);
        app(SessionGenerator::class)->forMonth($u15->id, 2026, 10);

        $slot->coaches()->attach($this->coach()->id, ['role' => 'head']);
        GenerationMarks::forgetCategories($u15->id);
        app(SessionGenerator::class)->forMonth($u15->id, 2026, 10);

        $this->assertSame(0, SessionCoach::count());
    }

    #[Test]
    public function the_range_generation_copies_slot_coaches_too(): void
    {
        $u15 = $this->category();
        $this->slot($u15, 3)->coaches()->attach($this->coach()->id, ['role' => 'head']); // Wednesdays

        app(SessionGenerator::class)->forRange('2026-10-01', '2026-11-30');

        $this->assertSame(\App\Models\TrainingSession::count(), SessionCoach::count());
        $this->assertGreaterThan(0, SessionCoach::count());
    }

    #[Test]
    public function saving_slot_coaches_updates_only_future_sessions_nobody_answered(): void
    {
        $this->travelTo('2026-10-14 10:00');
        $u15 = $this->category();
        $slot = $this->slot($u15, 1);
        [$old, $new] = [$this->coach(), $this->coach()];
        $past = $this->training($u15, '2026-10-12', ['schedule_id' => $slot->id]);
        $future = $this->training($u15, '2026-10-19', ['schedule_id' => $slot->id]);
        $answered = $this->training($u15, '2026-10-14', ['schedule_id' => $slot->id, 'start_time' => '10:00', 'end_time' => '11:00']);
        $this->line($past, $old);
        $this->line($future, $old);
        $this->line($answered, $old, ['presence' => 'absent']);

        app(SlotCoaches::class)->save($slot, [['coach_id' => $new->id, 'role' => 'head', 'rate' => null]], true);

        $this->assertSame([$old->id], $past->coachLines()->pluck('coach_id')->all());
        $this->assertSame([$new->id], $future->coachLines()->pluck('coach_id')->all());
        $this->assertSame([$old->id], $answered->coachLines()->pluck('coach_id')->all());
        $this->assertSame([$new->id], $slot->coaches()->pluck('coaches.id')->all());
    }

    #[Test]
    public function without_finance_edit_the_sent_prices_are_ignored(): void
    {
        $slot = $this->slot($this->category(), 1);
        [$kept, $added] = [$this->paidCoach(), $this->paidCoach()];
        $slot->coaches()->attach($kept->id, ['role' => 'head', 'rate' => '1800']);

        app(SlotCoaches::class)->save($slot, [
            ['coach_id' => $kept->id, 'role' => 'head', 'rate' => '9999'],
            ['coach_id' => $added->id, 'role' => 'assistant', 'rate' => '9999'],
        ], false);

        $rates = $slot->coaches()->get()->mapWithKeys(fn (Coach $c) => [$c->id => $c->pivot->rate]);
        $this->assertEquals(1800, (float) $rates[$kept->id]);
        $this->assertNull($rates[$added->id]);
    }

    #[Test]
    public function with_finance_edit_a_blank_price_means_the_coach_price(): void
    {
        $slot = $this->slot($this->category(), 1);
        $coach = $this->paidCoach();

        app(SlotCoaches::class)->save($slot, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '']], true);
        $this->assertNull($slot->coaches()->sole()->pivot->rate);

        app(SlotCoaches::class)->save($slot, [['coach_id' => $coach->id, 'role' => 'head', 'rate' => '2500']], true);
        $this->assertEquals(2500, (float) $slot->coaches()->sole()->pivot->rate);
    }
}
