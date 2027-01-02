<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The read scope restricts every query, whatever its other filters.
 *
 * @internal
 */
#[Small]
final class ReadScopeTest extends TestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    public function testTheScopeIsAndedWithAFilterOfTheSameColumn(): void
    {
        $this->provider->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        });
        $reader = $this->createReader();

        $this->assertSame(['1'], $this->objectIds($reader->createQuery(Author::class)->execute()));
        $this->assertSame([], $reader->createQuery(Author::class, ['object_id' => 2])->execute(), 'A filter of the query does not widen the scope.');
        $this->assertSame(0, $reader->createQuery(Author::class, ['object_id' => 2])->count());
        $this->assertSame(['1'], $this->objectIds($reader->createQuery(Author::class, ['object_id' => 1])->execute()));
    }

    public function testResettingTheFiltersKeepsTheScope(): void
    {
        $this->provider->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        });

        $query = $this->createReader()->createQuery(Author::class, ['type' => 'update'])->resetQueryPart('filters');

        $this->assertSame([], array_filter($query->getFilters()), 'The filters of the query are reset.');
        $this->assertSame(['1'], $this->objectIds($query->execute()), 'The scope is kept.');
    }

    public function testAScopeThatResetsTheFiltersIsKept(): void
    {
        // the filters the scope drops are freed: the one it adds may take the object id of one of them
        $this->provider->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->resetQueryPart('filters');
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'));
        });

        $query = $this->createReader()->createQuery(Author::class, ['type' => 'update', 'object_id' => 2]);

        $this->assertSame([], array_filter($query->getFilters()), 'The filters of the scope are not filters of the query.');
        $this->assertSame(['1'], $this->objectIds($query->resetQueryPart('filters')->execute()));
    }

    public function testTheScopeSeesTheFiltersOfTheQuery(): void
    {
        $seen = null;
        $this->provider->getConfiguration()->setReadScope(static function (Query $query) use (&$seen): void {
            $seen = array_keys(array_filter($query->getFilters()));
        });

        $this->createReader()->createQuery(Author::class, ['object_id' => 1]);

        $this->assertSame([Query::OBJECT_ID], $seen);
    }

    public function testFiltersOfTheSameKindDoNotShareTheirParameters(): void
    {
        // both bind min_created_at: the bound of the query must not replace the one of the scope
        $this->provider->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('+1 day')));
        });

        $query = $this->createReader()->createQuery(Author::class)->addFilter(new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('-1 day')));

        $this->assertSame([], $query->execute());
        $this->assertSame(0, $query->count());
    }

    public function testTransactionEntriesKeepTheFiltersOfTheQuery(): void
    {
        $entries = $this->createReader()->createQuery(Author::class)->execute();
        $first = $entries[\count($entries) - 1]->transactionId;
        $last = $entries[0]->transactionId;
        $this->assertNotSame($first, $last);

        $query = $this->createReader()->createQuery(Author::class, ['transaction_id' => $first]);

        $this->assertSame([], $query->transactionEntries([(string) $last]), 'The entries of another transaction are not read.');
        $this->assertNotSame([], $query->transactionEntries([(string) $first]));
    }

    /**
     * @param list<Entry> $entries
     *
     * @return list<string>
     */
    private function objectIds(array $entries): array
    {
        return array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->objectId, $entries)));
    }
}
