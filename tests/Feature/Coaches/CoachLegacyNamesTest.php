<?php

namespace Tests\Feature\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\CoachNameLink;
use App\Models\SessionCoach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachLegacyNamesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function sessionsTypedBy(): array
    {
        $u15 = $this->category();

        return [
            'held1' => $this->training($u15, '2026-09-07', ['state' => SessionState::Held, 'coach' => 'Walid']),
            'held2' => $this->training($u15, '2026-09-14', ['state' => SessionState::Held, 'coach' => ' Walid ']),
            'planned' => $this->training($u15, '2026-09-21', ['coach' => 'Walid']),
            'other' => $this->training($u15, '2026-09-08', ['state' => SessionState::Held, 'coach' => 'Karim']),
        ];
    }

    #[Test]
    public function the_tool_lists_each_typed_name_of_held_sessions(): void
    {
        $this->sessionsTypedBy();

        $this->actingAs($this->admin())->get(route('coaches.legacy-names.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Coaches/LegacyNames')
                ->has('names', 2)
                ->where('names.0.name', 'Walid')
                ->where('names.0.sessions', 2)
                ->where('names.0.first', '2026-09-07')
                ->where('names.0.last', '2026-09-14')
                ->where('names.0.handled', false)
                ->where('names.1.name', 'Karim'));
    }

    #[Test]
    public function linking_makes_present_lines_on_held_sessions_once(): void
    {
        $s = $this->sessionsTypedBy();
        $walid = $this->paidCoach('1500');
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $walid->id, 'rate' => '1200'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'flash.coach_name_linked');

        $lines = SessionCoach::orderBy('training_session_id')->get();
        $this->assertSame([$s['held1']->id, $s['held2']->id], $lines->pluck('training_session_id')->all());
        $this->assertTrue($lines->every(fn (SessionCoach $l) => $l->presence === CoachPresence::Present && $l->rate === '1200.00'));
        $this->assertSame(2, CoachNameLink::where('name', 'Walid')->value('sessions_linked'));

        // Again with the same coach: nothing new.
        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $walid->id])->assertSessionHasNoErrors();
        $this->assertSame(2, SessionCoach::count());

        // Another coach or a skip for a handled name: refused.
        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $this->coach()->id])
            ->assertSessionHasErrors(['name' => 'coach.legacy.already_handled']);
        $this->actingAs($admin)->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => null])
            ->assertSessionHasErrors(['name' => 'coach.legacy.already_handled']);
    }

    #[Test]
    public function linking_skips_held_sessions_that_already_have_coach_lines(): void
    {
        $s = $this->sessionsTypedBy();
        $byHand = $this->coach();
        $this->line($s['held2'], $byHand, ['presence' => 'present', 'rate' => '0']);
        $walid = $this->coach();

        $this->actingAs($this->admin())->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $walid->id])
            ->assertSessionHasNoErrors();

        $this->assertSame([$s['held1']->id], SessionCoach::where('coach_id', $walid->id)->pluck('training_session_id')->all());
        $this->assertSame([$byHand->id], SessionCoach::where('training_session_id', $s['held2']->id)->pluck('coach_id')->all());
        $this->assertSame(1, CoachNameLink::where('name', 'Walid')->value('sessions_linked'));

        // The list still counts every held session with the name.
        $this->actingAs($this->admin())->get(route('coaches.legacy-names.index'))
            ->assertInertia(fn (Assert $page) => $page->where('names.1.name', 'Walid')->where('names.1.sessions', 2));
    }

    #[Test]
    public function names_differing_by_case_or_hamza_are_separate_names(): void
    {
        $u15 = $this->category();
        $sessions = [];
        foreach (['Walid', 'walid', 'أحمد', 'احمد'] as $i => $name) {
            $sessions[$name] = $this->training($u15, '2026-09-0'.($i + 1), ['state' => SessionState::Held, 'coach' => $name]);
        }
        [$walid, $ahmed] = [$this->coach(), $this->coach()];
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('coaches.legacy-names.index'))->assertInertia(fn (Assert $page) => $page->has('names', 4));

        $post = fn (string $name, ?int $coachId) => $this->actingAs($admin)
            ->post(route('coaches.legacy-names.store'), ['name' => $name, 'coach_id' => $coachId])->assertSessionHasNoErrors();
        $post('Walid', $walid->id);
        $post('walid', null);
        $post('احمد', $ahmed->id);
        $post('أحمد', null);

        $this->assertSame(4, CoachNameLink::count());
        $this->assertSame([$sessions['Walid']->id], SessionCoach::where('coach_id', $walid->id)->pluck('training_session_id')->all());
        $this->assertSame([$sessions['احمد']->id], SessionCoach::where('coach_id', $ahmed->id)->pluck('training_session_id')->all());
        $this->assertSame(2, SessionCoach::count());

        $this->actingAs($admin)->get(route('coaches.legacy-names.index'))->assertInertia(fn (Assert $page) => $page
            ->where('names', fn ($names) => collect($names)->mapWithKeys(fn ($n) => [$n['name'] => [$n['handled'], $n['skipped']]])->all()
                === ['Walid' => [true, false], 'walid' => [true, true], 'أحمد' => [true, true], 'احمد' => [true, false]]));
    }

    #[Test]
    public function a_volunteer_and_a_user_without_finance_edit_link_at_zero(): void
    {
        $this->sessionsTypedBy();
        $volunteer = $this->coach();
        $paid = $this->paidCoach();

        $this->actingAs($this->admin())->post(route('coaches.legacy-names.store'), ['name' => 'Karim', 'coach_id' => $volunteer->id, 'rate' => '900']);
        $this->assertSame('0.00', SessionCoach::where('coach_id', $volunteer->id)->sole()->rate);

        $this->actingAs($this->userWith(['coaches' => ['view', 'add']]))
            ->post(route('coaches.legacy-names.store'), ['name' => 'Walid', 'coach_id' => $paid->id, 'rate' => '900'])->assertSessionHasNoErrors();
        $this->assertSame(['0.00'], SessionCoach::where('coach_id', $paid->id)->distinct()->pluck('rate')->all());
    }

    #[Test]
    public function skipping_records_the_name_without_lines_and_needs_the_add_right(): void
    {
        $this->sessionsTypedBy();

        $this->actingAs($this->userWith(['coaches' => ['view']]))
            ->post(route('coaches.legacy-names.store'), ['name' => 'Karim', 'coach_id' => null])->assertForbidden();

        $this->actingAs($this->admin())->post(route('coaches.legacy-names.store'), ['name' => 'Karim', 'coach_id' => null])
            ->assertSessionHas('success', 'flash.coach_name_skipped');
        $this->assertSame(0, SessionCoach::count());

        $this->actingAs($this->admin())->get(route('coaches.legacy-names.index'))
            ->assertInertia(fn (Assert $page) => $page->where('names.1.name', 'Karim')->where('names.1.handled', true)->where('names.1.skipped', true));
    }
}
