<?php

namespace Tests\Feature\MoneyGate;

use App\Models\EquipmentCatalog;
use App\Models\EquipmentHistory;
use App\Models\EquipmentItem;
use App\Models\EquipmentRental;
use App\Models\FinanceAccount;
use App\Models\Player;
use App\Models\Role;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money gate on the equipment pages: without Finance → view no price, asset
 * value, purchase expense or register reaches the browser (props, export).
 * Receiving stock and importing units still work, but the price is ignored
 * and recording the expense is refused (owner decision D4).
 * See docs/superpowers/specs/2026-12-14-money-gate-design.md.
 */
class EquipmentMoneyGateTest extends TestCase
{
    use RefreshDatabase;

    private const PURCHASE_PRICE = '56473.21';

    private const UNIT_PRICE = '98765.43';

    private const DEBT = '12345.67';

    private const BALANCE = '24680.13';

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

    private function equipmentOnly(): User
    {
        return $this->actor(['equipment' => ['view', 'add', 'edit', 'delete']]);
    }

    private function withFinanceView(): User
    {
        return $this->actor(['equipment' => ['view', 'add', 'edit', 'delete'], 'finance' => ['view']]);
    }

    /** A priced catalog with one priced unit, out with a player who owes DEBT, and a register holding BALANCE. */
    private function pricedCatalog(): EquipmentCatalog
    {
        $catalog = EquipmentCatalog::create(['name' => 'Ballon', 'category' => 'Balls', 'purchase_price' => self::PURCHASE_PRICE]);
        $item = EquipmentItem::create([
            'catalog_id' => $catalog->id, 'purchase_date' => '2026-01-01', 'quantity' => 1,
            'unit_price' => self::UNIT_PRICE, 'status' => 'Available',
        ]);
        EquipmentHistory::create([
            'item_id' => $item->id, 'event_type' => 'Received', 'event_timestamp' => now(),
            'details' => ['quantity' => 1, 'unit_price' => (float) self::UNIT_PRICE, 'received_via' => 'purchase', 'transaction_id' => 777],
        ]);
        $player = Player::create([
            'membership_id' => '900000088', 'firstname' => 'Money', 'lastname' => 'Gate',
            'is_student' => false, 'outstanding_debt' => self::DEBT,
        ]);
        EquipmentRental::create([
            'equipment_item_id' => $item->id, 'rentable_type' => Player::class, 'rentable_id' => $player->id,
            'checkout_date' => now(), 'quantity' => 1, 'type' => 'rental',
        ]);
        FinanceAccount::create(['name' => 'Caisse', 'type' => 'cash', 'is_active' => true, 'currency' => 'DZD', 'opening_balance' => self::BALANCE]);

        return $catalog;
    }

    private function assertNoMoneyIn(string $content): void
    {
        foreach ([self::PURCHASE_PRICE, self::UNIT_PRICE, self::DEBT, '56473', '98765', '12345', 'outstanding_debt', 'purchase_transaction_id'] as $figure) {
            $this->assertStringNotContainsString($figure, $content, "{$figure} leaked");
        }
    }

    /** @param  list<array<int, string>>  $rows  designation, purchase_date, condition, location, purchase_price, notes */
    private function unitsCsv(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mgimp').'.csv';
        $fh = fopen($path, 'w');
        fputcsv($fh, array_fill(0, 6, 'header'));
        foreach ($rows as $row) {
            fputcsv($fh, $row);
        }
        fclose($fh);

        return new UploadedFile($path, 'items.csv', 'text/csv', null, true);
    }

