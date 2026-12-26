<?php

namespace Tests\Support;

use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\PaymentOrder;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\ServiceTrip;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Models\User;

/** A supplier's bus service, its trips and its payments, for the services money tests (spec 2026-12-25, P3). */
trait ServiceMoneyFixtures
{
    private int $serviceOrderSeq = 0;

    private function userWith(array $permissions): User
    {
        return User::factory()->create(['role_id' => Role::factory()->create(['permissions' => $permissions])->id]);
    }

    private function transport(): FinanceCategory
    {
        return FinanceCategory::where('type', 'expense')->where('code', 'TRP')->first()
            ?? FinanceCategory::create(['type' => 'expense', 'name' => 'Transport', 'code' => 'TRP', 'is_active' => true]);
    }

    private function cashBox(): FinanceAccount
    {
        return FinanceAccount::selectable()->first()
            ?? FinanceAccount::create([
                'name' => 'Caisse', 'type' => 'cash', 'opening_balance' => 0, 'current_balance' => 0,
                'currency' => 'DZD', 'is_active' => true,
            ]);
    }

    private function supplier(string $name = 'Transport Amine'): Supplier
    {
        return Supplier::firstOrCreate(['name' => $name], ['bank_name' => 'BNA', 'rib' => '00100000000000001234', 'is_active' => true]);
    }

    private function service(array $extra = []): Service
    {
        return Service::create($extra + [
            'supplier_id' => $this->supplier()->id,
            'name' => 'Bus natation',
            'default_price' => 1500,
            'finance_category_id' => $this->transport()->id,
        ]);
    }

    private function trip(Service $service, string $date, string $price = '1500'): ServiceTrip
    {
        return $service->trips()->create(['date' => $date, 'price' => $price]);
    }

    private function serviceExpense(string $date, string $amount): Transaction
    {
        return Transaction::create([
            'title' => 'Bus natation', 'amount' => $amount, 'transaction_date' => $date, 'transaction_type' => 'expense',
            'finance_category_id' => $this->transport()->id, 'category' => 'transport',
            'finance_account_id' => $this->cashBox()->id, 'payment_method' => 'cash', 'status' => 'Paid',
            'supplier_id' => $this->supplier()->id,
        ]);
    }

    private function expensePayment(Service $service, string $date, string $amount): ServicePayment
    {
        return ServicePayment::create([
            'service_id' => $service->id, 'payment_date' => $date, 'amount' => $amount,
            'method' => ServicePayment::EXPENSE, 'transaction_id' => $this->serviceExpense($date, $amount)->id,
        ]);
    }

    private function orderPayment(Service $service, string $date, string $amount, string $status): ServicePayment
    {
        $supplier = $service->supplier;
        $order = PaymentOrder::create([
            'year' => (int) substr($date, 0, 4), 'number' => ++$this->serviceOrderSeq, 'order_date' => $date,
            'subject' => 'Bus natation', 'amount' => $amount, 'status' => $status,
            'finance_category_id' => $this->transport()->id, 'finance_account_id' => $this->cashBox()->id,
            'beneficiary_type' => 'supplier', 'beneficiary_id' => $supplier->id, 'beneficiary_name' => $supplier->name,
            ...($status === PaymentOrder::PAID ? ['payment_date' => $date, 'transaction_id' => $this->serviceExpense($date, $amount)->id] : []),
        ]);

        return ServicePayment::create([
            'service_id' => $service->id, 'payment_date' => $date, 'amount' => $amount,
            'method' => ServicePayment::PAYMENT_ORDER, 'payment_order_id' => $order->id,
        ]);
    }
}
