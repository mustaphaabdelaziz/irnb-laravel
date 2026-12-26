<?php

namespace Tests\Feature\Help;

use App\Models\ActivityLog;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Transaction;
use App\Services\Activity\ActivityAction;
use App\Services\Services\ServiceLedger;
use Database\Seeders\HelpDemoSeeder;
use Database\Seeders\HelpDemoServicesSeeder as Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HelpDemoServicesSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_demo_service_matches_the_articles_and_leaves_the_finance_facts_alone(): void
    {
        $this->travelTo('2026-12-20 10:00:00');
        $this->seed(HelpDemoSeeder::class);

        $service = Service::where('name', Demo::SERVICE)->sole();
        $this->assertSame(Demo::SUPPLIER, $service->supplier->name);
        $this->assertSame(8, $service->trips()->count());
        $this->assertSame(['Swimming'], $service->branches()->pluck('name')->all());

        $ledger = app(ServiceLedger::class)->build($service);
        $this->assertSame('12000.00', $ledger['totals']['balance']);
        $this->assertSame([ServicePayment::PENDING], array_column($ledger['payments'], 'state'));
        $this->assertSame((string) Demo::ORDER_AMOUNT.'.00', $ledger['payments'][0]['amount']);
        // A draft order writes no transaction: the caisse balances and season totals the finance articles quote stay as they are.
        $this->assertSame(0, Transaction::where('supplier_id', $service->supplier_id)->count());
        // The demo admin's activity counts stay as the users articles quote them: this seeder leaves none of its own entries.
        $this->assertSame(0, ActivityLog::whereIn('action', [ActivityAction::SERVICE_PAID, ActivityAction::PAYMENT_ORDER_CREATED])->count());
    }
}