    #[Test]
    public function the_catalog_list_sends_no_price_without_finance_view(): void
    {
        $this->pricedCatalog();

        $response = $this->actingAs($this->equipmentOnly())->get(route('equipment.catalogs.index'));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Equipment/Catalog/Index')
            ->where('canSeeMoney', false)
            ->has('catalogs.data', 1)
            ->missing('catalogs.data.0.purchase_price'));
        $this->assertNoMoneyIn($response->getContent());
    }

    #[Test]
    public function the_catalog_page_sends_no_price_register_or_debt_without_finance_view(): void
    {
        $catalog = $this->pricedCatalog();

        $response = $this->actingAs($this->equipmentOnly())->get(route('equipment.catalogs.show', $catalog));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Equipment/Catalog/Show')
            ->where('canSeeMoney', false)
            ->where('financeAccounts', [])
            ->missing('catalog.purchase_price')
            ->missing('catalog.items.0.unit_price')
            ->missing('catalog.items.0.purchase_transaction_id')
            ->missing('catalog.items.0.open_rentals.0.rentable')
            ->where('catalog.items.0.open_rentals.0.recipient_name', fn ($name) => str_contains((string) $name, 'Money')));
        $this->assertNoMoneyIn($response->getContent());
        $this->assertStringNotContainsString('24680', $response->getContent(), 'register balance leaked');
    }

    #[Test]
    public function the_catalog_edit_form_sends_no_price_and_saving_keeps_the_stored_one(): void
    {
        $catalog = $this->pricedCatalog();
        $user = $this->equipmentOnly();

        $response = $this->actingAs($user)->get(route('equipment.catalogs.edit', $catalog));
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canSeeMoney', false)
            ->missing('catalog.purchase_price'));
        $this->assertNoMoneyIn($response->getContent());

        // The form has no price field: an empty or forged price changes nothing.
        $this->actingAs($user)->put(route('equipment.catalogs.update', $catalog), [
            'name' => 'Ballon 2', 'category' => 'Balls', 'purchase_price' => '1',
        ])->assertRedirect();
        $this->assertSame(self::PURCHASE_PRICE, (string) $catalog->fresh()->purchase_price);
        $this->assertSame('Ballon 2', $catalog->fresh()->name);
    }

    #[Test]
    public function the_inventory_page_sends_no_asset_value_without_finance_view(): void
    {
        $this->pricedCatalog();

        $response = $this->actingAs($this->equipmentOnly())->get(route('equipment.inventory'));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Equipment/Inventory')
            ->where('canSeeMoney', false)
            ->missing('totalValue')
            ->missing('valueByBranch')
            ->missing('clubWideValue')
            ->where('summary.total', 1));
        $this->assertNoMoneyIn($response->getContent());
    }

    #[Test]
    public function the_item_history_sends_no_price_without_finance_view(): void
    {
        $item = EquipmentItem::query()->whereKey($this->pricedCatalog()->items()->value('id'))->first();

        $response = $this->actingAs($this->equipmentOnly())->get(route('equipment.items.history', $item));

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Equipment/History')
            ->where('history.0.details.quantity', 1)
            ->where('history.0.details.received_via', 'purchase')
            ->missing('history.0.details.unit_price')
            ->missing('history.0.details.transaction_id'));
        $this->assertNoMoneyIn($response->getContent());
    }

    #[Test]
    public function the_catalog_export_has_no_price_column_without_finance_view(): void
    {
        $this->pricedCatalog();

        $csv = $this->actingAs($this->equipmentOnly())
            ->get(route('equipment.catalogs.export', ['format' => 'csv']))
            ->assertOk()->streamedContent();

        $this->assertStringContainsString('Ballon', $csv);
        $this->assertStringNotContainsString('56473', $csv);
        $this->assertStringNotContainsString(__('col.purchase_price'), $csv);
    }

    #[Test]
    public function receiving_stock_ignores_the_price_and_refuses_the_expense_without_finance_view(): void
    {
        $catalog = EquipmentCatalog::create(['name' => 'Dossards', 'category' => 'Apparel']);
        $account = FinanceAccount::create(['name' => 'Caisse', 'type' => 'cash', 'is_active' => true, 'currency' => 'DZD']);
        $user = $this->equipmentOnly();
        $base = ['catalog_id' => $catalog->id, 'quantity' => 5, 'unit_price' => 120, 'purchase_date' => '2026-03-15', 'condition' => 'New'];

        // Recording the expense is refused outright.
        $this->actingAs($user)->post(route('equipment.stock.receive'), $base + ['record_expense' => true, 'finance_account_id' => $account->id])
            ->assertSessionHasErrors('record_expense');
        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, EquipmentItem::count());

        // Stock still comes in, without the price.
        $this->actingAs($user)->post(route('equipment.stock.receive'), $base + ['record_expense' => false, 'received_via' => 'purchase'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $lot = EquipmentItem::sole();
        $this->assertSame(5, $lot->quantity);
        $this->assertNull($lot->unit_price);
        $this->assertNull($lot->purchase_transaction_id);
        $this->assertNull(EquipmentHistory::sole()->details['unit_price']);
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function importing_units_ignores_the_price_and_refuses_the_expense_without_finance_view(): void
    {
        $catalog = EquipmentCatalog::create(['name' => 'Maillots', 'category' => 'Apparel']);
        $user = $this->equipmentOnly();
        $row = [['Shirt 10', '2026-05-01', 'New', '', '1500', '']];

        $this->actingAs($user)->post(route('equipment.items.import', $catalog), ['file' => $this->unitsCsv($row), 'record_expense' => true])
            ->assertSessionHasErrors('record_expense');
        $this->assertSame(0, EquipmentItem::count());

        $this->actingAs($user)->post(route('equipment.items.import', $catalog), ['file' => $this->unitsCsv($row), 'record_expense' => false])
            ->assertSessionHas('success');

        $this->assertNull(EquipmentItem::sole()->unit_price);
        $this->assertSame(0, Transaction::count());
    }

    #[Test]
    public function a_finance_viewer_keeps_every_figure_and_the_expense(): void
    {
        $catalog = $this->pricedCatalog();
        $user = $this->withFinanceView();

        $this->actingAs($user)->get(route('equipment.catalogs.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canSeeMoney', true)
                ->where('catalogs.data.0.purchase_price', self::PURCHASE_PRICE));

        $this->actingAs($user)->get(route('equipment.catalogs.show', $catalog))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canSeeMoney', true)
                ->where('catalog.purchase_price', self::PURCHASE_PRICE)
                ->where('catalog.items.0.unit_price', self::UNIT_PRICE)
                ->where('financeAccounts', fn ($accounts) => count($accounts) > 0));

        $this->actingAs($user)->get(route('equipment.inventory'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('totalValue', fn ($v) => (float) $v === (float) self::UNIT_PRICE)
                ->has('valueByBranch')
                ->has('clubWideValue'));

        $this->actingAs($user)->get(route('equipment.items.history', $catalog->items()->value('id')))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('history.0.details.unit_price', fn ($v) => (float) $v === (float) self::UNIT_PRICE));

        $csv = $this->actingAs($user)->get(route('equipment.catalogs.export', ['format' => 'csv']))->streamedContent();
        $this->assertStringContainsString('56473', $csv);

        $account = FinanceAccount::where('is_active', true)->firstOrFail();
        $this->actingAs($user)->post(route('equipment.stock.receive'), [
            'catalog_id' => $catalog->id, 'quantity' => 2, 'unit_price' => 50, 'purchase_date' => '2026-03-15',
            'condition' => 'New', 'record_expense' => true, 'finance_account_id' => $account->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Transaction::count());
        $this->assertEquals(100, Transaction::sole()->amount);
    }
}
