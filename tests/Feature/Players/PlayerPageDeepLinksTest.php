<?php

namespace Tests\Feature\Players;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Spec 2026-12-20 §4: links into the player page open the tab of their context. */
class PlayerPageDeepLinksTest extends TestCase
{
    public static function links(): array
    {
        return [
            ['Pages/Attendance/Alerts.vue', 'attendance'],
            ['Pages/Attendance/Injuries.vue', 'attendance'],
            ['Pages/Attendance/Partials/StatsPlayerTable.vue', 'attendance'],
            ['Pages/Attendance/Partials/StatsRanking.vue', 'attendance'],
            ['Pages/Attendance/Ranking.vue', 'attendance'],
            ['Pages/Dashboard/Partials/AttendanceCard.vue', 'attendance'],
            ['Pages/Games/Stats.vue', 'attendance'],
            ['Components/Competitions/StatsLeaders.vue', 'attendance'],
            ['Pages/Subscriptions/ManualDebts.vue', 'money'],
            ['Pages/Subscriptions/Show.vue', 'money'],
            ['Pages/Transactions/Index.vue', 'money'],
            ['Pages/Transactions/Partials/TransactionForm.vue', 'money'],
            ['Pages/Transactions/Show.vue', 'money'],
            ['Pages/Equipment/History.vue', 'equipment'],
            ['Pages/Equipment/Out.vue', 'equipment'],
            ['Pages/Handouts/Show.vue', 'equipment'],
            ['Pages/Players/CategoryMoves.vue', 'profile'],
            ['Pages/Players/JoinDates.vue', 'profile'],
        ];
    }

    #[Test]
    #[DataProvider('links')]
    public function every_player_link_of_the_page_names_its_tab(string $file, string $tab): void
    {
        $source = (string) file_get_contents(resource_path("js/{$file}"));
        preg_match_all("/route\\('players\\.show',[^)]*\\)/", $source, $calls);

        $this->assertNotEmpty($calls[0], "{$file} has no player link");
        foreach ($calls[0] as $call) {
            $this->assertStringContainsString("tab: '{$tab}'", $call, "{$file}: {$call}");
        }
    }
}
