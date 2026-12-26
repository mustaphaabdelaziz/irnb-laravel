<?php

namespace Tests\Unit;

use App\Support\LedgerCover;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LedgerCoverTest extends TestCase
{
    private static function statuses(array $rows): array
    {
        return array_map(fn (array $row) => $row['status'], $rows);
    }

    #[Test]
    public function a_pool_covers_the_items_in_the_order_given(): void
    {
        $rows = LedgerCover::apply([
            ['key' => 'a', 'cents' => 1000],
            ['key' => 'b', 'cents' => 1000],
            ['key' => 'c', 'cents' => 0],
            ['key' => 'd', 'cents' => 500],
        ], 1500);

        $this->assertSame(['a', 'b', 'c', 'd'], array_map(fn (array $row) => $row['key'], $rows));
        $this->assertSame([1000, 500, 0, 0], array_map(fn (array $row) => $row['covered'], $rows));
        $this->assertSame([LedgerCover::PAID, LedgerCover::PARTIAL, null, LedgerCover::UNPAID], self::statuses($rows));
    }

    #[Test]
    public function an_empty_or_negative_pool_covers_nothing(): void
    {
        $this->assertSame([LedgerCover::UNPAID], self::statuses(LedgerCover::apply([['cents' => 700]], 0)));
        $this->assertSame([0], array_map(fn (array $row) => $row['covered'], LedgerCover::apply([['cents' => 700]], -300)));
    }

    #[Test]
    public function a_pool_bigger_than_what_is_owed_pays_everything(): void
    {
        $rows = LedgerCover::apply([['cents' => 1000], ['cents' => 250]], 5000);

        $this->assertSame([LedgerCover::PAID, LedgerCover::PAID], self::statuses($rows));
        $this->assertSame([1000, 250], array_map(fn (array $row) => $row['covered'], $rows));
    }

    #[Test]
    public function cents_and_money_round_trip(): void
    {
        $this->assertSame(0, LedgerCover::cents(null));
        $this->assertSame(0, LedgerCover::cents(''));
        $this->assertSame(150000, LedgerCover::cents('1500.00'));
        $this->assertSame(1235, LedgerCover::cents('12.345'));
        $this->assertSame('1234.56', LedgerCover::money(123456));
        $this->assertSame('-0.50', LedgerCover::money(-50));
    }
}
