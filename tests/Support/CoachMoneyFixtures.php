<?php

namespace Tests\Support;

use App\Models\Coach;
use App\Models\CoachAdjustment;
use App\Models\CoachPayment;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Transaction;

/** SAL category, a cash box, adjustments and payments for the coach money tests. Use with CoachPresenceFixtures. */
trait CoachMoneyFixtures
{
    private int $orderSeq = 0;

    private function salCategory(): FinanceCategory
    {
        return FinanceCategory::where('type', 'expense')->where('code', 'SAL')->first()
            ?? FinanceCategory::create(['type' => 'expense', 'name' => 'Salaries / Wages', 'code' => 'SAL', 'is_active' => true]);
    }

    private function cashBox(): FinanceAccount
    {
        return FinanceAccount::selectable()->first()
            ?? FinanceAccount::create([
                'name' => 'Caisse', 'type' => 'cash', 'opening_balance' => 0, 'current_balance' => 0,
                'currency' => 'DZD', 'is_active' => true,
            ]);
    }

    private function adjustment(Coach $coach, string $date, string $amount, string $reason = 'x'): CoachAdjustment
    {
        return CoachAdjustment::create(['coach_id' => $coach->id, 'date' => $date, 'amount' => $amount, 'reason' => $reason]);
    }

    private function expense(string $date, string $amount): Transaction
    {
        $category = $this->salCategory();

        return Transaction::create([
            'title' => 'Coach fees', 'amount' => $amount, 'transaction_date' => $date, 'transaction_type' => 'expense',
            'finance_category_id' => $category->id, 'category' => 'salaries_wages',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash', 'status' => 'Paid',
        ]);
    }

    private function expensePayment(Coach $coach, string $date, string $gross, string $rate = '0'): CoachPayment
    {
        $withheld = round((float) $gross * (float) $rate / 100, 2);
        $net = round((float) $gross - $withheld, 2);

        return CoachPayment::create([
            'coach_id' => $coach->id, 'payment_date' => $date, 'gross' => $gross, 'withholding_rate' => $rate,
            'withheld' => $withheld, 'net' => $net, 'method' => CoachPayment::EXPENSE,
            'transaction_id' => $this->expense($date, (string) $net)->id,
        ]);
    }

    private function orderPayment(Coach $coach, string $date, string $gross, string $status): CoachPayment
    {
        $order = PaymentOrder::create([
            'year' => (int) substr($date, 0, 4), 'number' => ++$this->orderSeq, 'order_date' => $date,
            'subject' => 'Coach fees', 'amount' => $gross, 'status' => $status,
            'finance_category_id' => $this->salCategory()->id, 'finance_account_id' => $this->cashBox()->id,
            'beneficiary_type' => 'coach', 'beneficiary_id' => $coach->id, 'beneficiary_name' => $coach->name,
            ...($status === PaymentOrder::PAID ? ['payment_date' => $date, 'transaction_id' => $this->expense($date, $gross)->id] : []),
        ]);

        return CoachPayment::create([
            'coach_id' => $coach->id, 'payment_date' => $date, 'gross' => $gross, 'withholding_rate' => 0,
            'withheld' => 0, 'net' => $gross, 'method' => CoachPayment::PAYMENT_ORDER, 'payment_order_id' => $order->id,
        ]);
    }
}
