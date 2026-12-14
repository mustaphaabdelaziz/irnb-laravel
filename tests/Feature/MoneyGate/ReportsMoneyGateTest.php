<?php

namespace Tests\Feature\MoneyGate;

use App\Models\EquipmentCatalog;
use App\Models\EquipmentItem;
use App\Models\InventorySession;
use App\Models\InventorySessionItem;
use App\Models\Role;
use App\Models\User;
use App\Reports\ReportRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Money gate in the Reports center: without Finance → view the equipment
 * valuation report is not listed or opened, the inventory and stock-take
 * reports drop their money columns, tiles and charts on screen and in the
 * downloads, and the season P&L PDF is refused.
 * See docs/superpowers/specs/2026-12-14-money-gate-design.md.
 */
class ReportsMoneyGateTest extends TestCase
{
    use RefreshDatabase;

    private const UNIT_PRICE = '98765.43';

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
        return $this->actor(['equipment' => ['view'], 'inventory' => ['view']]);
    }

    private function withFinanceView(): User
    {
        return $this->actor(['equipment' => ['view'], 'inventory' => ['view'], 'finance' => ['view']]);
    }

    /** One priced unit, and a completed stock-take where it went missing. */
    private function pricedStock(): void
    {
        $catalog = EquipmentCatalog::create(['name' => 'Ballon', 'category' => 'Balls', 'purchase_price' => 10]);
        $item = EquipmentItem::create([
            'catalog_id' => $catalog->id, 'quantity' => 1, 'unit_price' => self::UNIT_PRICE,
            'status' => 'Available', 'purchase_date' => '2026-01-01',
        ]);
        $session = InventorySession::create(['reference' => 'INV-1', 'type' => 'ad_hoc', 'session_date' => '2026-10-01', 'status' => 'completed']);
        InventorySessionItem::create([
            'inventory_session_id' => $session->id, 'equipment_item_id' => $item->id, 'expected_status' => 'Available',
            'expected_quantity' => 1, 'counted' => true, 'found' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function props(User $user, string $category, string $key, array $query = []): array
    {
        $props = [];
        $response = $this->actingAs($user)->get(route('reports.view', [$category, $key, ...$query]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $this->assertStringNotContainsString('98765', (string) $response->getContent());

        return $props;
    }

    /** @return list<string> */
    private function cardIds(User $user): array
    {
        return array_column(app(ReportRegistry::class)->cards($user), 'id');
    }

    #[Test]
    public function the_valuation_report_is_hidden_and_refused_without_finance_view(): void
    {
        $user = $this->equipmentOnly();

        $this->assertNotContains('equipment.valuation', $this->cardIds($user));
        $this->assertContains('equipment.inventory', $this->cardIds($user));
        $this->actingAs($user)->get(route('reports.view', ['equipment', 'valuation']))->assertForbidden();
        $this->actingAs($user)->get(route('reports.download', ['equipment', 'valuation', 'format' => 'csv']))->assertForbidden();

        $this->assertContains('equipment.valuation', $this->cardIds($this->withFinanceView()));
        $this->actingAs($this->withFinanceView())->get(route('reports.view', ['equipment', 'valuation']))->assertOk();
    }

    #[Test]
    public function the_inventory_report_drops_its_money_without_finance_view(): void
    {
        $this->pricedStock();

        $props = $this->props($this->equipmentOnly(), 'equipment', 'inventory');

        $this->assertEmpty(array_intersect(['unit_price', 'value'], array_column($props['columns'], 'key')));
        $this->assertArrayNotHasKey('unit_price', $props['rows']['data'][0]);
        $this->assertArrayNotHasKey('value', $props['rows']['data'][0]);
        $this->assertNotContains('reports.kpi.asset_value', array_column($props['summary'], 'label'));

        $csv = $this->actingAs($this->equipmentOnly())
            ->get(route('reports.download', ['equipment', 'inventory', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Ballon', $csv);
        $this->assertStringNotContainsString('98765', $csv);
    }

    #[Test]
    public function the_stocktake_report_drops_the_missing_value_without_finance_view(): void
    {
        $this->pricedStock();
        $user = $this->equipmentOnly();

        $props = $this->props($user, 'equipment', 'stocktake');

        $this->assertNotContains('missing_value', array_column($props['columns'], 'key'));
        $this->assertSame(1, $props['rows']['data'][0]['missing']);
        $this->assertArrayNotHasKey('missing_value', $props['rows']['data'][0]);
        $this->assertArrayNotHasKey('missing_value', $props['totals']);
        $this->assertNotContains('reports.col.missing_value', array_column($props['summary'], 'label'));
        $this->assertSame([], $props['charts']);
        $this->assertNotContains('missing_value', $props['sortable']);

        $csv = $this->actingAs($user)
            ->get(route('reports.download', ['equipment', 'stocktake', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('INV-1', $csv);
        $this->assertStringNotContainsString('98765', $csv);
    }

    #[Test]
    public function a_finance_viewer_keeps_the_money_in_both_reports(): void
    {
        $this->pricedStock();
        $user = $this->withFinanceView();

        $inventory = [];
        $this->actingAs($user)->get(route('reports.view', ['equipment', 'inventory']))
            ->assertInertia(function (AssertableInertia $page) use (&$inventory) {
                $inventory = $page->toArray()['props'];
            });
        $this->assertContains('value', array_column($inventory['columns'], 'key'));
        $this->assertEquals((float) self::UNIT_PRICE, $inventory['rows']['data'][0]['unit_price']);
        $this->assertContains('reports.kpi.asset_value', array_column($inventory['summary'], 'label'));

        $stocktake = [];
        $this->actingAs($user)->get(route('reports.view', ['equipment', 'stocktake']))
            ->assertInertia(function (AssertableInertia $page) use (&$stocktake) {
                $stocktake = $page->toArray()['props'];
            });
        $this->assertEquals((float) self::UNIT_PRICE, $stocktake['rows']['data'][0]['missing_value']);
        $this->assertNotEmpty($stocktake['charts']);
    }

    #[Test]
    public function the_season_pdf_needs_finance_view(): void
    {
        $reportsOnly = $this->actor(['reports' => ['view']]);

        $this->actingAs($reportsOnly)->get(route('reports.financial'))->assertForbidden();
        $this->assertNotContains('finance.season_pdf', $this->cardIds($reportsOnly));
        $this->assertNotContains('reports', app(ReportRegistry::class)->categoryModules()['finance']);

        $this->assertContains('finance.season_pdf', $this->cardIds($this->actor(['finance' => ['view']])));
    }
}
