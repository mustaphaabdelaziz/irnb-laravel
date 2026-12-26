<?php

namespace Tests\Unit;

use App\Services\Services\ServiceBulkTrips;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ServiceBulkDatesTest extends TestCase
{
    #[Test]
    public function it_lists_the_ticked_weekdays_of_the_period_both_ends_included(): void
    {
        // 2026-12-01 is a Tuesday (ISO 2); Thursday is ISO 4.
        $this->assertSame(
            ['2026-12-01', '2026-12-03', '2026-12-08', '2026-12-10'],
            ServiceBulkTrips::dates('2026-12-01', '2026-12-10', [2, 4]),
        );
    }

    #[Test]
    public function it_crosses_months_and_years_and_reads_sunday_as_seven(): void
    {
        // 2026-12-28 and 2027-01-04 are Mondays; 2027-01-03 is a Sunday.
        $this->assertSame(['2026-12-28', '2027-01-03', '2027-01-04'], ServiceBulkTrips::dates('2026-12-28', '2027-01-05', [1, 7]));
    }

    #[Test]
    public function it_takes_string_weekdays_and_returns_nothing_without_days_or_with_an_empty_period(): void
    {
        $this->assertSame(['2026-12-01'], ServiceBulkTrips::dates('2026-12-01', '2026-12-01', ['2']));
        $this->assertSame([], ServiceBulkTrips::dates('2026-12-01', '2026-12-31', []));
        $this->assertSame([], ServiceBulkTrips::dates('2026-12-10', '2026-12-01', [1, 2, 3, 4, 5, 6, 7]));
    }

    #[Test]
    public function it_never_walks_past_the_longest_period(): void
    {
        $this->assertCount(ServiceBulkTrips::MAX_DAYS, ServiceBulkTrips::dates('2026-01-01', '2030-12-31', [1, 2, 3, 4, 5, 6, 7]));
    }
}
