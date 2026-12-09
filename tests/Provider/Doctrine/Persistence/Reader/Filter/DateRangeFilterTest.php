<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class DateRangeFilterTest extends TestCase
{
    public function testBoundsKeepTheirMicroseconds(): void
    {
        $filter = new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('2026-12-31 00:00:00'), new \DateTimeImmutable('2026-12-31 23:59:59.999999'));

        $this->assertSame([
            'sql' => 'created_at >= :min_created_at AND created_at <= :max_created_at',
            'params' => [
                'min_created_at' => '2026-12-31 00:00:00',
                'max_created_at' => '2026-12-31 23:59:59.999999',
            ],
        ], $filter->getSQL());

        // a maximum always carries microseconds, a minimum when it has some
        $this->assertSame(
            ['min_created_at' => '2026-12-31 00:00:00.250000', 'max_created_at' => '2026-12-31 23:59:59.000000'],
            new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('2026-12-31 00:00:00.25'), new \DateTimeImmutable('2026-12-31 23:59:59'))->getSQL()['params'],
        );
    }
}
