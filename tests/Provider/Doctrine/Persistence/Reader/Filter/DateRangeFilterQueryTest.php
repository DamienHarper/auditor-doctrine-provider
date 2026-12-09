<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * DateRangeFilter on the audit table.
 *
 * @internal
 */
#[Small]
final class DateRangeFilterQueryTest extends TestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    public function testTheLastSecondOfARangeIsIncluded(): void
    {
        // only SQLite keeps the microseconds of created_at: the other platforms store whole seconds
        $matching = $this->countWithCreatedAt($this->keepsMicroseconds() ? '2026-12-31 23:59:59.500000' : '2026-12-31 23:59:59');

        $this->assertSame(1, $matching('2026-12-31 00:00:00', '2026-12-31 23:59:59.999999'), 'An entry of the last second is included.');
        $this->assertSame(1, $matching('2026-12-31 23:59:59', null), 'A bound without microseconds includes its whole second.');
        $this->assertSame(0, $matching('2027-01-01 00:00:00', null));
    }

    public function testBoundsWithMicrosecondsSplitASecond(): void
    {
        if (!$this->keepsMicroseconds()) {
            $this->markTestSkipped('Only SQLite keeps the microseconds of created_at.');
        }

        $matching = $this->countWithCreatedAt('2026-12-31 23:59:59.500000');

        $this->assertSame(0, $matching('2026-12-31 23:59:59.600000', null), 'A minimum with microseconds leaves out the earlier entries of its second.');
        $this->assertSame(0, $matching(null, '2026-12-31 23:59:59.400000'), 'A maximum with microseconds leaves out the later entries of its second.');
        $this->assertSame(1, $matching('2026-12-31 23:59:59.400000', '2026-12-31 23:59:59.600000'));
    }

    /**
     * Without microseconds: what MySQL, MariaDB and PostgreSQL store, or a legacy row kept as written in the text of SQLite.
     */
    #[TestWith(['2026-12-31 23:59:59.000000'])]
    #[TestWith(['2026-12-31 23:59:59'])]
    public function testBothBoundsIncludeAnEntryOfTheirOwnSecond(string $createdAt): void
    {
        $matching = $this->countWithCreatedAt($createdAt);

        $this->assertSame(1, $matching(null, '2026-12-31 23:59:59'));
        $this->assertSame(1, $matching('2026-12-31 23:59:59', null));
        $this->assertSame(1, $matching('2026-12-31 23:59:59', '2026-12-31 23:59:59'));
    }

    private function keepsMicroseconds(): bool
    {
        return $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection()->getDatabasePlatform() instanceof SQLitePlatform;
    }

    /**
     * @return \Closure(?string, ?string): int the number of entries between the bounds, among one entry created at $createdAt
     */
    private function countWithCreatedAt(string $createdAt): \Closure
    {
        $reader = $this->createReader();
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $id = $reader->createQuery(Author::class)->execute()[0]->id;
        $connection->executeStatement(\sprintf('UPDATE %s SET created_at = ? WHERE id = ?', $reader->getEntityAuditTableName(Author::class)), [$createdAt, $id]);

        return static fn (?string $min, ?string $max): int => $reader
            ->createQuery(Author::class)
            ->addFilter(new SimpleFilter(Query::ID, (string) $id))
            ->addFilter(new DateRangeFilter(Query::CREATED_AT, null === $min ? null : new \DateTimeImmutable($min), null === $max ? null : new \DateTimeImmutable($max)))
            ->count()
        ;
    }
}
