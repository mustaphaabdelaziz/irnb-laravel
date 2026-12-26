<?php

namespace Tests\Feature\Services;

use App\Enums\GameSide;
use App\Enums\GameStatus;
use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Support\PermissionMap;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class ServiceBulkEntryTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private Branch $swim;

    private Category $u12;

    private TrainingGroup $groupA;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-25 10:00:00');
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

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function trainingSession(array $extra = []): TrainingSession
    {
        return TrainingSession::create($extra + [
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'date' => '2026-12-15',
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => SessionState::Held,
        ]);
    }

    private function linkedRow(string $type, int $id, array $extra = []): array
    {
        return $extra + [
            'linked_type' => $type, 'linked_id' => $id, 'date' => '2026-12-01', 'price' => 1500,
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'group_id' => null, 'note' => null,
        ];
    }

    private function dayRow(string $date, array $extra = []): array
    {
        return $extra + [
            'linked_type' => null, 'linked_id' => null, 'date' => $date, 'price' => 5,
            'branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'group_id' => null, 'note' => null,
        ];
    }

    /** The period every saved list was shown for. */
    private function period(): array
    {
        return ['from' => '2026-01-01', 'to' => '2026-12-31'];
    }

    private function bulkUrl(array $query = []): string
    {
        return route('services.bulk.create', ['service' => $this->service->id] + $query);
    }

    #[Test]
    public function both_bulk_routes_need_services_add(): void
    {
        $this->assertSame(['services', 'add'], PermissionMap::resolve('services.bulk.create'));
        $this->assertSame(['services', 'add'], PermissionMap::resolve('services.bulk.store'));

        $viewer = $this->userWith(['services' => ['view', 'edit']]);
        $this->actingAs($viewer)->get($this->bulkUrl())->assertForbidden();
        $this->actingAs($viewer)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [$this->dayRow('2026-12-01')]])->assertForbidden();
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function the_page_opens_on_this_month_with_the_service_tags_and_no_rows(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->get($this->bulkUrl())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Bulk')
                ->where('service.name', 'Bus natation')
                ->missing('service.default_price')
                ->where('query.mode', null)
                ->where('query.from', '2026-12-01')
                ->where('query.to', '2026-12-25')
                ->where('query.branch_id', $this->swim->id)
                ->where('query.category_id', $this->u12->id)
                ->where('query.group_id', null)
                ->where('query.weekdays', [])
                ->where('rows', [])
                ->where('maxRows', 200)
                ->has('categories')
                ->where('canSeeMoney', false));
    }

    #[Test]
    public function the_default_scope_prefills_coherent_tags_from_single_lists(): void
    {
        $foot = Branch::create(['name' => 'Football']);
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $groupB = TrainingGroup::create(['branch_id' => $this->swim->id, 'category_id' => $this->u12->id, 'name' => 'Groupe B']);
        $this->service->branches()->sync([$this->swim->id, $foot->id]);
        $this->service->groups()->sync([$this->groupA->id]);
        $user = $this->userWith(['services' => ['view', 'add']]);

        // Two branches listed, one category and one group: the branch comes from the category.
        $this->actingAs($user)->get($this->bulkUrl())
            ->assertInertia(fn (Assert $page) => $page
                ->where('query.branch_id', $this->swim->id)
                ->where('query.category_id', $this->u12->id)
                ->where('query.group_id', $this->groupA->id)
                ->where('service.branch_ids', [$this->swim->id, $foot->id]));

        $this->service->categories()->sync([$this->u12->id, $u14->id]);
        $this->service->groups()->sync([$this->groupA->id, $groupB->id]);
        $this->actingAs($user)->get($this->bulkUrl())
            ->assertInertia(fn (Assert $page) => $page
                ->where('query.branch_id', null)
                ->where('query.category_id', null)
                ->where('query.group_id', null));

        // A single category of another branch than the single branch: dropped, with the group.
        $this->service->branches()->sync([$foot->id]);
        $this->service->categories()->sync([$this->u12->id]);
        $this->service->groups()->sync([$this->groupA->id]);
        $this->actingAs($user)->get($this->bulkUrl())
            ->assertInertia(fn (Assert $page) => $page
                ->where('query.branch_id', $foot->id)
                ->where('query.category_id', null)
                ->where('query.group_id', null));
    }

    #[Test]
    public function the_preview_sends_prices_only_with_finance(): void
    {
        $this->trainingSession(['date' => '2026-12-15']);
        $query = ['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2026-12-24', 'category_id' => $this->u12->id];

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->get($this->bulkUrl($query))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.linked_type', 'training_session')
                ->where('rows.0.logged', false)
                ->missing('rows.0.price')
                ->where('query.mode', 'linked')
                // A scope field left empty means "all", not the service default.
                ->where('query.branch_id', null)
                ->where('query.category_id', $this->u12->id));

        $this->actingAs($this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]))->get($this->bulkUrl($query))
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.price', '1500.00')
                ->where('service.default_price', '1500.00')
                ->where('canSeeMoney', true));
    }

    #[Test]
    public function a_multi_category_session_carries_the_scope_category(): void
    {
        $u14 = Category::create(['name' => 'U14', 'branch_id' => $this->swim->id]);
        $both = $this->trainingSession(['date' => '2026-12-15']);
        $both->categories()->sync([$this->u12->id, $u14->id]);

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))
            ->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2026-12-24', 'category_id' => $u14->id]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.category_id', $u14->id));
    }

    #[Test]
    public function the_query_is_validated(): void
    {
        $user = $this->userWith(['services' => ['view', 'add']]);

        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-10', 'to' => '2026-12-01']))
            ->assertSessionHasErrors('to');
        // 2026-12-01 → 2027-12-02 spans 367 days.
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2027-12-02', 'weekdays' => [1]]))
            ->assertSessionHasErrors('to');
        // The linked mode has the same cap.
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2027-12-02']))
            ->assertSessionHasErrors('to');
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2027-12-01']))
            ->assertOk();
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertSessionHasErrors('weekdays');
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2026-12-31', 'weekdays' => [8]]))
            ->assertSessionHasErrors('weekdays.0');
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'nonsense', 'from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertSessionHasErrors('mode');

        // 366 days, both ends included, is allowed.
        $this->actingAs($user)->get($this->bulkUrl(['mode' => 'weekdays', 'from' => '2026-12-01', 'to' => '2027-12-01', 'weekdays' => [1]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('rows', 52)->where('query.weekdays', [1]));
    }

    #[Test]
    public function saving_linked_rows_makes_tagged_trips_and_skips_what_is_already_logged(): void
    {
        $user = $this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]);
        $logged = $this->trainingSession(['date' => '2026-12-15']);
        $fresh = $this->trainingSession(['date' => '2026-12-16', 'group_id' => $this->groupA->id]);
        $away = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Away]);
        $this->service->trips()->create(['date' => '2026-12-15', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => $logged->id]);

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->linkedRow('training_session', $logged->id),
            $this->linkedRow('training_session', $fresh->id, ['group_id' => $this->groupA->id, 'note' => 'Aller-retour']),
            $this->linkedRow('training_session', $fresh->id), // the same row twice
            $this->linkedRow('game', $away->id, ['price' => 2750.5]),
        ]])
            // The saved period travels along, so the trips just added show up whatever the season.
            ->assertRedirect(route('services.show', ['service' => $this->service, 'from' => '2026-01-01', 'to' => '2026-12-31']))
            ->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 2, 'skipped' => 2]]);

        $trips = ServiceTrip::query()->orderBy('id')->get();
        $this->assertCount(3, $trips);
        [, $session, $game] = $trips->all();
        // The date is the linked item's own, whatever the row said.
        $this->assertSame(
            ['training_session', $fresh->id, '2026-12-16', '1500.00', $this->groupA->id, 'Aller-retour', $user->id],
            [$session->linked_type, $session->linked_id, $session->date, $session->price, $session->group_id, $session->note, $session->created_by],
        );
        $this->assertSame(['game', $away->id, '2026-12-19', '2750.50'], [$game->linked_type, $game->linked_id, $game->date, $game->price]);

        $activity = ActivityLog::where('action', ActivityAction::SETTING_ITEM_CREATED)->sole();
        $this->assertSame('service_trips', $activity->properties['kind']);
        $this->assertSame(4, $activity->properties['count']);
    }

    #[Test]
    public function weekday_rows_without_finance_take_the_default_price_and_skip_logged_dates(): void
    {
        $this->service->trips()->create(['date' => '2026-12-08', 'price' => 1500]);

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->dayRow('2026-12-01', ['note' => 'Piscine']),
            $this->dayRow('2026-12-08'),
            $this->dayRow('2026-12-03'),
        ]])->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 2, 'skipped' => 1]]);

        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-08'], ServiceTrip::orderBy('date')->pluck('date')->all());
        $added = ServiceTrip::whereIn('date', ['2026-12-01', '2026-12-03'])->get();
        // The sent price (5) is ignored: no Finance → view.
        $this->assertSame(['1500.00'], $added->pluck('price')->unique()->values()->all());
        $this->assertSame([null], $added->pluck('linked_type')->unique()->values()->all());
        $this->assertSame('Piscine', $added->firstWhere('date', '2026-12-01')->note);
    }

    #[Test]
    public function rows_no_longer_eligible_are_skipped_and_nothing_added_is_an_error(): void
    {
        $planned = $this->trainingSession(['date' => '2026-12-15', 'state' => SessionState::Planned]);
        $home = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-19', 'side' => GameSide::Home]);

        $this->actingAs(User::factory()->admin()->create())->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->linkedRow('training_session', $planned->id),
            $this->linkedRow('game', $home->id),
            $this->linkedRow('training_session', 999_999),
        ]])->assertSessionHas('error', 'flash.service_trips_none_added');

        $this->assertSame(0, ServiceTrip::count());
        $this->assertSame(0, ActivityLog::where('action', ActivityAction::SETTING_ITEM_CREATED)->count());
    }

    #[Test]
    public function a_save_takes_at_most_200_rows(): void
    {
        $user = $this->userWith(['services' => ['view', 'add']]);
        $start = CarbonImmutable::parse('2026-01-01');
        $rows = fn (int $n) => array_map(fn (int $i) => ['date' => $start->addDays($i)->toDateString()], range(0, $n - 1));

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => $rows(201)])
            ->assertSessionHasErrors('rows');
        $this->assertSame(0, ServiceTrip::count());

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => $rows(200)])
            ->assertSessionHas('success', ['key' => 'flash.service_trips_added', 'params' => ['count' => 200]]);
        $this->assertSame(200, ServiceTrip::count());
    }

    #[Test]
    public function a_finance_user_gives_every_rows_price_and_a_link_needs_its_id(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [['date' => '2026-12-01']]])
            ->assertSessionHasErrors('rows.0.price');
        $this->actingAs($admin)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [['date' => '2026-12-01', 'price' => 1, 'linked_type' => 'game']]])
            ->assertSessionHasErrors('rows.0.linked_id');
        $this->actingAs($admin)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [['date' => '2026-12-01', 'price' => 1, 'linked_type' => 'activity', 'linked_id' => 1]]])
            ->assertSessionHasErrors('rows.0.linked_type');
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function a_clash_while_saving_rolls_the_whole_save_back(): void
    {
        $first = $this->trainingSession(['date' => '2026-12-15']);
        $second = $this->trainingSession(['date' => '2026-12-16']);
        $creating = 0;
        ServiceTrip::creating(function (ServiceTrip $trip) use (&$creating) {
            // Someone else logs the second session between the check and the insert.
            if (++$creating === 2) {
                DB::table('service_trips')->insert([
                    'service_id' => $trip->service_id, 'date' => $trip->date, 'price' => 1,
                    'linked_type' => $trip->linked_type, 'linked_id' => $trip->linked_id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->linkedRow('training_session', $first->id),
            $this->linkedRow('training_session', $second->id),
        ]])->assertSessionHas('error', 'flash.service_trips_conflict');

        // The first trip and the clashing row are both rolled back.
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function an_inactive_service_refuses_the_page_and_the_save(): void
    {
        $this->service->update(['is_active' => false]);
        $user = $this->userWith(['services' => ['view', 'add']]);

        $this->actingAs($user)->get($this->bulkUrl())
            ->assertRedirect(route('services.show', $this->service))
            ->assertSessionHas('error', 'flash.service_inactive');
        $this->actingAs($user)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [$this->dayRow('2026-12-01')]])
            ->assertSessionHas('error', 'flash.service_inactive');
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function weekday_rows_outside_the_listed_period_are_skipped(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), [
            'from' => '2026-12-01', 'to' => '2026-12-10',
            'rows' => [$this->dayRow('2026-12-01'), $this->dayRow('2026-12-10'), $this->dayRow('2026-11-30'), $this->dayRow('2026-12-11')],
        ])->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 2, 'skipped' => 2]]);

        $this->assertSame(['2026-12-01', '2026-12-10'], ServiceTrip::orderBy('date')->pluck('date')->all());
    }

    #[Test]
    public function the_same_date_twice_makes_one_trip_and_the_period_is_required(): void
    {
        $user = $this->userWith(['services' => ['view', 'add']]);

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [$this->dayRow('2026-12-01'), $this->dayRow('2026-12-01')]])
            ->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 1, 'skipped' => 1]]);
        $this->assertSame(1, ServiceTrip::count());

        $this->actingAs($user)->post(route('services.bulk.store', $this->service), ['rows' => [$this->dayRow('2026-12-02')]])
            ->assertSessionHasErrors(['from', 'to']);
    }

    #[Test]
    public function a_link_logged_on_another_service_is_still_allowed(): void
    {
        $other = Service::create(['supplier_id' => $this->service->supplier_id, 'name' => 'Autre bus', 'default_price' => 10]);
        $item = $this->trainingSession(['date' => '2026-12-15']);
        $other->trips()->create(['date' => '2026-12-15', 'price' => 10, 'linked_type' => 'training_session', 'linked_id' => $item->id]);

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->linkedRow('training_session', $item->id),
        ]])->assertSessionHas('success', ['key' => 'flash.service_trips_added', 'params' => ['count' => 1]]);
        $this->assertSame(1, $this->service->trips()->count());
    }

    #[Test]
    public function an_array_where_a_date_is_expected_is_a_validation_error(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))
            ->get($this->bulkUrl(['mode' => 'linked', 'from' => ['x'], 'to' => '2026-12-10']))
            ->assertSessionHasErrors('from');
    }

    #[Test]
    public function a_negative_price_is_refused(): void
    {
        $this->actingAs(User::factory()->admin()->create())->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->dayRow('2026-12-01', ['price' => -1]),
        ]])->assertSessionHasErrors('rows.0.price');
        $this->assertSame(0, ServiceTrip::count());
    }

    #[Test]
    public function a_neutral_match_is_saved(): void
    {
        $neutral = $this->game($this->team($this->u12, ['branch_id' => $this->swim->id]), ['date' => '2026-12-20', 'side' => GameSide::Neutral]);

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->linkedRow('game', $neutral->id),
        ]])->assertSessionHas('success', ['key' => 'flash.service_trips_added', 'params' => ['count' => 1]]);

        $this->assertSame(['game', $neutral->id, '2026-12-20'], $this->service->trips()->get(['linked_type', 'linked_id', 'date'])->map(fn ($t) => [$t->linked_type, $t->linked_id, $t->date])->sole());
    }

    #[Test]
    public function a_match_cancelled_between_the_preview_and_the_save_is_skipped(): void
    {
        $team = $this->team($this->u12, ['branch_id' => $this->swim->id]);
        $game = $this->game($team, ['date' => '2026-12-20', 'side' => GameSide::Away]);
        $kept = $this->game($team, ['date' => '2026-12-21', 'side' => GameSide::Away]);
        $game->update(['status' => GameStatus::Cancelled]);

        $this->actingAs($this->userWith(['services' => ['view', 'add']]))->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [
            $this->linkedRow('game', $game->id),
            $this->linkedRow('game', $kept->id),
        ]])->assertSessionHas('success', ['key' => 'flash.service_trips_added_skipped', 'params' => ['count' => 1, 'skipped' => 1]]);

        $this->assertSame([$kept->id], $this->service->trips()->pluck('linked_id')->all());
    }

    #[Test]
    public function a_deleted_scope_id_in_the_url_is_dropped_not_a_redirect_loop(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))
            ->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2026-12-24', 'group_id' => 999_999, 'branch_id' => 999_999, 'category_id' => $this->u12->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('query.group_id', null)->where('query.branch_id', null)->where('query.category_id', $this->u12->id));
    }

    #[Test]
    public function the_preview_flags_a_truncated_list(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add']]))
            ->get($this->bulkUrl(['mode' => 'linked', 'from' => '2026-12-01', 'to' => '2026-12-24']))
            ->assertInertia(fn (Assert $page) => $page->where('truncated', false)->where('maxPreview', 500));
    }

    #[Test]
    public function validation_errors_name_the_fields_in_the_ui_language(): void
    {
        $admin = User::factory()->admin()->create();
        app()->setLocale('ar');

        $errors = $this->actingAs($admin)->post(route('services.bulk.store', $this->service), $this->period() + ['rows' => [['date' => '2026-12-01']]])
            ->assertSessionHasErrors('rows.0.price')
            ->baseResponse->getSession()->get('errors')->get('rows.0.price');

        $this->assertStringNotContainsString('rows.', $errors[0]);
        $this->assertStringContainsString('السعر', $errors[0]);
    }
}
