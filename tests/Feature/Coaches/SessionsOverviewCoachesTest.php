<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionsOverviewCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function report(array $query = []): array
    {
        $props = [];
        $this->actingAs($this->admin())->get(route('reports.view', ['attendance', 'sessions', 'from' => '2026-10-01', ...$query]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    #[Test]
    public function the_coach_filter_column_and_chart_read_the_coach_lines(): void
    {
        $u15 = $this->category();
        $walid = $this->coach(['name' => 'Walid']);
        $absent = $this->coach(['name' => 'Absent One']);
        $withLine = $this->training($u15, '2026-10-05', ['state' => SessionState::Held]);
        $this->line($withLine, $walid, ['presence' => 'present', 'rate' => '0']);
        $this->line($withLine, $absent, ['presence' => 'absent']);
        $this->training($u15, '2026-10-06', ['state' => SessionState::Held, 'coach' => 'Karim']);
        $linked = $this->training($u15, '2026-10-07', ['state' => SessionState::Held, 'coach' => 'Walid typed']);
        $this->line($linked, $walid, ['presence' => 'present', 'rate' => '0']);

        $all = $this->report();
        $this->assertSame(3, $all['rows']['total']);
        $this->assertSame(
            ['2026-10-05' => 'Walid', '2026-10-06' => 'Karim', '2026-10-07' => 'Walid'],
            collect($all['rows']['data'])->pluck('coach', 'date')->sortKeys()->all(),
        );
        $chart = collect($all['charts'][0]['stats'])->pluck('count', 'label')->all();
        $this->assertSame(['Walid' => 2, 'Karim' => 1], $chart);

        $this->assertSame(2, $this->report(['coach' => ['c'.$walid->id]])['rows']['total']);
        $this->assertSame(1, $this->report(['coach' => ['n:Karim']])['rows']['total']);
    }
}
