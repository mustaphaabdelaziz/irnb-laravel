<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Services\ServicePayments;
use App\Support\Season;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Services help articles (spec 2026-12-25): «حافلة السباحة» of «نقل أمين»,
 * eight trips at 1 500 and one payment order of 6 000 left as a draft. A draft
 * writes no transaction, so the finance demo facts (caisse balances, season
 * totals) the finance articles quote stay as they are. Service id 1 (shots.js).
 */
class HelpDemoServicesSeeder extends Seeder
{
    public const SUPPLIER = 'نقل أمين';

    public const SERVICE = 'حافلة السباحة';

    public const PRICE = 1500;

    public const ORDER_AMOUNT = 6000;

    /** Days before the seed day: about two trips a week over the last four weeks. */
    private const TRIPS = [26, 23, 19, 16, 12, 9, 5, 2];

    public function run(): void
    {
        HelpDemoSeeder::assertThrowawayDatabase();

        $demo = User::where('username', HelpDemoSeeder::USERNAME)->firstOrFail();
        $swim = Branch::where('name', 'Swimming')->firstOrFail();
        $today = CarbonImmutable::today();
        $seasonStart = Season::current()->start();

        $supplier = Supplier::create([
            'name' => self::SUPPLIER, 'activity' => 'نقل المسافرين', 'phone' => '0550 12 34 56', 'is_active' => true,
        ]);
        $transport = FinanceCategory::create([
            'type' => 'expense', 'name' => 'Transport', 'name_ar' => 'مصاريف النقل', 'name_fr' => 'Transport',
            'name_en' => 'Transport', 'code' => 'TRP', 'is_active' => true,
        ]);
        $service = Service::create([
            'supplier_id' => $supplier->id,
            'name' => self::SERVICE,
            'default_price' => self::PRICE,
            'finance_category_id' => $transport->id,
        ]);
        $service->branches()->sync([$swim->id]);

        $dates = [];
        foreach (self::TRIPS as $days) {
            $date = $today->subDays($days)->max($seasonStart)->toDateString();
            $dates[] = $date;
            $service->trips()->create([
                'date' => $date, 'price' => self::PRICE, 'branch_id' => $swim->id,
                'note' => 'ذهاب وإياب', 'created_by' => $demo->id,
            ]);
        }

        $lastLogId = (int) ActivityLog::max('id');
        app(ServicePayments::class)->pay($service, [
            'payment_date' => $today->toDateString(),
            'amount' => self::ORDER_AMOUNT,
            'period_from' => $dates[0],
            'period_to' => $dates[3],
            'method' => ServicePayment::PAYMENT_ORDER,
            'finance_category_id' => $transport->id,
            'finance_account_id' => FinanceAccount::whereNull('branch_id')->where('type', 'cash')
                ->where('is_opening_fund', false)->orderBy('id')->value('id'),
            'payment_method' => 'cash',
            'note' => null,
        ], null, $demo);

        // The demo admin's activity page counts are quoted by the users articles: the two entries this payment
        // writes (order created, service paid) are dropped so those counts stay as they are.
        ActivityLog::where('id', '>', $lastLogId)->where('user_id', $demo->id)->whereIn('action', [ActivityAction::SERVICE_PAID, ActivityAction::PAYMENT_ORDER_CREATED])->delete();
    }
}
