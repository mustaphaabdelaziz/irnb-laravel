<?php

namespace Tests\Feature\Services;

use App\Enums\GameSide;
use App\Enums\GameStatus;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\TrainingSession;
use App\Services\Services\ServiceBulkTrips;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class ServiceBulkPreviewTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private Branch $swim;

    private Category $u12;

    private TrainingGroup $groupA;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->swim = Branch::create(['name' => 'Natation']);
        $this->u12 = Category::create(['name' => 'U12', 'branch_id' => $this->swim->id]);
        $this->groupA = TrainingGroup::create(['branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'name' => 'Groupe A']);
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $this->service = Service::create([
            'supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500,
        ]);
        $this->service->branches()->sync([$this->swim->id]);
        $this->service->categories()->sync([$this->u12->id]);
    }

    /** A held U12 swimming session; each test gives every session its own date (one slot per category, day and time). */
    private function trainingSession(array $extra = []): TrainingSession
    {
        return TrainingSession::create($extra + [
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'date' => '2026-12-15',
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => SessionState::Held,
        ]);
    }

    private function bulk(): ServiceBulkTrips
    {
        return app(ServiceBulkTrips::class);
    }

    #[Test]
    public function linked_rows_are_the_scopes_held_sessions_and_away_or_neutral_matches_in_date_order(): void
    {
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $held = $this->trainingSession(['date' => '2026-12-15', 'group_id' => $this->groupA->id]);
        $this->trainingSession(['date' => '2026-12-16', 'state' => SessionState::Planned]);
        $this->trainingSession(['date' => '2026-12-17', 'state' => SessionState::Cancelled]);
        $this->trainingSession(['date' => '2026-11-30']); // before the period
        $this->trainingSession(['date' => '2026-12-18', 'category_id' => $u14->id]); // another category

        $team = $this->team($this->u12, ['branch_id' => $this->swim->id]);
        $away = $this->game($team, ['date' => '2026-12-19', 'side' => GameSide::Away, 'status' => GameStatus::Played]);
        $neutral = $this->game($team, ['date' => '2026-12-20', 'side' => GameSide::Neutral]);
        $this->game($team, ['date' => '2026-12-21', 'side' => GameSide::Home]);
        $this->game($team, ['date' => '2026-12-22', 'side' => GameSide::Away, 'status' => GameStatus::Cancelled]);
        $this->game($team, ['date' => '2026-12-23', 'side' => GameSide::Away, 'status' => GameStatus::Postponed]);
        $this->game($this->team($u14, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Away]);

        $rows = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', $this->swim->id, $this->u12->id, null);

        $this->assertSame(['training_session:'.$held->id, 'game:'.$away->id, 'game:'.$neutral->id], array_column($rows, 'key'));
        $this->assertSame(['2026-12-15', '2026-12-19', '2026-12-20'], array_column($rows, 'date'));
        $this->assertSame(
            ['training_session', $held->id, $this->swim->id, $this->u12->id, $this->groupA->id, false],
            [$rows[0]['linked_type'], $rows[0]['linked_id'], $rows[0]['branch_id'], $rows[0]['category_id'], $rows[0]['group_id'], $rows[0]['logged']],
        );
        $this->assertStringContainsString('Groupe A', $rows[0]['label']);
        // A match takes the team's branch and the scope's category; it has no group.
        $this->assertSame(
            ['game', $away->id, $this->swim->id, $this->u12->id, null],
            [$rows[1]['linked_type'], $rows[1]['linked_id'], $rows[1]['branch_id'], $rows[1]['category_id'], $rows[1]['group_id']],
        );
        $this->assertStringContainsString($team->name, $rows[1]['label']);
        $this->assertArrayNotHasKey('price', $rows[0]);
    }

    #[Test]
    public function the_group_narrows_sessions_but_not_matches(): void
    {
        $inGroup = $this->trainingSession(['date' => '2026-12-15', 'group_id' => $this->groupA->id]);
        $this->trainingSession(['date' => '2026-12-16']); // the whole category
        $away = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Away]);

        $rows = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', $this->swim->id, $this->u12->id, $this->groupA->id);

        $this->assertSame(['training_session:'.$inGroup->id, 'game:'.$away->id], array_column($rows, 'key'));
    }

    #[Test]
    public function without_a_scope_every_branch_counts_and_a_branch_narrows_both_lists(): void
    {
        $foot = Branch::create(['name' => 'Football']);
        $u17 = Category::create(['name' => 'U17', 'branch_id' => $foot->id]);
        $swimSession = $this->trainingSession(['date' => '2026-12-15']);
        $footSession = $this->trainingSession(['date' => '2026-12-16', 'branch_id' => $foot->id, 'category_id' => $u17->id]);
        $footGame = $this->game($this->team($u17, ['branch_id' => $foot->id]), ['date' => '2026-12-17', 'side' => GameSide::Away]);

        $all = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', null, null, null);
        $this->assertSame(
            ['training_session:'.$swimSession->id, 'training_session:'.$footSession->id, 'game:'.$footGame->id],
            array_column($all, 'key'),
        );
        // Without a category in the scope, a one-category team still gives its category.
        $this->assertSame($u17->id, $all[2]['category_id']);

        $swimOnly = $this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', $this->swim->id, null, null);
        $this->assertSame(['training_session:'.$swimSession->id], array_column($swimOnly, 'key'));
    }

    #[Test]
    public function linked_rows_this_service_already_logged_are_flagged(): void
    {
        $logged = $this->trainingSession(['date' => '2026-12-15']);
        $free = $this->trainingSession(['date' => '2026-12-16']);
        $this->service->trips()->create(['date' => '2026-12-15', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => $logged->id]);
        // Another service's trip does not count for this one.
        $other = Service::create(['supplier_id' => $this->service->supplier_id, 'name' => 'Bus 2']);
        $other->trips()->create(['date' => '2026-12-16', 'price' => 1, 'linked_type' => 'training_session', 'linked_id' => $free->id]);

        $rows = collect($this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', null, null, null))->keyBy('key');

        $this->assertTrue($rows['training_session:'.$logged->id]['logged']);
        $this->assertFalse($rows['training_session:'.$free->id]['logged']);
    }

    #[Test]
    public function weekday_rows_carry_the_default_tags_and_flag_dates_with_an_unlinked_trip(): void
    {
        $this->service->groups()->sync([$this->groupA->id]);
        $this->service->trips()->create(['date' => '2026-12-08', 'price' => 1500]);
        // A linked trip on a day does not make that day logged: weekday rows are unlinked.
        $this->service->trips()->create(['date' => '2026-12-03', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => 99]);

        $rows = $this->bulk()->weekdayRows($this->service->fresh(), '2026-12-01', '2026-12-14', [2, 4]);

        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-08', '2026-12-10'], array_column($rows, 'date'));
        $this->assertSame([false, false, true, false], array_column($rows, 'logged'));
        $this->assertSame(
            ['date:2026-12-01', null, null, '', $this->swim->id, $this->u12->id, $this->groupA->id],
            [$rows[0]['key'], $rows[0]['linked_type'], $rows[0]['linked_id'], $rows[0]['label'], $rows[0]['branch_id'], $rows[0]['category_id'], $rows[0]['group_id']],
        );
    }

    #[Test]
    public function weekday_rows_take_a_single_group_with_its_category_and_branch(): void
    {
        $foot = Branch::create(['name' => 'Football']);
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $this->service->branches()->sync([$this->swim->id, $foot->id]);
        $this->service->categories()->sync([$this->u12->id, $u14->id]);
        $this->service->groups()->sync([$this->groupA->id]);

        // 2026-12-01 is a Tuesday.
        $rows = $this->bulk()->weekdayRows($this->service->fresh(), '2026-12-01', '2026-12-01', [2]);

        // Several branches and categories, one group: the group brings its category and branch.
        $this->assertSame([[$this->swim->id, $this->u12->id, $this->groupA->id]], array_map(fn (array $row) => [$row['branch_id'], $row['category_id'], $row['group_id']], $rows));

        // Only the group listed: the same.
        $this->service->branches()->sync([]);
        $this->service->categories()->sync([]);
        $rows = $this->bulk()->weekdayRows($this->service->fresh(), '2026-12-01', '2026-12-01', [2]);
        $this->assertSame([[$this->swim->id, $this->u12->id, $this->groupA->id]], array_map(fn (array $row) => [$row['branch_id'], $row['category_id'], $row['group_id']], $rows));
    }

    #[Test]
    public function weekday_rows_drop_a_single_group_of_another_category(): void
    {
        $foot = Branch::create(['name' => 'Football']);
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $this->service->branches()->sync([$this->swim->id, $foot->id]);
        $this->service->categories()->sync([$u14->id]);
        $this->service->groups()->sync([$this->groupA->id]);

        $rows = $this->bulk()->weekdayRows($this->service->fresh(), '2026-12-01', '2026-12-01', [2]);

        $this->assertSame([[$this->swim->id, $u14->id, null]], array_map(fn (array $row) => [$row['branch_id'], $row['category_id'], $row['group_id']], $rows));
    }

    #[Test]
    public function weekday_rows_leave_every_tag_empty_when_every_list_holds_several(): void
    {
        $foot = Branch::create(['name' => 'Football']);
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $groupB = TrainingGroup::create(['branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'name' => 'Groupe B']);
        $this->service->branches()->sync([$this->swim->id, $foot->id]);
        $this->service->categories()->sync([$this->u12->id, $u14->id]);
        $this->service->groups()->sync([$this->groupA->id, $groupB->id]);

        $rows = $this->bulk()->weekdayRows($this->service->fresh(), '2026-12-01', '2026-12-01', [2]);

        $this->assertSame([[null, null, null]], array_map(fn (array $row) => [$row['branch_id'], $row['category_id'], $row['group_id']], $rows));
    }

    #[Test]
    public function the_preview_adds_the_default_price_only_for_money_and_lists_nothing_without_a_mode(): void
    {
        // 2026-12-07 is a Monday.
        $query = ['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2026-12-07', 'branch_id' => null, 'category_id' => null, 'group_id' => null, 'weekdays' => [1]];

        $this->assertSame('1500.00', $this->bulk()->preview($this->service, $query, true)['rows'][0]['price']);
        $this->assertArrayNotHasKey('price', $this->bulk()->preview($this->service, $query, false)['rows'][0]);
        $this->assertSame(['rows' => [], 'truncated' => false], $this->bulk()->preview($this->service, ['mode' => null] + $query, true));
    }

    #[Test]
    public function a_game_this_service_logged_is_flagged_and_a_neutral_match_is_listed(): void
    {
        $team = $this->team($this->u12, ['branch_id' => $this->swim->id]);
        $away = $this->game($team, ['date' => '2026-12-10', 'side' => GameSide::Away]);
        $neutral = $this->game($team, ['date' => '2026-12-11', 'side' => GameSide::Neutral]);
        $this->service->trips()->create(['date' => '2026-12-10', 'price' => 1500, 'linked_type' => 'game', 'linked_id' => $away->id]);

        $rows = collect($this->bulk()->linkedRows($this->service, '2026-12-01', '2026-12-24', null, null, null))->keyBy('key');

        $this->assertTrue($rows['game:'.$away->id]['logged']);
        $this->assertFalse($rows['game:'.$neutral->id]['logged']);
    }

    #[Test]
    public function a_linked_preview_stops_at_the_cap_and_says_so(): void
    {
        // Three sessions a day (one slot per category, day and time) → MAX_PREVIEW + 1 sessions.
        $rows = [];
        for ($i = 0; $i < ServiceBulkTrips::MAX_PREVIEW + 1; $i++) {
            $rows[] = [
                'branch_id' => $this->swim->id, 'category_id' => $this->u12->id,
                'date' => CarbonImmutable::parse('2026-01-01')->addDays(intdiv($i, 3))->toDateString(),
                'start_time' => ['08:00', '12:00', '18:00'][$i % 3], 'end_time' => ['09:00', '13:00', '19:00'][$i % 3],
                'kind' => SessionKind::Regular->value, 'state' => SessionState::Held->value,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        TrainingSession::query()->insert($rows);
        $query = ['mode' => 'linked', 'from' => '2026-01-01', 'to' => '2026-12-31', 'branch_id' => null, 'category_id' => null, 'group_id' => null, 'weekdays' => []];

        $full = $this->bulk()->preview($this->service, $query, false);
        $this->assertCount(ServiceBulkTrips::MAX_PREVIEW, $full['rows']);
        $this->assertTrue($full['truncated']);

        TrainingSession::query()->orderByDesc('id')->first()->delete();
        $exact = $this->bulk()->preview($this->service, $query, false);
        $this->assertCount(ServiceBulkTrips::MAX_PREVIEW, $exact['rows']);
        $this->assertFalse($exact['truncated']);
    }
}
