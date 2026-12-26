<?php

namespace Tests\Feature\Services;

use App\Enums\GameSide;
use App\Enums\GameStatus;
use App\Enums\SessionState;
use App\Models\Activity;
use App\Models\Branch;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\TrainingGroup;
use App\Models\User;
use App\Services\Services\ServiceLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CompetitionFixtures;
use Tests\TestCase;

class ServiceLinksTest extends TestCase
{
    use CompetitionFixtures, RefreshDatabase;

    private function trainingSession(array $extra = []): \App\Models\TrainingSession
    {
        // One shared «U12»: category names may be unique.
        return \App\Models\TrainingSession::create($extra + [
            'category_id' => \App\Models\Category::firstOrCreate(['name' => 'U12'])->id, 'date' => '2026-12-22',
            'start_time' => '18:00', 'end_time' => '19:30', 'kind' => \App\Enums\SessionKind::Regular,
            'state' => SessionState::Held,
        ]);
    }

    #[Test]
    public function options_list_the_days_sessions_matches_and_activities_with_their_tags(): void
    {
        $swim = Branch::create(['name' => 'Natation']);
        $category = \App\Models\Category::firstOrCreate(['name' => 'U12']);
        $category->update(['branch_id' => $swim->id]);
        $group = TrainingGroup::create(['branch_id' => $swim->id, 'category_id' => $category->id, 'name' => 'Groupe A']);
        $session = $this->trainingSession(['branch_id' => $swim->id, 'category_id' => $category->id, 'group_id' => $group->id]);
        $this->trainingSession(['date' => '2026-12-23']);

        $team = $this->team($category);
        $game = $this->game($team, ['date' => '2026-12-22', 'side' => GameSide::Away, 'status' => GameStatus::Cancelled]);
        $activity = Activity::create(['title' => 'Sortie plage', 'activity_type_id' => \App\Models\ActivityType::firstOrCreate(['name' => 'Sortie'])->id, 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-23', 'branch_id' => $swim->id]);

        $options = collect(app(ServiceLinks::class)->options('2026-12-22'))->keyBy(fn ($o) => $o['type'].':'.$o['id']);

        $this->assertCount(3, $options);
        $s = $options['training_session:'.$session->id];
        $this->assertStringContainsString('U12', $s['label']);
        $this->assertStringContainsString('Groupe A', $s['label']);
        $this->assertStringContainsString('18:00', $s['label']);
        $this->assertSame([$swim->id, $category->id, $group->id, false], [$s['branch_id'], $s['category_id'], $s['group_id'], $s['cancelled']]);

        $g = $options['game:'.$game->id];
        $this->assertTrue($g['cancelled']);
        $this->assertSame($team->branch_id, $g['branch_id']);
        $this->assertSame($category->id, $g['category_id']);
        $this->assertNull($g['group_id']);
        $this->assertStringContainsString($team->name, $g['label']);

        $a = $options['activity:'.$activity->id];
        $this->assertSame('Sortie plage', $a['label']);
        $this->assertSame($swim->id, $a['branch_id']);
    }

    #[Test]
    public function describe_flags_cancelled_and_removed_links(): void
    {
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus']);
        $held = $this->trainingSession();
        $cancelled = $this->trainingSession(['date' => '2026-12-23', 'state' => SessionState::Cancelled]);
        $gone = $this->trainingSession(['date' => '2026-12-24']);

        $plain = $service->trips()->create(['date' => '2026-12-20', 'price' => 0]);
        $ok = $service->trips()->create(['date' => '2026-12-22', 'price' => 0, 'linked_type' => 'training_session', 'linked_id' => $held->id]);
        $off = $service->trips()->create(['date' => '2026-12-23', 'price' => 0, 'linked_type' => 'training_session', 'linked_id' => $cancelled->id]);
        $lost = $service->trips()->create(['date' => '2026-12-24', 'price' => 0, 'linked_type' => 'training_session', 'linked_id' => $gone->id]);
        $gone->delete();

        $described = app(ServiceLinks::class)->describe(ServiceTrip::all());

        $this->assertSame(['label' => null, 'state' => null], $described[$plain->id]);
        $this->assertSame('ok', $described[$ok->id]['state']);
        $this->assertStringContainsString('U12', $described[$ok->id]['label']);
        $this->assertSame('cancelled', $described[$off->id]['state']);
        $this->assertSame(['label' => null, 'state' => 'removed'], $described[$lost->id]);
    }

    #[Test]
    public function a_game_label_keeps_a_trailing_multibyte_character_and_flags_postponed_and_multi_category_games(): void
    {
        $u12 = \App\Models\Category::firstOrCreate(['name' => 'U12']);
        $u15 = \App\Models\Category::firstOrCreate(['name' => 'U15']);
        $arabic = $this->team($u12, ['name' => 'فريقـ']);
        $french = $this->team([$u12, $u15], ['name' => 'Équipe À']);
        $none = $this->game($arabic, ['date' => '2026-12-22', 'opponent_id' => $this->opponent('')->id]);
        $multi = $this->game($french, ['date' => '2026-12-22', 'opponent_id' => $this->opponent('')->id, 'status' => GameStatus::Postponed]);

        $options = collect(app(ServiceLinks::class)->options('2026-12-22'))->keyBy(fn ($o) => $o['type'].':'.$o['id']);

        $this->assertSame('فريقـ', $options['game:'.$none->id]['label']);
        $this->assertSame('Équipe À', $options['game:'.$multi->id]['label']);
        $this->assertNull($options['game:'.$multi->id]['category_id']);
        $this->assertTrue($options['game:'.$multi->id]['cancelled']);

        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus']);
        $trip = $service->trips()->create(['date' => '2026-12-22', 'price' => 0, 'linked_type' => 'game', 'linked_id' => $multi->id]);
        $described = app(ServiceLinks::class)->describe(ServiceTrip::all());
        $this->assertSame(['label' => 'Équipe À', 'state' => 'cancelled'], $described[$trip->id]);
    }

    #[Test]
    public function the_endpoint_needs_services_view_and_a_valid_date(): void
    {
        $supplier = Supplier::create(['name' => 'Transport Amine', 'is_active' => true]);
        $service = Service::create(['supplier_id' => $supplier->id, 'name' => 'Bus']);
        $this->trainingSession();
        $viewer = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['services' => ['view']]])->id]);
        $stranger = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id]);

        $this->actingAs($stranger)->getJson(route('services.link-options', [$service, 'date' => '2026-12-22']))->assertForbidden();
        $this->actingAs($viewer)->getJson(route('services.link-options', [$service, 'date' => '22/12/2026']))->assertUnprocessable();
        $this->actingAs($viewer)->getJson(route('services.link-options', [$service, 'date' => '2026-12-22']))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.type', 'training_session');
    }
}
