<?php

namespace App\Http\Controllers;

use App\Models\Coach;
use App\Models\CoachPayment;
use App\Services\Coaches\CoachLedger;
use App\Services\Coaches\CoachPayments;
use App\Services\Coaches\CoachSessions;
use App\Services\Pdf\BoardSignatories;
use App\Services\Pdf\ClubHeader;
use App\Services\Pdf\PdfService;
use App\Support\AmountInWords;
use App\Support\UiLang;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A paid coach's statement for a range and the slip of one payment (finance → view by override; coaches → view). */
class CoachPrintController extends Controller
{
    public function __construct(private readonly PdfService $pdf, private readonly CoachLedger $ledgers) {}

    public function statement(Request $request, Coach $coach, CoachSessions $sessions): Response
    {
        $this->guard($request, $coach);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);
        [$from, $to] = $data['to'] < $data['from'] ? [$data['to'], $data['from']] : [$data['from'], $data['to']];
        $ledger = $this->ledgers->build($coach);
        $statement = CoachLedger::statement($ledger, $from, $to);
        $lines = $sessions->byLineIds(array_column(array_filter($statement['items'], fn (array $i) => $i['type'] === 'session'), 'id'));
        $reasons = collect($ledger['adjustments'])->pluck('reason', 'id');
        $locale = app()->getLocale();

        $html = view('pdf.coach-statement', [
            'club' => ClubHeader::data(),
            'rtl' => $locale === 'ar',
            'coach' => $coach,
            'from' => $from,
            'to' => $to,
            'statement' => $statement,
            'rows' => array_map(fn (array $i) => $i + [
                'time' => $i['type'] === 'session' ? ($lines[$i['id']]['time'] ?? null) : null,
                'label' => $i['type'] === 'session' ? ($lines[$i['id']]['where'] ?? '') : (string) $reasons->get($i['id']),
            ], $statement['items']),
            'signatories' => BoardSignatories::names(),
        ])->render();

        return $this->pdf->stream($html, "coach-statement-{$coach->id}-{$from}-{$to}.pdf", $locale === 'ar');
    }

    public function slip(Request $request, Coach $coach, CoachPayment $payment): Response
    {
        $this->guard($request, $coach);
        abort_unless($payment->coach_id === $coach->id, 404);
        $payment->load(['transaction', 'paymentOrder']);
        $ledger = $this->ledgers->build($coach);
        $row = collect($ledger['payments'])->firstWhere('id', $payment->id);
        abort_if($row === null, 404);
        $locale = app()->getLocale();

        $html = view('pdf.coach-payment-slip', [
            'club' => ClubHeader::data(),
            'rtl' => $locale === 'ar',
            'coach' => $coach,
            'payment' => $payment,
            'row' => $row,
            'subject' => CoachPayments::subject($coach, $payment->period_from, $payment->period_to),
            'words' => AmountInWords::format((float) $payment->net, $locale),
            'method' => $this->methodLabel($payment),
            // Only a payment that counts has moved the balance: a pending or void one prints no "after".
            'balanceAfter' => $row['state'] === CoachPayment::COUNTED ? CoachLedger::balanceAt($ledger, $row['date']) : null,
            'signatories' => BoardSignatories::names(),
        ])->render();

        return $this->pdf->stream($html, "coach-payment-{$payment->id}.pdf", $locale === 'ar');
    }

    private function guard(Request $request, Coach $coach): void
    {
        abort_unless($request->user()->hasPermission('coaches', 'view'), 403);
        abort_unless($coach->is_paid, 404);
    }

    /** "Direct expense · Cash" or "Payment order · 04/2026". */
    private function methodLabel(CoachPayment $payment): string
    {
        if ($payment->method === CoachPayment::PAYMENT_ORDER) {
            return UiLang::get('coach.method.payment_order').($payment->paymentOrder ? ' · '.$payment->paymentOrder->reference : '');
        }
        $method = $payment->transaction?->payment_method;

        return UiLang::get('coach.method.expense').($method ? ' · '.UiLang::get(PaymentOrderPrintController::methodKey($method)) : '');
    }
}
