<?php

namespace App\Services\Services;

use App\Models\Service;
use App\Models\ServicePayment;
use App\Models\ServiceTrip;
use App\Support\LedgerCover;
use Carbon\CarbonImmutable;

/**
 * A service's money (spec 2026-12-25, P3), worked in one place so the page,
 * the statement and the list never disagree. Owed: every trip at its frozen
 * price. Counted payments (a live expense, or a paid order whose expense is
 * live) cover trips oldest first (date, then id): Paid / Partial / Unpaid.
 * Balance = owed − counted; negative is an advance. Statuses always use the
 * whole ledger as it stands today. Integer cents inside, 2-decimal strings
 * outside. Money: callers check Finance → view.
 */
final class ServiceLedger
{
    private const PAYMENT_RELATIONS = ['transaction:id,archived,invoice_number', 'paymentOrder.transaction:id,archived'];

    /**
     * @param  array<int, string>  $dateOverrides  trip id => date, to see the ledger as if those trips were moved (nothing is saved)
     * @return array{trips: list<array<string, mixed>>, statuses: array<int, ?string>, payments: list<array<string, mixed>>, totals: array{owed: string, paid: string, balance: string}} */
    public function build(Service $service, array $dateOverrides = []): array
    {
        $trips = ServiceTrip::query()->where('service_id', $service->id)
            ->orderBy('date')->orderBy('id')->get(['id', 'date', 'price']);
        if ($dateOverrides !== []) {
            foreach ($trips as $t) {
                $t->date = $dateOverrides[$t->id] ?? $t->date;
            }
            $trips = $trips->sortBy(fn (ServiceTrip $t) => [$t->date, $t->id])->values();
        }
        $payments = ServicePayment::query()->where('service_id', $service->id)->with(self::PAYMENT_RELATIONS)->get();

        $paymentRows = $payments->map(fn (ServicePayment $p) => self::paymentRow($p))->values()->all();
        // Listed by the day each one counts (a paid order: its payment date), then by id.
        usort($paymentRows, fn (array $a, array $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        $paid = self::counted($paymentRows);
        $items = $trips->map(fn (ServiceTrip $t) => ['id' => $t->id, 'date' => $t->date, 'cents' => LedgerCover::cents($t->price)])->all();
        $owed = array_sum(array_column($items, 'cents'));

        $rows = [];
        $statuses = [];
        foreach (LedgerCover::apply($items, $paid) as $item) {
            $statuses[$item['id']] = $item['status'];
            $rows[] = [
                'id' => $item['id'],
                'date' => $item['date'],
                'amount' => LedgerCover::money($item['cents']),
                'covered' => LedgerCover::money($item['covered']),
                'status' => $item['status'],
            ];
        }

        return [
            'trips' => $rows,
            'statuses' => $statuses,
            'payments' => $paymentRows,
            'totals' => [
                'owed' => LedgerCover::money($owed),
                'paid' => LedgerCover::money($paid),
                'balance' => LedgerCover::money($owed - $paid),
            ],
        ];
    }

    /** The balance at the end of $date: trips and counted payments dated on or before it. */
    public static function balanceAt(array $ledger, string $date): string
    {
        $owed = 0;
        foreach ($ledger['trips'] as $trip) {
            if ($trip['date'] <= $date) {
                $owed += LedgerCover::cents($trip['amount']);
            }
        }

        return LedgerCover::money($owed - self::counted(array_filter($ledger['payments'], fn (array $p) => $p['date'] <= $date)));
    }

    /** @return array{opening: string, trips: list<array<string, mixed>>, payments: list<array<string, mixed>>, totals: array{owed: string, paid: string}, closing: string} */
    public static function statement(array $ledger, string $from, string $to): array
    {
        $in = fn (string $d) => $d >= $from && $d <= $to;
        $trips = array_values(array_filter($ledger['trips'], fn (array $t) => $in($t['date'])));
        $payments = array_values(array_filter($ledger['payments'], fn (array $p) => $in($p['date'])));

        return [
            'opening' => self::balanceAt($ledger, CarbonImmutable::parse($from)->subDay()->toDateString()),
            'trips' => $trips,
            'payments' => $payments,
            'totals' => [
                'owed' => LedgerCover::money(array_sum(array_map(fn (array $t) => LedgerCover::cents($t['amount']), $trips))),
                'paid' => LedgerCover::money(self::counted($payments)),
            ],
            'closing' => self::balanceAt($ledger, $to),
        ];
    }

    /**
     * Owed − counted for several services at once (the Services list).
     *
     * @param  iterable<int|string>  $serviceIds
     * @return array<int, string>
     */
    public function balances(iterable $serviceIds): array
    {
        $ids = collect($serviceIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($ids === []) {
            return [];
        }

        $owed = ServiceTrip::query()->toBase()->whereIn('service_id', $ids)->groupBy('service_id')
            ->selectRaw('service_id, sum(price) as total')->pluck('total', 'service_id');
        $paid = [];
        foreach (ServicePayment::query()->whereIn('service_id', $ids)->with(self::PAYMENT_RELATIONS)->get() as $payment) {
            if ($payment->state() === ServicePayment::COUNTED) {
                $paid[$payment->service_id] = ($paid[$payment->service_id] ?? 0) + LedgerCover::cents($payment->amount);
            }
        }

        $balances = [];
        foreach ($ids as $id) {
            $balances[$id] = LedgerCover::money(LedgerCover::cents($owed[$id] ?? 0) - ($paid[$id] ?? 0));
        }

        return $balances;
    }

    /** Does a counted payment cover this trip, even partly? Then it is what that payment paid for. */
    public function isCovered(Service $service, ServiceTrip $trip, ?string $movedTo = null): bool
    {
        foreach ($this->build($service, $movedTo === null ? [] : [$trip->id => $movedTo])['trips'] as $row) {
            if ($row['id'] === $trip->id) {
                return LedgerCover::cents($row['covered']) > 0;
            }
        }

        return false;
    }

    /** @param iterable<array<string, mixed>> $rows */
    private static function counted(iterable $rows): int
    {
        $total = 0;
        foreach ($rows as $row) {
            if ($row['state'] === ServicePayment::COUNTED) {
                $total += LedgerCover::cents($row['amount']);
            }
        }

        return $total;
    }

    /** @return array<string, mixed> */
    private static function paymentRow(ServicePayment $p): array
    {
        $expense = $p->method === ServicePayment::EXPENSE;

        return [
            'id' => $p->id,
            'date' => $p->countedOn(),
            'payment_date' => $p->payment_date,
            'amount' => $p->amount,
            'method' => $p->method,
            'state' => $p->state(),
            'reference' => $expense ? ($p->transaction_id ? '#'.$p->transaction_id : null) : $p->paymentOrder?->reference,
            'invoice_number' => $expense ? $p->transaction?->invoice_number : $p->paymentOrder?->invoice_number,
            'transaction_id' => $p->transaction_id,
            'payment_order_id' => $p->payment_order_id,
            'period_from' => $p->period_from,
            'period_to' => $p->period_to,
            'note' => $p->note,
        ];
    }
}
