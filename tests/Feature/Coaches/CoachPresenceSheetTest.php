<?php

namespace Tests\Feature\Coaches;

use App\Enums\SessionState;
use App\Models\Branch;
use App\Services\Coaches\CoachPresenceSheet;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class CoachPresenceSheetTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    #[Test]
    public function the_sheet_has_a_code_per_day_and_totals_per_coach(): void
    {
        $u15 = $this->category();
        $walid = $this->coach(['name' => 'Walid']);
        $karim = $this->coach(['name' => 'Karim']);
        $held = fn (string $date, array $extra = []) => $this->training($u15, $date, $extra + ['state' => SessionState::Held]);

        $this->line($held('2026-10-05'), $walid, ['presence' => 'present', 'rate' => '0']);
        $usual = $this->line($s = $held('2026-10-06'), $walid, ['presence' => 'absent']);
        $this->line($s, $karim, ['presence' => 'present', 'rate' => '0', 'replaces_id' => $usual->id]);
        $this->line($this->training($u15, '2026-10-07', ['state' => SessionState::Cancelled]), $walid);
        $this->line($this->training($u15, '2026-10-08'), $walid);
        $this->line($held('2026-10-09'), $walid, ['presence' => 'present', 'rate' => '0']);
        $this->line($held('2026-10-09', ['start_time' => '09:00', 'end_time' => '10:00']), $walid, ['presence' => 'absent']);
        $this->line($held('2026-11-02'), $walid, ['presence' => 'present', 'rate' => '0']); // other month

        $sheet = app(CoachPresenceSheet::class)->build('2026-10', null);

        $this->assertCount(31, $sheet['days']);
        $this->assertSame(['Karim', 'Walid'], array_column($sheet['rows'], 'name'));
        [$k, $w] = $sheet['rows'];
        $this->assertSame([6 => 'R'], $k['cells']);
        $this->assertSame([1, 0, 1], [$k['present'], $k['absent'], $k['replacements']]);
        $this->assertSame([5 => 'P', 6 => 'A', 7 => '—', 8 => '?', 9 => 'A/P'], $w['cells']);
        $this->assertSame([2, 2, 0], [$w['present'], $w['absent'], $w['replacements']]);
    }

    #[Test]
    public function the_sheet_keeps_to_one_branch_when_asked(): void
    {
        $u15 = $this->category();
        $swim = Branch::create(['name' => 'Swimming', 'code' => 'SW']);
        $foot = Branch::create(['name' => 'Football', 'code' => 'FB']);
        $coach = $this->coach(['name' => 'Walid']);
        $this->line($this->training($u15, '2026-10-05', ['branch_id' => $swim->id, 'state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '0']);
        $this->line($this->training($u15, '2026-10-06', ['branch_id' => $foot->id, 'state' => SessionState::Held]), $coach, ['presence' => 'present', 'rate' => '0']);

        $this->assertSame([5 => 'P'], app(CoachPresenceSheet::class)->build('2026-10', $swim->id)['rows'][0]['cells']);
    }

    #[Test]
    public function the_pdf_needs_the_coaches_right_and_prints_the_names(): void
    {
        $u15 = $this->category();
        $this->line($this->training($u15, '2026-10-05', ['state' => SessionState::Held]), $this->coach(['name' => 'Walid']), ['presence' => 'present', 'rate' => '0']);

        $this->actingAs($this->userWith(['attendance' => ['view']]))->get(route('coaches.presence-sheet', ['month' => '2026-10']))->assertForbidden();

        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html, string $filename) use ($seen) {
                $seen['html'] = $html;
                $seen['file'] = $filename;

                return response('pdf');
            });
        });
        $this->actingAs($this->userWith(['coaches' => ['view']]))->get(route('coaches.presence-sheet', ['month' => '2026-10']))->assertOk();

        $this->assertStringContainsString('Walid', $seen['html']);
        $this->assertSame('coach-presence-2026-10.pdf', $seen['file']);
    }
}
