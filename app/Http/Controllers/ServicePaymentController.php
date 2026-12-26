<?php

namespace App\Http\Controllers;

use App\Models\PaymentOrder;
use App\Models\Service;
use App\Models\ServicePayment;
use App\Services\Services\ServicePayments;
use App\Services\Storage\PrivateFileStorage;
use App\Support\UiLang;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/** The service page's Pay dialog (finance → add, by override; also services → view). */
class ServicePaymentController extends Controller
{
    public function store(Request $request, Service $service, ServicePayments $payments, PrivateFileStorage $receipts): RedirectResponse
    {
        $user = $request->user();
        abort_unless(ServicePayments::canPay($user), 403);
        abort_unless($user->hasPermission('services', 'view'), 403);

        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'period_from' => ['nullable', 'date_format:Y-m-d', 'required_with:period_to'],
            'period_to' => ['nullable', 'date_format:Y-m-d', 'required_with:period_from', 'after_or_equal:period_from'],
            'note' => ['nullable', 'string', 'max:500'],
            'method' => ['required', Rule::in(ServicePayment::METHODS)],
            // Prefilled from the service's default category, still changeable (D10).
            'finance_category_id' => ['required', 'integer', Rule::exists('finance_categories', 'id')->where(fn ($query) => $query->where('type', 'expense'))],
            'finance_account_id' => [
                'nullable', 'required_if:method,'.ServicePayment::EXPENSE, 'integer',
                // A closure: a plain where(…, false) is written into the rule string as '' and never matches.
                Rule::exists('finance_accounts', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)->where('is_opening_fund', false)),
            ],
            'payment_method' => ['nullable', 'required_if:method,'.ServicePayment::EXPENSE, Rule::in(PaymentOrder::METHODS)],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d'],
            'receipt' => ['nullable', 'file', 'max:10240'],
        ], [
            // The default text would print the raw value «expense» after the field name.
            'finance_account_id.required_if' => __('validation.required'),
            'payment_method.required_if' => __('validation.required'),
        ], ['method' => UiLang::get('svc.pay_method')]);
        unset($data['receipt']);
        if ($data['method'] === ServicePayment::PAYMENT_ORDER) {
            abort_unless($user->hasPermission('payment_orders', 'add'), 403);
        }

        // The scan goes with a direct expense only; an order's expense gets it later on its own form.
        $path = $data['method'] === ServicePayment::EXPENSE && $request->hasFile('receipt')
            ? $receipts->store($request->file('receipt'), 'receipts')['path']
            : null;

        try {
            $payments->pay($service, $data, $path, $user);
        } catch (Throwable $e) {
            // Rejected (closed season, …): no orphan upload.
            $receipts->delete($path);

            throw $e;
        }

        return back()->with('success', $data['method'] === ServicePayment::EXPENSE ? 'flash.service_paid' : 'flash.service_payment_order_created');
    }
}
