<?php

namespace Tests\Feature\Services;

use App\Enums\SessionKind;
use App\Enums\SessionState;
use App\Models\Category;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceTripTest extends TestCase
{
    use RefreshDatabase;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow('2026-12-25 10:00:00');
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $this->service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus natation', 'default_price' => 1500]);
    }

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function trainingSession(string $date, SessionState $state = SessionState::Held): TrainingSession
    {
        return TrainingSession::create([
            'category_id' => Category::create(['name' => 'U12 '.$date])->id, 'date' => $date,
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => SessionKind::Regular, 'state' => $state,
        ]);
    }

    #[Test]
    public function the_page_lists_the_seasons_trips_with_link_states_and_hides_money_without_finance(): void
    {
        $cancelled = $this->trainingSession('2026-12-23', SessionState::Cancelled);
        $this->service->trips()->create(['date' => '2026-12-22', 'price' => 1500]);
        $this->service->trips()->create(['date' => '2026-12-23', 'price' => 1800, 'linked_type' => 'training_session', 'linked_id' => $cancelled->id]);
        $this->service->trips()->create(['date' => '2026-05-01', 'price' => 999]);

        $this->actingAs($this->userWith(['services' => ['view']]))->get(route('services.show', $this->service))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Services/Show')
                ->where('service.name', 'Bus natation')
                ->missing('service.default_price')
                ->has('trips', 2)
                ->where('trips.0.date', '2026-12-23')
                ->where('trips.0.link_state', 'cancelled')
                ->missing('trips.0.price')
                ->where('totals.count', 2)
                ->missing('totals.sum')
                ->where('canSeeMoney', false));

        $this->actingAs($this->userWith(['services' => ['view'], 'finance' => ['view']]))->get(route('services.show', $this->service))
            ->assertInertia(fn (Assert $page) => $page
                ->where('trips.0.price', '1800.00')
                ->where('totals.sum', '3300.00'));
    }

    #[Test]
    public function the_range_and_link_type_filters_narrow_the_trips(): void
    {
        $session = $this->trainingSession('2026-12-22');
        $this->service->trips()->create(['date' => '2026-12-22', 'price' => 1, 'linked_type' => 'training_session', 'linked_id' => $session->id]);
        $this->service->trips()->create(['date' => '2026-12-10', 'price' => 1]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('services.show', [$this->service, 'link_type' => ['none']]))
            ->assertInertia(fn (Assert $page) => $page->has('trips', 1)->where('trips.0.date', '2026-12-10')->where('filters.link_type', ['none']));
        $this->actingAs($admin)->get(route('services.show', [$this->service, 'from' => '2026-12-15', 'to' => '2026-12-31']))
            ->assertInertia(fn (Assert $page) => $page->has('trips', 1)->where('trips.0.date', '2026-12-22')->where('range.from', '2026-12-15'));
    }

    #[Test]
    public function a_trip_without_finance_gets_the_default_price_and_keeps_it_on_edit(): void
    {
        $user = $this->userWith(['services' => ['view', 'add', 'edit']]);

        $this->actingAs($user)->post(route('services.trips.store', $this->service), ['date' => '2026-12-22', 'price' => 5, 'note' => 'Aller-retour'])
            ->assertSessionHas('success', 'flash.service_trip_created');
        $trip = ServiceTrip::sole();
        $this->assertSame('1500.00', $trip->price);
        $this->assertSame($user->id, $trip->created_by);

        $this->actingAs($user)->put(route('services.trips.update', [$this->service, $trip]), ['date' => '2026-12-23', 'price' => 5])
            ->assertSessionHas('success', 'flash.service_trip_updated');
        $this->assertSame(['2026-12-23', '1500.00'], [$trip->fresh()->date, $trip->fresh()->price]);
    }

    #[Test]
    public function a_finance_user_sets_the_price_per_trip(): void
    {
        $this->actingAs($this->userWith(['services' => ['view', 'add'], 'finance' => ['view']]))
            ->post(route('services.trips.store', $this->service), ['date' => '2026-12-22', 'price' => 2750.5]);

        $this->assertSame('2750.50', ServiceTrip::sole()->price);
    }

    #[Test]
    public function a_link_must_exist_and_cannot_be_logged_twice_for_the_service(): void
    {
        $admin = User::factory()->admin()->create();
        $session = $this->trainingSession('2026-12-22');
        $payload = ['date' => '2026-12-22', 'price' => 1500, 'linked_type' => 'training_session', 'linked_id' => $session->id];

        $this->actingAs($admin)->post(route('services.trips.store', $this->service), ['linked_id' => 999_999] + $payload)
            ->assertSessionHasErrors('linked_id');
        $this->actingAs($admin)->post(route('services.trips.store', $this->service), ['linked_type' => 'nonsense'] + $payload)
            ->assertSessionHasErrors('linked_type');
        $this->actingAs($admin)->post(route('services.trips.store', $this->service), $payload)->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('services.trips.store', $this->service), $payload)->assertSessionHasErrors('linked_id');

        // Editing the trip itself keeps its own link.
        $trip = ServiceTrip::sole();
        $this->actingAs($admin)->put(route('services.trips.update', [$this->service, $trip]), ['note' => 'ok'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, ServiceTrip::count());
    }

    #[Test]
    public function trip_rights_follow_the_services_module_and_trips_stay_inside_their_service(): void
    {
        $other = Service::create(['supplier_id' => $this->service->supplier_id, 'name' => 'Bus foot']);
        $trip = $this->service->trips()->create(['date' => '2026-12-22', 'price' => 1]);

        $this->actingAs($this->userWith(['services' => ['view']]))
            ->post(route('services.trips.store', $this->service), ['date' => '2026-12-22'])->assertForbidden();
        $this->actingAs($this->userWith(['services' => ['view', 'edit']]))
            ->delete(route('services.trips.destroy', [$this->service, $trip]))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('services.trips.destroy', [$other, $trip]))->assertNotFound();

        $this->actingAs($this->userWith(['services' => ['view', 'delete']]))
            ->delete(route('services.trips.destroy', [$this->service, $trip]))->assertSessionHas('success', 'flash.service_trip_deleted');
        $this->assertModelMissing($trip);
    }
}
