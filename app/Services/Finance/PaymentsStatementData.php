<?php

namespace App\Services\Finance;

use App\Models\Player;
use App\Models\PlayerSubscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Pdf\ClubHeader;
use App\Support\UiLang;
use Illuminate\Database\Eloquent\Collection;

/**
 * Everything the payments statement (كشف الدفعات, pdf.payments-statement-ticket)
 * shows: several of a player's subscriptions on one 80 mm ticket, each with its
 * live payments by date. Not a receipt (owner, 2026-12-18): nothing is logged
 * and no verify code is printed, so ReceiptPrinter is never called.
 */
class PaymentsStatementData
{
    public function __construct(private readonly ReceiptRegistration $registrations) {}

    /**
     * @param  Collection<int, PlayerSubscription>  $lines  the player's ticked obligations, in print order
     * @return array<string, mixed>
     */
    public function build(Player $player, Collection $lines, ?User $printedBy): array
    {
        $player->loadMissing(['category', 'registrations.branch', 'registrations.category']);
        // A cancelled payment is archived, and never counts, as everywhere else in the books.
        $lines->load(['payments' => fn ($query) => $query->where('archived', false)->orderBy('transaction_date')->orderBy('id')]);
        $lines->loadMissing('subscription:id,name,kind,year');

        $registration = $this->registrations->forSubscriptions($player, $lines->modelKeys());
        $blocks = $lines->map(fn (PlayerSubscription $line) => $this->block($line))->values()->all();

        return [
            'club' => ClubHeader::data(),
            'player' => $player,
            'branches' => $registration?->branch?->localized_name,
            // A registration with no ID of its own shows none; the player's own only when there is no registration.
            'memberId' => $registration ? $registration->membership_id : $player->membership_id,
            'memberCategory' => ($registration ? $registration->category : $player->category)?->localized_name,
            'date' => now()->format('Y-m-d'),
            'blocks' => $blocks,
            'totalPaid' => round(array_sum(array_column($blocks, 'paid')), 2),
            'totalRemaining' => round(array_sum(array_column($blocks, 'remaining')), 2),
            'printedAt' => now()->format('Y-m-d H:i'),
            'printedBy' => $printedBy?->name,
        ];
    }

    /**
     * One subscription: what is due, each live payment, what was paid and what is left.
     *
     * @return array{label: string, season: ?string, exempt: bool, owed: float, paid: float, remaining: float, payments: list<array{date: ?string, amount: float, method: string}>}
     */
    private function block(PlayerSubscription $line): array
    {
        $paid = round((float) $line->payments->sum('amount'), 2);
        $owed = (float) $line->net_owed;
        $exempt = $line->isExempt();

        return [
            'label' => trim((string) ($line->subscription?->name ?: $line->label)) ?: __('Subscription'),
            // As on the player page: the linked subscription's own season (none for an exceptional one), else the line's plain year.
            'season' => $line->subscription
                ? $line->subscription->year_label
                : ($line->year ? (string) $line->year : null),
            'exempt' => $exempt,
            'owed' => $owed,
            'paid' => $paid,
            'remaining' => $exempt ? 0.0 : round(max(0.0, $owed - $paid), 2),
            'payments' => $line->payments->map(fn (Transaction $payment) => [
                'date' => $payment->transaction_date?->format('Y-m-d'),
                'amount' => (float) $payment->amount,
                'method' => $payment->payment_method
                    ? UiLang::get(strtolower((string) $payment->payment_method), (string) $payment->payment_method)
                    : '—',
            ])->values()->all(),
        ];
    }
}
