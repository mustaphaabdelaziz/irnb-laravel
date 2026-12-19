<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The print buttons are plain links opening the PDF in a new tab (they work
 * in the desktop shell and never call a global from the template). The grid
 * and the session page list them in their print menu (MenuButton items).
 */
class AttendanceSheetLinksTest extends TestCase
{
    public static function pages(): array
    {
        return [
            'calendar' => ['Attendance/Index.vue', "route('attendance.sheets.month'", false, false],
            'grid' => ['Attendance/Grid.vue', "route('attendance.sheets.month'", true, true],
            'session' => ['Attendance/Session.vue', "route('attendance.sheets.session'", true, true],
        ];
    }

    #[Test]
    #[DataProvider('pages')]
    public function the_page_links_to_its_sheet_in_a_new_tab(string $file, string $route, bool $withMarks, bool $inMenu): void
    {
        $source = (string) file_get_contents(resource_path("js/Pages/{$file}"));

        $this->assertStringContainsString($route, $source);
        $link = fn (string $href): string => $inMenu
            ? '/href: '.$href.'\.value, target: \'_blank\'/'
            : AttendanceFollowupLinksTest::newTabLink(':href="'.$href.'" target="_blank"');
        $this->assertMatchesRegularExpression($link('sheetHref'), $source);
        $this->assertSame($withMarks, (bool) preg_match($link('filledSheetHref'), $source));
        $this->assertStringNotContainsString('@click="window', $source);
        if ($inMenu) {
            $this->assertStringContainsString(':items="printItems"', $source);
        }
    }
}
