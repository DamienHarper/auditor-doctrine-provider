<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\CreatedAtFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class CreatedAtFilterTest extends TestCase
{
    public function testBoundsAreConvertedToTheTimezoneOfTheQuery(): void
    {
        $query = new Query('post_audit', $this->createStub(Connection::class), 'Europe/Paris');
        $filter = new CreatedAtFilter(new \DateTimeImmutable('2026-12-01 10:00:00.750', new \DateTimeZone('UTC')), new \DateTimeImmutable('2026-12-02 00:00:00', new \DateTimeZone('UTC')));

        $this->assertSame(Query::CREATED_AT, $filter->getName());
        $this->assertSame([
            'sql' => 'at.created_at >= :created_at_since AND at.created_at < :created_at_until',
            'params' => [
                'created_at_since' => '2026-12-01 11:00:00.750000',
                'created_at_until' => '2026-12-02 01:00:00',
            ],
        ], $filter->getSQLForQuery($query));
    }

    public function testOneBound(): void
    {
        $query = new Query('post_audit', $this->createStub(Connection::class), 'UTC');

        $this->assertSame(['sql' => 'at.created_at < :created_at_until', 'params' => ['created_at_until' => '2026-12-02 00:00:00']], new CreatedAtFilter(until: new \DateTimeImmutable('2026-12-02', new \DateTimeZone('UTC')))->getSQLForQuery($query));
        $this->assertSame(['sql' => '1 = 1', 'params' => []], new CreatedAtFilter()->getSQLForQuery($query));
    }

    public function testNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreatedAtFilter(new \DateTimeImmutable('2026-12-01'))->getSQL();
    }

    public function testSinceMustBeBeforeUntil(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CreatedAtFilter(new \DateTimeImmutable('2026-12-02'), new \DateTimeImmutable('2026-12-01'));
    }
}
