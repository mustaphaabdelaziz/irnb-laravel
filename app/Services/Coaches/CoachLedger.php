<?php

namespace App\Services\Coaches;

use App\Enums\CoachPresence;
use App\Enums\SessionState;
use App\Models\Coach;
use App\Models\CoachAdjustment;
use App\Models\CoachPayment;
use App\Models\SessionCoach;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * A paid coach's money, worked in one place so the coach page, the statement,
 * the payment slip and the summary report never disagree.
 *
 * Earned: present lines on held sessions at their frozen price, plus bonuses.
 * The paid pool (deductions + counted gross payments) covers earned items
 * oldest first: Paid / Partial / Unpaid. Balance = earned − deductions −
 * counted gross; negative is an advance. Statuses always use the whole
 * ledger as it stands today. Amounts are integer cents inside and 2-decimal
 * strings outside.
 */
final class CoachLedger
{
    public const PAID = 'paid';

    public const PARTIAL = 'partial';

    public const UNPAID = 'unpaid';

    /** @return array<string, mixed> see the plan's interface block */
    public function build(Coach $coach): array
    {
        $lines = SessionCoach::query()
            ->where('coach_id', $coach->id)
            ->where('presence', CoachPresence::Present->value)
            ->whereHas('trainingSession', fn (Builder $q) => $q->where('state', SessionState::Held->value))
            ->with('trainingSession:id,date,start_time')
            ->get();
        $adjustments = $coach->adjustments()->orderBy('date')->orderBy('id')->get();
        $payments = $coach->payments()
            ->with(['transaction:id,archived', 'paymentOrder.transaction:id,archived'])
            ->orderBy('payment_date')->orderBy('id')->get();

        $items = [];
        foreach ($lines as $line) {
            $session = $line->trainingSession;
            $items[] = [
                'key' => 's'.$line->id, 'type' => 'session', 'id' => $line->id, 'session_id' => $session->id,
                'date' => $session->date, 'cents' => self::cents($line->rate),
                'sort' => $session->date.' '.$session->start_time.' 0 '.self::pad($line->id),
            ];
        }
        foreach ($adjustments as $adjustment) {
            if (self::cents($adjustment->amount) > 0) {
                $items[] = [
                    'key' => 'a'.$adjustment->id, 'type' => 'adjustment', 'id' => $adjustment->id, 'session_id' => null,
                    'date' => $adjustment->date, 'cents' => self::cents($adjustment->amount),
                    'sort' => $adjustment->date.' 99:99 1 '.self::pad($adjustment->id),
                ];
            }
        }
        usort($items, fn (array $a, array $b) => strcmp($a['sort'], $b['sort']));

        $paymentRows = $payments->map(fn (CoachPayment $p) => self::paymentRow($p))->values()->all();
        // Listed by the day each one counts (a paid order: its payment date), then by id.
        usort($paymentRows, fn (array $a, array $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        $counted = array_filter($paymentRows, fn (array $p) => $p['state'] === CoachPayment::COUNTED);
        $deducted = -array_sum(array_filter($adjustments->map(fn (CoachAdjustment $a) => self::cents($a->amount))->all(), fn (int $c) => $c < 0));
        $paidGross = self::sum($counted, 'gross');
        $earned = array_sum(array_column($items, 'cents'));

        $pool = $deducted + $paidGross;
        $rows = [];
        $statuses = [];
        foreach ($items as $item) {
            $cover = max(0, min($pool, $item['cents']));
            $pool -= $cover;
            $status = match (true) {
                $item['cents'] <= 0 => null,
                $cover === $item['cents'] => self::PAID,
                $cover > 0 => self::PARTIAL,
                default => self::UNPAID,
            };
            $statuses[$item['key']] = $status;
            $rows[] = [
                'key' => $item['key'], 'type' => $item['type'], 'id' => $item['id'], 'session_id' => $item['session_id'],
                'date' => $item['date'], 'amount' => self::money($item['cents']), 'covered' => self::money($cover), 'status' => $status,
            ];
        }

        return [
            'items' => $rows,
            'statuses' => $statuses,
            'adjustments' => $adjustments->map(fn (CoachAdjustment $a) => [
                'id' => $a->id, 'date' => $a->date, 'amount' => self::money(self::cents($a->amount)), 'reason' => $a->reason,
            ])->values()->all(),
            'payments' => $paymentRows,
            'totals' => [
                'earned' => self::money($earned),
                'deductions' => self::money($deducted),
                'paid_gross' => self::money($paidGross),
                'withheld' => self::money(self::sum($counted, 'withheld')),
                'net_paid' => self::money(self::sum($counted, 'net')),
                'balance' => self::money($earned - $deducted - $paidGross),
            ],
        ];
    }

    /** The balance at the end of $date: earned items, deductions and counted payments dated on or before it. */
    public static function balanceAt(array $ledger, string $date): string
    {
        return self::money(self::balanceWhere($ledger, fn (string $d) => $d <= $date));
    }

    /** @return array<string, mixed> opening (before $from), what happened in [$from, $to], closing (end of $to) */
    public static function statement(array $ledger, string $from, string $to): array
    {
        $in = fn (string $d) => $d >= $from && $d <= $to;
        $items = array_values(array_filter($ledger['items'], fn (array $i) => $in($i['date'])));
        $adjustments = array_values(array_filter($ledger['adjustments'], fn (array $a) => $in($a['date'])));
        $payments = array_values(array_filter($ledger['payments'], fn (array $p) => $in($p['date'])));
        $counted = array_filter($payments, fn (array $p) => $p['state'] === CoachPayment::COUNTED);
        $before = CarbonImmutable::parse($from)->subDay()->toDateString();

        return [
            'opening' => self::balanceAt($ledger, $before),
            'items' => $items,
            'adjustments' => $adjustments,
            'payments' => $payments,
            'totals' => [
                'earned' => self::money(self::sum($items, 'amount')),
                'deductions' => self::money(-array_sum(array_filter(array_map(fn (array $a) => self::cents($a['amount']), $adjustments), fn (int $c) => $c < 0))),
                'paid_gross' => self::money(self::sum($counted, 'gross')),
                'withheld' => self::money(self::sum($counted, 'withheld')),
                'net_paid' => self::money(self::sum($counted, 'net')),
            ],
            'closing' => self::balanceAt($ledger, $to),
        ];
    }

    /** @param callable(string): bool $within */
    private static function balanceWhere(array $ledger, callable $within): int
    {
        $earned = self::sum(array_filter($ledger['items'], fn (array $i) => $within($i['date'])), 'amount');
        $deducted = -array_sum(array_filter(
            array_map(fn (array $a) => $within($a['date']) ? self::cents($a['amount']) : 0, $ledger['adjustments']),
            fn (int $c) => $c < 0,
        ));
        $paid = self::sum(array_filter($ledger['payments'], fn (array $p) => $p['state'] === CoachPayment::COUNTED && $within($p['date'])), 'gross');

        return $earned - $deducted - $paid;
    }

    /** @return array<string, mixed> */
    private static function paymentRow(CoachPayment $p): array
    {
        return [
            'id' => $p->id,
            'date' => $p->countedOn(),
            'payment_date' => $p->payment_date,
            'gross' => $p->gross,
            'withholding_rate' => $p->withholding_rate,
            'withheld' => $p->withheld,
            'net' => $p->net,
            'method' => $p->method,
            'state' => $p->state(),
            'reference' => $p->method === CoachPayment::EXPENSE
                ? ($p->transaction_id ? '#'.$p->transaction_id : null)
                : $p->paymentOrder?->reference,
            'transaction_id' => $p->transaction_id,
            'payment_order_id' => $p->payment_order_id,
            'period_from' => $p->period_from,
            'period_to' => $p->period_to,
            'note' => $p->note,
        ];
    }

    /** @param iterable<array<string, mixed>> $rows */
    private static function sum(iterable $rows, string $field): int
    {
        $total = 0;
        foreach ($rows as $row) {
            $total += self::cents($row[$field]);
        }

        return $total;
    }

    public static function cents(mixed $amount): int
    {
        return $amount === null || $amount === '' ? 0 : (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function pad(int $id): string
    {
        return str_pad((string) $id, 10, '0', STR_PAD_LEFT);
    }
}
