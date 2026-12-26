<?php

namespace App\Services\Services;

use App\Models\Branch;
use App\Models\Category;
use App\Models\ServiceTrip;
use App\Support\FiscalPeriod;
use App\Support\LedgerCover;

/**
 * What the season's trips cost, by branch and by category (spec 2026-12-25,
 * D12): the sum of trip prices dated in the season, paid or not, from the
 * trips' own tags. Money: callers check Finance → view.
 */
final class ServiceSeasonCost
{
    /** @return array{label: string, from: string, to: string, trips: int, total: string, by_branch: list<array{id: ?int, name: ?string, trips: int, total: string}>, by_category: list<array{id: ?int, name: ?string, trips: int, total: string}>} */
    public static function build(int $season): array
    {
        $from = FiscalPeriod::start($season)->toDateString();
        $to = FiscalPeriod::end($season)->toDateString();
        $branches = Branch::query()->get()->keyBy('id');
        $categories = Category::query()->get()->keyBy('id');
        $byBranch = self::grouped('branch_id', $from, $to, fn (int $id) => $branches->get($id)?->localized_name);
        $byCategory = self::grouped('category_id', $from, $to, fn (int $id) => $categories->get($id)?->localized_name);

        return [
            'label' => FiscalPeriod::label($season),
            'from' => $from,
            'to' => $to,
            'trips' => array_sum(array_column($byBranch, 'trips')),
            'total' => LedgerCover::money(array_sum(array_map(fn (array $row) => LedgerCover::cents($row['total']), $byBranch))),
            'by_branch' => $byBranch,
            'by_category' => $byCategory,
        ];
    }

    /**
     * @param  callable(int): ?string  $name
     * @return list<array{id: ?int, name: ?string, trips: int, total: string}>
     */
    private static function grouped(string $column, string $from, string $to, callable $name): array
    {
        $rows = ServiceTrip::query()->toBase()
            ->whereBetween('date', [$from, $to])
            ->groupBy($column)
            ->selectRaw("{$column} as tag, count(*) as trips, sum(price) as total")
            ->get()
            ->map(fn (object $row) => [
                'id' => $row->tag === null ? null : (int) $row->tag,
                'name' => $row->tag === null ? null : $name((int) $row->tag),
                'trips' => (int) $row->trips,
                'total' => LedgerCover::money(LedgerCover::cents($row->total)),
            ])->all();
        // Dearest first; the untagged row last.
        usort($rows, fn (array $a, array $b) => [$a['id'] === null, -LedgerCover::cents($a['total'])]
            <=> [$b['id'] === null, -LedgerCover::cents($b['total'])]);

        return $rows;
    }
}
