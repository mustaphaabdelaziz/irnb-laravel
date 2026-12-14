<?php

namespace App\Services\Coaches;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Models\FinanceCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Finance\PaymentOrderService;
use App\Support\UiLang;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays a coach: straight away as a salary expense (amount = net), or as a
 * draft payment order the finance pages approve and pay. The withheld part
 * stays on the payment. A closed season refuses the expense
 * (ClosedFiscalYearException from TransactionObserver) and nothing is kept.
 */
final class CoachPayments
{
    public function __construct(private readonly PaymentOrderService $orders) {}

    public static function salaryCategory(): ?FinanceCategory
    {
        return FinanceCategory::query()->where('type', 'expense')->where('code', 'SAL')->first();
    }

    /** "Coach fees — name", with "(from–to)" when a period is given. */
    public static function subject(Coach $coach, ?string $from, ?string $to): string
    {
        $key = $from && $to ? 'coach.pay_subject_period' : 'coach.pay_subject';

        return Str::limit(strtr(UiLang::get($key), ['{name}' => $coach->name, '{from}' => "\u{200E}".$from."\u{200E}", '{to}' => "\u{200E}".$to."\u{200E}"]), 150, '');
    }

    /**
     * @param  array{payment_date: string, gross: mixed, withholding_rate: mixed, method: string, period_from?: ?string,
     *     period_to?: ?string, note?: ?string, finance_account_id?: ?int, payment_method?: ?string}  $data
     */
    public function pay(Coach $coach, array $data, User $by): CoachPayment
    {
        $category = self::salaryCategory() ?? throw new \DomainException('flash.coach_no_salary_category');
        $gross = CoachLedger::cents($data['gross']);
        $basisPoints = (int) round(((float) $data['withholding_rate']) * 100);
        $withheld = intdiv($gross * $basisPoints + 5000, 10000);
        $net = $gross - $withheld;
        $subject = self::subject($coach, $data['period_from'] ?? null, $data['period_to'] ?? null);

        return DB::transaction(function () use ($coach, $data, $by, $category, $gross, $basisPoints, $withheld, $net, $subject) {
            $payment = new CoachPayment([
                'coach_id' => $coach->id,
                'payment_date' => $data['payment_date'],
                'gross' => CoachLedger::money($gross),
                'withholding_rate' => number_format($basisPoints / 100, 2, '.', ''),
                'withheld' => CoachLedger::money($withheld),
                'net' => CoachLedger::money($net),
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'method' => $data['method'],
                'note' => $data['note'] ?? null,
                'created_by' => $by->id,
            ]);

            if ($data['method'] === CoachPayment::EXPENSE) {
                $transaction = Transaction::create([
                    'title' => $subject,
                    'amount' => CoachLedger::money($net),
                    'transaction_date' => $data['payment_date'],
                    'transaction_type' => 'expense',
                    'finance_category_id' => $category->id,
                    'category' => Str::slug($category->name, '_'),
                    'finance_account_id' => $data['finance_account_id'],
                    'payment_method' => $data['payment_method'],
                    'payment_holder' => $coach->name,
                    'payment_bank_name' => $coach->bank_name,
                    'payment_account' => $coach->rib,
                    'related_entity_type' => 'Coach',
                    'related_entity_id' => $coach->id,
                    'description' => $data['note'] ?? null,
                    'status' => 'Paid',
                    'recorded_by_user_id' => $by->id,
                ]);
                ActivityRecorder::record($by, ActivityAction::TRANSACTION_RECORDED, $transaction, [
                    'amount' => (float) $transaction->amount, 'type' => 'expense',
                ]);
                $payment->transaction_id = $transaction->id;
            } else {
                $order = $this->orders->create([
                    'order_date' => $data['payment_date'],
                    'subject' => $subject,
                    'amount' => CoachLedger::money($net),
                    'finance_category_id' => $category->id,
                    'finance_account_id' => $data['finance_account_id'] ?? null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'beneficiary_type' => 'coach',
                    'beneficiary_id' => $coach->id,
                    'beneficiary_bank' => $coach->bank_name,
                    'beneficiary_rib' => $coach->rib,
                    'observation' => $data['note'] ?? null,
                ], $by);
                $payment->payment_order_id = $order->id;
            }
            $payment->save();

            ActivityRecorder::record($by, ActivityAction::COACH_PAID, $coach, [
                'gross' => (float) $payment->gross, 'net' => (float) $payment->net, 'method' => $payment->method,
            ]);

            return $payment;
        });
    }
}
