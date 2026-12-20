<?php

namespace Tests\Feature\MoneyGate;

use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\EquipmentRental;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Support\PlayerTab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money gate on the players pages: without Finance → view no debt, payment,
 * subscription money or price reaches the browser (props, export). Money
 * actions on the player page follow the money modules (owner decision D2).
 * See docs/superpowers/specs/2026-12-14-money-gate-design.md.
 */
class PlayersMoneyGateTest extends TestCase
{
    use RefreshDatabase;

    private const DEBT = '12345.67';

    private const DONATION = '4321.89';

    private const UNIT_PRICE = '98765.43';

    private const PURCHASE_PRICE = '56473.21';

    /** @param  array<string, list<string>>  $permissions */
    private function actor(array $permissions): User
    {
        return User::factory()->create([
            'privileges' => ['user'],
            'is_active' => true,
            'email_verified_at' => now(),
            'role_id' => Role::factory()->create(['permissions' => $permissions])->id,
        ]);
    }

    private function playersOnly(): User
    {
        return $this->actor(['players' => ['view', 'add', 'edit', 'delete']]);
    }

    private function withFinanceView(): User
    {
        return $this->actor(['players' => ['view', 'add', 'edit', 'delete'], 'finance' => ['view']]);
    }

    private function admin(): User
    {
        return User::factory()->create(['privileges' => ['admin'], 'is_active' => true, 'email_verified_at' => now()]);
    }

    /** A player who owes DEBT, gave DONATION and holds a priced item. */
    private function playerWithMoney(): Player
    {
        $player = Player::create([
            'membership_id' => '900000077', 'firstname' => 'Money', 'lastname' => 'Gate',
            'is_student' => false, 'outstanding_debt' => 0,
        ]);

        $admin = $this->admin();
        $this->actingAs($admin)->post(route('players.subscriptions.store', $player), [
            'label' => 'Old dues', 'amount_owed' => self::DEBT, 'year' => 2023,
        ])->assertRedirect();
        $this->actingAs($admin)->post(route('players.transactions.store', $player), [
            'amount' => self::DONATION, 'category' => 'donation', 'payment_method' => 'cash',
        ])->assertRedirect();

        $catalog = EquipmentCatalog::create(['name' => 'Ballon', 'category' => 'Balls', 'purchase_price' => self::PURCHASE_PRICE]);
        $item = EquipmentItem::create([
            'catalog_id' => $catalog->id, 'purchase_date' => '2026-01-01', 'quantity' => 5, 'unit_price' => self::UNIT_PRICE,
        ]);
        EquipmentRental::create([
            'equipment_item_id' => $item->id, 'rentable_type' => Player::class, 'rentable_id' => $player->id,
            'checkout_date' => now(), 'quantity' => 1,
        ]);

        $this->assertSame(self::DEBT, (string) $player->fresh()->outstanding_debt);

        return $player;
    }

    private function assertNoMoneyIn(string $content): void
    {
        foreach ([self::DEBT, self::DONATION, self::UNIT_PRICE, self::PURCHASE_PRICE, '12345', '4321', '98765', '56473'] as $figure) {
            $this->assertStringNotContainsString($figure, $content, "{$figure} leaked");
        }
    }

