<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Tests\Provider\Doctrine\Auditing\DBAL\StatementLoggerMiddleware;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class QueryIterateTest extends TestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    public function testIterateReturnsGenerator(): void
    {
        $this->assertInstanceOf(\Generator::class, $this->createAuthorQuery()->iterate());
    }

    public function testIterateYieldsTheSameRowsAsExecute(): void
    {
        $entries = $this->createAuthorQuery()->execute();
        $rows = iterator_to_array($this->createAuthorQuery()->iterate(), false);

        $this->assertNotEmpty($entries, 'The blog fixtures must have produced author audit entries.');
        $this->assertCount(\count($entries), $rows);
        $this->assertSame(
            \array_map(static fn (Entry $entry): string => $entry->objectId, $entries),
            \array_map(static fn (array $row): string => (string) $row['object_id'], $rows),
        );
    }

    public function testIterateYieldsAssociativeArrays(): void
    {
        $rows = iterator_to_array($this->createAuthorQuery()->iterate(), false);

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('type', $row);
            $this->assertArrayHasKey('object_id', $row);
            $this->assertArrayHasKey('created_at', $row);
        }
    }

    public function testIterateYieldsRawStringForCreatedAt(): void
    {
        $rows = iterator_to_array($this->createAuthorQuery()->iterate(), false);

        $this->assertNotEmpty($rows);
        $this->assertIsString($rows[0]['created_at'], 'iterate() must yield raw string for created_at, not DateTimeImmutable');
    }

    public function testIterateRespectsFilters(): void
    {
        $objectId = $this->createAuthorQuery()->execute()[0]->objectId;

        $query = $this->createAuthorQuery();
        $query->addFilter(new SimpleFilter(Query::OBJECT_ID, $objectId));

        $rows = iterator_to_array($query->iterate(), false);

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame($objectId, (string) $row['object_id']);
        }
    }

    public function testIterateYieldsNothingOnEmptyResult(): void
    {
        $query = $this->createAuthorQuery();
        $query->addFilter(new SimpleFilter(Query::OBJECT_ID, 'nonexistent'));

        $this->assertCount(0, iterator_to_array($query->iterate(), false));
    }

    public function testIterateReadsLargeTablesInTheOrderOfTheQuery(): void
    {
        // more rows than one batch of iterate(), by groups of ten of the same instant, some without transaction id
        $this->addEntries($this->createAuthorQuery(), 2_345);

        $orders = [
            'default order' => static fn (Query $query): Query => $query,
            'ascending ids' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::ID, 'ASC'),
            'ascending dates' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::CREATED_AT, 'ASC')->addOrderBy(Query::ID, 'ASC'),
            'order of the root histories' => static fn (Query $query): Query => $query
                ->sortNullTransactionIdAsEmpty()
                ->resetOrderBy()
                ->addOrderBy(Query::CREATED_AT, 'DESC')
                ->addOrderBy(Query::TRANSACTION_ID, 'DESC')
                ->addOrderBy(Query::ID, 'DESC'),
            'transaction ids, nulls sorted by the platform' => static fn (Query $query): Query => $query
                ->resetOrderBy()
                ->addOrderBy(Query::CREATED_AT, 'DESC')
                ->addOrderBy(Query::TRANSACTION_ID, 'DESC')
                ->addOrderBy(Query::ID, 'DESC'),
            'mixed directions' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::CREATED_AT, 'DESC')->addOrderBy(Query::ID, 'ASC'),
            'limit and offset' => static fn (Query $query): Query => $query->limit(1_500, 700),
            'limit and offset past the end' => static fn (Query $query): Query => $query->limit(1_500, 1_900),
            'order not ending with the id' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::OBJECT_ID, 'DESC'),
        ];

        // without the id, tied rows come in any order: none may be lost nor read twice
        $orders['order by date alone'] = static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::CREATED_AT, 'DESC');

        foreach ($orders as $name => $order) {
            $expected = \array_map(static fn (Entry $entry): int => (int) $entry->id, $order($this->createAuthorQuery())->execute());
            $rows = iterator_to_array($order($this->createAuthorQuery())->iterate());

            $ids = \array_map(static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : 0, $rows);
            if (\in_array($name, ['order by date alone', 'order not ending with the id'], true)) {
                sort($expected);
                sort($ids);
            }

            $this->assertSame($expected, $ids, $name);
            $this->assertSame(array_keys($expected), array_keys($rows), $name.': keys follow each other across batches.');
        }
    }

    public function testIterateReadsByBatches(): void
    {
        $logger = new StatementLoggerMiddleware();
        $configuration = new Configuration();
        $configuration->setMiddlewares([$logger]);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $connection->executeStatement('CREATE TABLE author_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, object_id VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL)');
        for ($i = 0; $i < 2_500; ++$i) {
            $connection->insert('author_audit', ['object_id' => (string) $i, 'created_at' => '2020-01-01 00:00:00']);
        }

        $query = new Query('author_audit', $connection, 'UTC')->addOrderBy(Query::CREATED_AT)->addOrderBy(Query::ID);
        $logger->clear();
        $this->assertCount(2_500, iterator_to_array($query->iterate()));
        $this->assertCount(3, $logger->statementsStartingWith('SELECT'), 'Rows are read by batches of 1,000.');

        $logger->clear();
        $this->assertCount(2_500, iterator_to_array(new Query('author_audit', $connection, 'UTC')->addOrderBy(Query::OBJECT_ID)->iterate()));
        $this->assertCount(1, $logger->statementsStartingWith('SELECT'), 'An order that does not end with the id is read in one statement.');

        $logger->clear();
        $this->assertCount(1_000, iterator_to_array((clone $query)->limit(1_000)->iterate()));
        $this->assertCount(1, $logger->statementsStartingWith('SELECT'), 'No statement is run past the limit.');
    }

    public function testIterateNeedsTheColumnsItPagesBy(): void
    {
        // SQLite returns the column names as the table declares them
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE author_audit (ID INTEGER PRIMARY KEY AUTOINCREMENT, object_id VARCHAR(255) NOT NULL)');
        for ($i = 0; $i < 1_001; ++$i) {
            $connection->insert('author_audit', ['object_id' => (string) $i]);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rows of "author_audit" have no "id" column to page by.');
        iterator_to_array(new Query('author_audit', $connection, 'UTC')->addOrderBy(Query::ID)->iterate());
    }

    /**
     * Adds $count entries copied from the most recent one, by groups of ten of the same instant; one in three has no
     * transaction id.
     */
    private function addEntries(Query $query, int $count): void
    {
        $connection = $query->getConnection();
        $model = $connection->fetchAssociative(\sprintf('SELECT * FROM %s ORDER BY id DESC', $query->getTable()));
        $this->assertIsArray($model);
        unset($model['id']);
        $columns = array_keys($model);

        $base = new \DateTimeImmutable('2020-01-01 00:00:00');
        foreach (array_chunk(range(0, $count - 1), 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $i) {
                $values[] = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
                $row = [
                    'transaction_id' => 0 === $i % 3 ? null : \sprintf('W%025d', $i % 4),
                    'created_at' => $base->modify(\sprintf('-%d seconds', intdiv($i, 10)))->format('Y-m-d H:i:s'),
                ] + $model;
                foreach ($columns as $column) {
                    $params[] = $row[$column];
                }
            }

            $connection->executeStatement(\sprintf('INSERT INTO %s (%s) VALUES %s', $query->getTable(), implode(', ', $columns), implode(', ', $values)), $params);
        }
    }

    private function createAuthorQuery(): Query
    {
        return $this->createReader()->createQuery(Author::class, ['page_size' => null]);
    }
}
