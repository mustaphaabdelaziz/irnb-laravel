<?php

namespace Tests\Feature\Players;

use App\Models\DocumentType;
use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\InjuryNote;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsChangeOwed;
use Tests\TestCase;

/** Spec 2026-12-20 §3: the overview's to-do, tiles and badges, each behind its own right. */
class PlayerOverviewTest extends TestCase
{
    use BuildsChangeOwed;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    #[Test]
    public function a_debt_is_the_first_to_do_line_with_its_oldest_unpaid_obligation(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Old season', 1500, 2024);
        $this->changeDebt($player, 'New season', 2000, 2025);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo.0.type', 'debt')
                ->where('overview.todo.0.tab', 'money')
                ->where('overview.todo.0.amount', fn ($v) => (float) $v === 3500.0)
                ->where('overview.todo.0.name', 'Old season')
                ->where('overview.todo.0.since', fn ($v) => is_string($v) && strlen($v) === 10)
                ->where('overview.tiles.debt.amount', fn ($v) => (float) $v === 3500.0)
                ->where('overview.tiles.debt.last_payment', null)
                ->where('overview.badges.money', fn ($v) => (float) $v === 3500.0));
    }

    #[Test]
    public function change_owed_to_the_player_is_a_money_line(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2500])->assertSessionHasNoErrors();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo.0.type', 'change')
                ->where('overview.todo.0.amount', fn ($v) => (float) $v === 500.0)
                ->where('overview.tiles.debt.last_payment', fn ($v) => is_string($v)));
    }

    #[Test]
    public function the_last_payment_ignores_a_cancelled_one(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $debt = $this->changeDebt($player, 'Season', 2000);
        $this->payWithSurplus($admin, $player, ['player_subscription_id' => $debt->id, 'amount' => 2000])->assertSessionHasNoErrors();
        Transaction::query()->latest('id')->first()->update(['cancelled_at' => now()]);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.tiles.debt.last_payment', null));
    }

    #[Test]
    public function without_money_rights_the_overview_holds_no_money(): void
    {
        $player = $this->changePlayer();
        $this->changeDebt($player, 'Season', 2000);
        $viewer = User::factory()->create([
            'privileges' => ['user'], 'is_active' => true, 'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => ['players' => ['view']]])->id,
        ]);

        $this->actingAs($viewer)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', [])
                ->missing('overview.tiles.debt')
                ->missing('overview.tiles.attendance')
                ->missing('overview.tiles.documents')
                ->missing('overview.tiles.matches')
                ->missing('overview.badges.money'));
    }

    #[Test]
    public function missing_required_documents_are_listed_by_name(): void
    {
        DocumentType::create(['code' => 'ovx_doc', 'name' => 'Overview Doc', 'validity' => 'none', 'is_required' => true, 'is_active' => true, 'sort_order' => 1]);
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($line) => $line['type'] === 'documents'
                    && $line['tab'] === 'documents'
                    && $line['count'] >= 1
                    && count($line['names']) <= 3))
                ->where('overview.badges.documents', fn ($v) => $v >= 1)
                ->where('overview.tiles.documents.required', fn ($v) => $v >= 1));
    }

    #[Test]
    public function equipment_not_returned_and_an_open_injury_are_listed(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();
        $catalog = EquipmentCatalog::create(['name' => 'Training shirt', 'category' => 'Kit']);
        $item = EquipmentItem::create(['catalog_id' => $catalog->id, 'purchase_date' => '2026-01-01', 'quantity' => 1]);
        $player->equipmentRentals()->create(['equipment_item_id' => $item->id, 'type' => 'rental', 'quantity' => 1, 'checkout_date' => now()->subDays(3)]);
        InjuryNote::create(['player_id' => $player->id, 'start_date' => now()->subDays(5)->toDateString(), 'body_part' => 'Knee']);

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->contains(fn ($l) => $l['type'] === 'equipment' && $l['count'] === 1)
                    && collect($todo)->contains(fn ($l) => $l['type'] === 'injury' && $l['body_part'] === 'Knee' && $l['tab'] === 'attendance'))
                ->where('overview.badges.equipment', 1));
    }

    #[Test]
    public function a_player_with_nothing_to_do_has_an_empty_list_and_neutral_tiles(): void
    {
        $admin = $this->changeAdmin();
        $player = $this->changePlayer();

        $this->actingAs($admin)->get(route('players.show', $player))
            ->assertInertia(fn (Assert $page) => $page
                ->where('overview.todo', fn ($todo) => collect($todo)->whereIn('type', ['debt', 'change', 'equipment', 'attendance', 'injury'])->isEmpty())
                ->where('overview.tiles.attendance.at_risk', false)
                ->where('overview.tiles.matches.appearances', 0));
    }
}