    #[Test]
    public function the_players_list_sends_no_debt_without_finance_view(): void
    {
        $this->playerWithMoney();

        $response = $this->actingAs($this->playersOnly())->get(route('players.index'));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Players/Index')
            ->where('canSeeMoney', false)
            ->has('players.data', 1)
            ->missing('players.data.0.total_debt')
            ->missing('players.data.0.outstanding_debt')
            ->where('strip', fn ($strip) => collect($strip)->pluck('key')->intersect(['players_with_debt', 'players_debt_total'])->isEmpty()));
        $this->assertNoMoneyIn($response->getContent());
    }

    #[Test]
    public function the_players_list_keeps_the_debt_with_finance_view(): void
    {
        $this->playerWithMoney();

        $this->actingAs($this->withFinanceView())->get(route('players.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canSeeMoney', true)
                ->where('players.data.0.total_debt', fn ($debt) => (float) $debt === (float) self::DEBT)
                ->where('strip', fn ($strip) => collect($strip)->pluck('key')->intersect(['players_with_debt', 'players_debt_total'])->count() === 2));
    }

    #[Test]
    public function the_player_page_sends_no_money_without_finance_view(): void
    {
        $player = $this->playerWithMoney();

        $response = $this->actingAs($this->playersOnly())->get(route('players.show', $player));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Players/Show')
            ->where('canSeeMoney', false)
            ->missing('transactions')
            ->missing('totalDebt')
            ->missing('availableSubscriptions')
            ->missing('financeAccounts')
            ->missing('defaultFinanceAccountId')
            ->missing('player.outstanding_debt')
            ->missing('player.player_subscriptions')
            ->has('player.equipment_rentals', 1)
            ->missing('player.equipment_rentals.0.equipment_item.unit_price')
            ->missing('player.equipment_rentals.0.equipment_item.catalog.purchase_price'));
        $this->assertNoMoneyIn($response->getContent());
    }

    #[Test]
    public function the_player_page_keeps_the_money_with_finance_view(): void
    {
        $player = $this->playerWithMoney();

        $this->actingAs($this->withFinanceView())->get(route('players.show', $player))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canSeeMoney', true)
                ->where('totalDebt', fn ($debt) => (float) $debt === (float) self::DEBT)
                ->has('transactions', 1)
                ->has('availableSubscriptions')
                ->has('financeAccounts')
                ->has('player.player_subscriptions', 1)
                ->where('player.outstanding_debt', self::DEBT));
    }

    #[Test]
    public function the_edit_form_sends_no_debt_without_finance_view(): void
    {
        $player = $this->playerWithMoney();

        $response = $this->actingAs($this->playersOnly())->get(route('players.edit', $player));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Players/Edit')
            ->missing('player.outstanding_debt'));
        $this->assertNoMoneyIn($response->getContent());

        $this->actingAs($this->withFinanceView())->get(route('players.edit', $player))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('player.outstanding_debt', self::DEBT));
    }

    #[Test]
    public function the_export_has_no_debt_column_without_finance_view(): void
    {
        $this->playerWithMoney();

        $without = $this->actingAs($this->playersOnly())
            ->get(route('players.export', ['format' => 'csv']))->streamedContent();
        $this->assertStringNotContainsString('12345', $without);
        $this->assertStringContainsString('Gate', $without);

        $with = $this->actingAs($this->withFinanceView())
            ->get(route('players.export', ['format' => 'csv']))->streamedContent();
        $this->assertStringContainsString('12345', $with);
        // The player's row (after the title and header lines): one column fewer.
        $row = fn (string $csv): array => str_getcsv(collect(preg_split('/\r?\n/', $csv))->first(fn (string $line) => str_contains($line, '900000077')), ',', '"', '');
        $this->assertCount(count($row($with)) - 1, $row($without), 'exactly one column (the debt) is dropped');
    }

    #[Test]
    public function the_equipment_strip_drops_the_stock_value_without_finance_view(): void
    {
        $this->playerWithMoney();
        $keys = fn (User $user): array => collect(
            $this->actingAs($user)->get(route('equipment.catalogs.index'))->viewData('page')['props']['strip']
        )->pluck('key')->all();

        $this->assertNotContains('equip_value', $keys($this->actor(['equipment' => ['view']])));
        $this->assertContains('equip_units', $keys($this->actor(['equipment' => ['view']])));
        $this->assertContains('equip_value', $keys($this->actor(['equipment' => ['view'], 'finance' => ['view']])));
    }

    #[Test]
    public function money_actions_on_the_player_page_need_the_money_module_rights(): void
    {
        $player = $this->playerWithMoney();
        $playersOnly = $this->playersOnly();

        $this->actingAs($playersOnly)->post(route('players.transactions.store', $player), [
            'amount' => 100, 'category' => 'donation', 'payment_method' => 'cash',
        ])->assertForbidden();
        $this->actingAs($playersOnly)->post(route('players.subscriptions.store', $player), [
            'label' => 'Another', 'amount_owed' => 100, 'year' => 2024,
        ])->assertForbidden();

        // Finance → view shows the money but does not let a player-only role change it.
        $this->actingAs($this->withFinanceView())->post(route('players.transactions.store', $player), [
            'amount' => 100, 'category' => 'donation', 'payment_method' => 'cash',
        ])->assertForbidden();

        $cashier = $this->actor(['players' => ['view'], 'transactions' => ['add']]);
        $this->actingAs($cashier)->post(route('players.transactions.store', $player), [
            'amount' => 100, 'category' => 'donation', 'payment_method' => 'cash',
        ])->assertRedirect(PlayerTab::url($player, PlayerTab::MONEY));
        $this->assertDatabaseHas('transactions', ['related_entity_id' => $player->id, 'amount' => 100, 'category' => 'donation']);

        // Previous debts and obligation changes need Subscriptions → edit.
        $this->actingAs($cashier)->post(route('players.subscriptions.store', $player), [
            'label' => 'Another', 'amount_owed' => 100, 'year' => 2024,
        ])->assertForbidden();
        $this->actingAs($this->actor(['players' => ['view'], 'subscriptions' => ['view', 'edit']]))
            ->post(route('players.subscriptions.store', $player), ['label' => 'Another', 'amount_owed' => 100, 'year' => 2024])
            ->assertRedirect();
        $this->assertDatabaseHas('player_subscriptions', ['player_id' => $player->id, 'label' => 'Another']);
    }

    #[Test]
    public function a_money_module_holder_keeps_the_player_money_block(): void
    {
        $player = $this->playerWithMoney();

        // Subscriptions is a money module: its holder sees the obligations as before.
        $this->actingAs($this->actor(['players' => ['view'], 'subscriptions' => ['view', 'edit']]))
            ->get(route('players.show', $player))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canSeeMoney', true)
                ->has('player.player_subscriptions', 1)
                // No payment right: the registers' live balances are not sent.
                ->where('financeAccounts', []));

        $this->actingAs($this->actor(['players' => ['view'], 'transactions' => ['view', 'add']]))
            ->get(route('players.show', $player))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canSeeMoney', true)
                ->has('transactions', 1)
                ->has('financeAccounts'));
    }

    #[Test]
    public function the_merge_page_hides_the_payment_count_without_finance_view(): void
    {
        $this->withoutVite();
        $keeper = Player::create(['membership_id' => '900000078', 'firstname' => 'Money', 'lastname' => 'Gate', 'is_student' => false]);
        $duplicate = $this->playerWithMoney();
        $url = route('players.duplicates.merge', ['a' => $keeper->id, 'b' => $duplicate->id, 'keeper' => $keeper->id]);

        $this->actingAs($this->actor(['players' => ['view', 'merge']]))->get($url)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('counts.transactions'));

        $this->actingAs($this->actor(['players' => ['view', 'merge'], 'finance' => ['view']]))->get($url)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('counts.transactions', 1));
    }
}
