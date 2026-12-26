<?php

namespace App\Support;

/**
 * The oldest-first rule both money ledgers share (coach fees, services):
 * a pool of paid cents covers what is owed in the order given, so each item
 * is Paid, Partial or Unpaid. An item owing nothing (0 or less) gets no
 * status. Cents are integers inside; amounts leave as 2-decimal strings.
 */
final class LedgerCover
{
    public const PAID = 'paid';

    public const PARTIAL = 'partial';

    public const UNPAID = 'unpaid';

    /**
     * @param  list<array<string, mixed>>  $items  each with an int 'cents', already in cover order (oldest first)
     * @return list<array<string, mixed>> each item plus 'covered' (int cents) and 'status' (?string), same order
     */
    public static function apply(array $items, int $pool): array
    {
        $rows = [];
        foreach ($items as $item) {
            $cover = max(0, min($pool, $item['cents']));
            $pool -= $cover;
            $rows[] = [
                ...$item,
                'covered' => $cover,
                'status' => match (true) {
                    $item['cents'] <= 0 => null,
                    $cover === $item['cents'] => self::PAID,
                    $cover > 0 => self::PARTIAL,
                    default => self::UNPAID,
                },
            ];
        }

        return $rows;
    }

    public static function cents(mixed $amount): int
    {
        return $amount === null || $amount === '' ? 0 : (int) round(((float) $amount) * 100);
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
