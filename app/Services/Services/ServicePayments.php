<?php

namespace App\Services\Services;

use App\Models\FinanceCategory;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Activity\ActivityAction;
use App\Services\Activity\ActivityRecorder;
use App\Services\Finance\PaymentOrderService;
use App\Support\LedgerCover;
use App\Support\Money;
use App\Support\UiLang;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays a service's supplier (spec 2026-12-25, P3, D6/D10/D11): straight away
 * as an expense with the supplier, the chosen category, caisse and method,
 * the invoice number/date and an optional scan; or as a draft payment order
 * the finance pages approve and pay. A closed season refuses the expense
 * (ClosedFiscalYearException from TransactionObserver) and nothing is kept.
 */
final class ServicePayments
{
    public function __construct(private readonly PaymentOrderService $orders) {}

    /** Paying a service: Finance → view and add (the routes also ask Services → view). */
    public static function canPay(?User $user): bool
    {
        return Money::canSee($user) && $user->hasPermission('finance', 'add');
    }

    /** "Service — name", with "(from to to)" when a period is given. */
    public static function subject(Service $service, ?string $from, ?string $to): string
    {
        $key = $from && $to ? 'svc.pay_subject_period' : 'svc.pay_subject';

        return Str::limit(strtr(UiLang::get($key), [
            '{name}' => $service->name,
            '{from}' => "\u{200E}".$from."\u{200E}",
            '{to}' => "\u{200E}".$to."\u{200E}",
        ]), 150, '');
    }

    /**
     * @param  array{payment_date: string, amount: mixed, method: string, finance_category_id: int|string,
     *     period_from?: ?string, period_to?: ?string, note?: ?string, finance_account_id?: int|string|null,
     *     payment_method?: ?string, invoice_number?: ?string, invoice_date?: ?string}  $data
     * @param  ?string  $receiptPath  a scan already stored by PrivateFileStorage (direct expense only)
     */
    public function pay(Service $service, array $data, ?string $receiptPath, User $by): ServicePayment
    {
        $supplier = $service->supplier()->firstOrFail();
        $category = FinanceCategory::query()->where('type', 'expense')->findOrFail($data['finance_category_id']);
        $amount = LedgerCover::money(LedgerCover::cents($data['amount']));
        $subject = self::subject($service, $data['period_from'] ?? null, $data['period_to'] ?? null);

        return DB::transaction(function () use ($service, $data, $receiptPath, $by, $supplier, $category, $amount, $subject) {
            // Serialises with trip edits/deletes so a covered-trip check can't go stale.
            Service::query()->whereKey($service->id)->lockForUpdate()->first();
            $payment = new ServicePayment([
                'service_id' => $service->id,
                'payment_date' => $data['payment_date'],
                'amount' => $amount,
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'method' => $data['method'],
                'note' => $data['note'] ?? null,
                'created_by' => $by->id,
            ]);

            if ($data['method'] === ServicePayment::EXPENSE) {
                $transaction = Transaction::create([
                    'title' => $subject,
                    'amount' => $amount,
                    'transaction_date' => $data['payment_date'],
                    'transaction_type' => 'expense',
                    'finance_category_id' => $category->id,
                    'category' => Str::slug($category->name, '_'),
                    'finance_account_id' => $data['finance_account_id'],
                    'payment_method' => $data['payment_method'],
                    'payment_holder' => $supplier->name,
                    'payment_bank_name' => $supplier->bank_name,
                    'payment_account' => $supplier->rib,
                    'supplier_id' => $supplier->id,
                    'invoice_number' => $data['invoice_number'] ?? null,
                    'invoice_date' => $data['invoice_date'] ?? null,
                    // Receipts are private: only TransactionController::receiptFile() serves them.
                    'receipt_url' => null,
                    'receipt_filename' => $receiptPath,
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
                    'amount' => $amount,
                    'finance_category_id' => $category->id,
                    'finance_account_id' => $data['finance_account_id'] ?? null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'beneficiary_type' => 'supplier',
                    'beneficiary_id' => $supplier->id,
                    'beneficiary_bank' => $supplier->bank_name,
                    'beneficiary_rib' => $supplier->rib,
                    // Copied onto the expense when the order is paid (PaymentOrderService::markPaid).
                    'invoice_number' => $data['invoice_number'] ?? null,
                    'invoice_date' => $data['invoice_date'] ?? null,
                    'observation' => $data['note'] ?? null,
                ], $by);
                $payment->payment_order_id = $order->id;
            }
            $payment->save();

            ActivityRecorder::record($by, ActivityAction::SERVICE_PAID, $service, [
                'amount' => (float) $payment->amount, 'method' => $payment->method,
            ]);

            return $payment;
        });
    }
}
