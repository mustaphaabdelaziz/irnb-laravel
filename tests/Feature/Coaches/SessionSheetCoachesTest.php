<?php

namespace Tests\Feature\Coaches;

use App\Models\TrainingSession;
use App\Services\Pdf\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AttendanceFixtures;
use Tests\Support\CoachPresenceFixtures;
use Tests\TestCase;

class SessionSheetCoachesTest extends TestCase
{
    use AttendanceFixtures, CoachPresenceFixtures, RefreshDatabase;

    private function sheetHtml(TrainingSession $session): string
    {
        $seen = new \ArrayObject;
        $this->mock(PdfService::class, function (MockInterface $mock) use ($seen) {
            $mock->shouldReceive('stream')->once()->andReturnUsing(function (string $html) use ($seen) {
                $seen['html'] = $html;

                return response('pdf');
            });
        });
        $this->actingAs($this->admin())->get(route('attendance.sheets.session', $session))->assertOk();

        return $seen['html'];
    }

    #[Test]
    public function the_session_sheet_prints_the_coach_lines(): void
    {
        $u15 = $this->category();
        $withLines = $this->training($u15, '2026-10-05', ['coach' => 'Old name']);
        $this->line($withLines, $this->coach(['name' => 'Karim']), ['role' => 'assistant']);
        $this->line($withLines, $this->coach(['name' => 'Walid']));
        $this->line($withLines, $this->coach(['name' => 'Absent One']), ['presence' => 'absent']);
        $html = $this->sheetHtml($withLines);
        $this->assertStringContainsString('Walid, Karim', $html);
        $this->assertStringNotContainsString('Absent One', $html);
        $this->assertStringNotContainsString('Old name', $html);
    }

    #[Test]
    public function the_session_sheet_falls_back_to_the_typed_name_without_lines(): void
    {
        $typedOnly = $this->training($this->category(), '2026-10-06', ['coach' => 'Typed Coach']);

        $this->assertStringContainsString('Typed Coach', $this->sheetHtml($typedOnly));
    }
}
