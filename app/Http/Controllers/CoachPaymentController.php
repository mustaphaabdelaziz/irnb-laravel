<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Models\PaymentOrder;
use App\Services\Coaches\CoachPayments;
use App\Support\CoachMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The coach page's Pay dialog (finance → add, by override; also coaches → view). */
class CoachPaymentController extends Controller
{
    public function store(Request $request, Coach $coach, CoachPayments $payments): RedirectResponse
    {
        $user = $request->user();
        abort_unless(CoachMoney::canPay($user), 403);
        abort_unless($user->hasPermission('coaches', 'view'), 403);
        abort_unless($coach->is_paid, 404);

        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'gross' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'withholding_rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'period_from' => ['nullable', 'date_format:Y-m-d', 'required_with:period_to'],
            'period_to' => ['nullable', 'date_format:Y-m-d', 'required_with:period_from', 'after_or_equal:period_from'],
            'note' => ['nullable', 'string', 'max:500'],
            'method' => ['required', Rule::in(CoachPayment::METHODS)],
            'finance_account_id' => [
                'nullable', 'required_if:method,'.CoachPayment::EXPENSE, 'integer',
                // A closure: a plain where(…, false) is written into the rule string as '' and never matches.
                Rule::exists('finance_accounts', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)->where('is_opening_fund', false)),
            ],
            'payment_method' => ['nullable', 'required_if:method,'.CoachPayment::EXPENSE, Rule::in(PaymentOrder::METHODS)],
        ]);
        if ($data['method'] === CoachPayment::PAYMENT_ORDER) {
            abort_unless($user->hasPermission('payment_orders', 'add'), 403);
        }
        if (CoachPayments::salaryCategory() === null) {
            return back()->with('error', 'flash.coach_no_salary_category');
        }

        $payments->pay($coach, $data, $user);

        return back()->with('success', $data['method'] === CoachPayment::EXPENSE ? 'flash.coach_paid' : 'flash.coach_payment_order_created');
    }
}
