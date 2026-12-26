<?php

namespace App\Http\Requests\PaymentOrder;

use App\Models\PaymentOrder;
use App\Models\PurchaseOrder;
use App\Models\ServicePayment;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePaymentOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'beneficiary_rib' => $this->filled('beneficiary_rib') ? preg_replace('/\s+/', '', (string) $this->input('beneficiary_rib')) : null,
        ]);
    }

    public function rules(): array
    {
        $table = match ($this->input('beneficiary_type')) {
            'supplier' => 'suppliers',
            'user' => 'users',
            'board_member' => 'board_members',
            'coach' => 'coaches',
            default => null,
        };
        $order = $this->route('paymentOrder');
        $current = $order instanceof PaymentOrder ? $order->finance_account_id : null;
        // Coach orders are made only by Pay on the coach page, which records the coach
        // payment with them: here a coach is kept on an order that already pays him, never chosen.
        $coachOrder = $order instanceof PaymentOrder && $order->beneficiary_type === 'coach' ? $order : null;
        // A service's order is made by Pay on the service page, which records the service
        // payment with it: its supplier is kept, never changed here (spec 2026-12-25, P3).
        $serviceOrder = $order instanceof PaymentOrder && ServicePayment::locksOrder($order) ? $order : null;

        return [
            'order_date' => ['required', 'date'],
            'subject' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'finance_category_id' => ['nullable', 'integer', Rule::exists('finance_categories', 'id')->where('type', 'expense')],
            // An active register other than the opening fund — or the one the order already
            // sits on, so an order whose register was deactivated later can still be edited.
            'finance_account_id' => [
                'nullable', 'integer',
                Rule::exists('finance_accounts', 'id')
                    ->where(fn ($query) => $query->where(fn ($query) => $query->where('is_active', true)->where('is_opening_fund', false)
                        ->when($current, fn ($query, $id) => $query->orWhere('id', $id)))),
            ],
            'payment_method' => ['nullable', Rule::in(PaymentOrder::METHODS)],
            'beneficiary_type' => ['nullable', Rule::in(PaymentOrder::BENEFICIARY_TYPES), function (string $attribute, mixed $value, Closure $fail) use ($coachOrder, $serviceOrder) {
                if ($value === 'coach' && $coachOrder === null) {
                    $fail(__('validation.coach_order_from_coach_page'));
                }
                // A coach order stays a coach order: the lock message, not the form's own errors.
                if ($coachOrder !== null && $value !== 'coach') {
                    $fail(__('validation.coach_payment_payee_locked'));
                }
                // A service's order stays a supplier order.
                if ($serviceOrder !== null && $value !== 'supplier') {
                    $fail(__('validation.service_payment_payee_locked'));
                }
            }],
            'beneficiary_id' => [
                // On a coach order a missing coach is the lock's business (PaymentOrderService),
                // so it never reads as a bare "required" error.
                'nullable', ...($coachOrder === null && $serviceOrder === null ? ['required_with:beneficiary_type'] : []), 'integer',
                ...($table === 'coaches' ? [Rule::exists('coaches', 'id')->where('is_paid', true)] : ($table ? [Rule::exists($table, 'id')] : [])),
                function (string $attribute, mixed $value, Closure $fail) use ($coachOrder, $serviceOrder) {
                    if ($this->input('beneficiary_type') === 'coach' && $coachOrder !== null && (int) $value !== (int) $coachOrder->beneficiary_id) {
                        $fail(__('validation.coach_payment_payee_locked'));
                    }
                    if ($this->input('beneficiary_type') === 'supplier' && $serviceOrder !== null && (int) $value !== (int) $serviceOrder->beneficiary_id) {
                        $fail(__('validation.service_payment_payee_locked'));
                    }
                },
            ],
            'beneficiary_bank' => ['nullable', 'string', 'max:150'],
            'beneficiary_rib' => ['nullable', 'string', 'regex:/^\d{10,30}$/'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'payment_date' => ['nullable', 'date'],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'date'],
            'board_meeting_id' => ['nullable', 'integer', Rule::exists('board_meetings', 'id')],
            'observation' => ['nullable', 'string', 'max:2000'],
            // A received purchase order of the same supplier with no other active payment order.
            'purchase_order_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail) use ($order) {
                $supplierId = $this->input('beneficiary_type') === 'supplier' ? (int) $this->input('beneficiary_id') : 0;
                $linkable = PurchaseOrder::query()->whereKey((int) $value)
                    ->linkable($supplierId, $order instanceof PaymentOrder ? $order->id : null)
                    ->exists();
                if (! $linkable) {
                    $fail(__('validation.purchase_order_unavailable'));
                }
            }],
        ];
    }
}
