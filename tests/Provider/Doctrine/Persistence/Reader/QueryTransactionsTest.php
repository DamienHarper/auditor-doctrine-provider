<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\TransactionSummary;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class QueryTransactionsTest extends TestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    private const array ENTITIES = [Author::class, Post::class, Comment::class, Tag::class];

    public function testTransactionsOfATable(): void
    {
        $query = $this->query(Post::class);
        $expected = $this->expected([$query]);

        $this->assertGreaterThan(1, \count($expected), 'The blog fixtures must have produced several transactions on posts.');
        $this->assertTrue(array_any($expected, static fn (array $summary): bool => $summary[2] > 1), 'One transaction of the fixtures must have several post entries.');
        $this->assertSame($expected, $this->describe($query->transactions(100)));
        $this->assertSame(\count($expected), $query->countTransactions());
    }

    public function testPagesOfTransactions(): void
    {
        $query = $this->query(Post::class);
        $expected = $this->expected([$query]);

        $this->assertSame(\array_slice($expected, 0, 2), $this->describe($query->transactions(2)));
        $this->assertSame(\array_slice($expected, 1, 2), $this->describe($query->transactions(2, 1)));
        $this->assertSame([], $query->transactions(2, \count($expected)));
    }

    public function testFiltersApply(): void
    {
        $query = $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, 'update'));
        $expected = $this->expected([$query]);

        $this->assertNotSame($this->expected([$this->query(Post::class)]), $expected);
        $this->assertSame($expected, $this->describe($query->transactions(100)));
        $this->assertSame(\count($expected), $query->countTransactions());
    }

    public function testNothingToRead(): void
    {
        $query = $this->query(Post::class)->addFilter(new SimpleFilter(Query::OBJECT_ID, 'none'));

        $this->assertSame([], $query->transactions(10));
        $this->assertSame(0, $query->countTransactions());
        $this->assertSame(0, Query::countTransactionsOf([]));
        $this->assertSame([], Query::transactionsOf([], 10));
    }

    public function testTransactionsAcrossTables(): void
    {
        $queries = \array_map($this->query(...), self::ENTITIES);
        $expected = $this->expected($queries);

        $perTable = array_sum(\array_map(static fn (Query $query): int => $query->countTransactions(), $queries));
        $this->assertGreaterThan(\count($expected), $perTable, 'A transaction of the fixtures must touch several tables.');
        $this->assertSame($expected, $this->describe(Query::transactionsOf($queries, 100)));
        $this->assertSame(\array_slice($expected, 1, 2), $this->describe(Query::transactionsOf($queries, 2, 1)));
        $this->assertSame(\count($expected), Query::countTransactionsOf($queries));
    }

    public function testEachTableKeepsItsOwnFilterValues(): void
    {
        $posts = $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, 'insert'));
        $comments = $this->query(Comment::class)->addFilter(new SimpleFilter(Query::TYPE, 'update'));

        $this->assertSame($this->expected([$posts, $comments]), $this->describe(Query::transactionsOf([$posts, $comments], 100)));
        $this->assertSame(\count($this->expected([$posts, $comments])), Query::countTransactionsOf([$posts, $comments]));
    }

    public function testTransactionsAcrossConnections(): void
    {
        $posts = $this->query(Post::class);
        $comments = $this->query(Comment::class);
        $expected = $this->expected([$posts, $comments]);

        // the columns of the post audit table that tell transactions, copied to a connection of its own
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $other->executeStatement(\sprintf('CREATE TABLE %s (id INTEGER PRIMARY KEY, transaction_id VARCHAR(255) NULL, created_at VARCHAR(32) NOT NULL)', $posts->getTable()));
        foreach ($posts->getConnection()->fetchAllAssociative(\sprintf('SELECT id, transaction_id, created_at FROM %s', $posts->getTable())) as $row) {
            $other->insert($posts->getTable(), $row);
        }

        $copy = new Query($posts->getTable(), $other, $posts->getTimezone()->getName());

        $this->assertSame($expected, $this->describe(Query::transactionsOf([$copy, $comments], 100)));
        $this->assertSame(\array_slice($expected, 2, 3), $this->describe(Query::transactionsOf([$copy, $comments], 3, 2)));
        $this->assertSame($posts->countTransactions() + $comments->countTransactions(), Query::countTransactionsOf([$copy, $comments]), 'A transaction is counted once per connection.');
    }

    public function testAnEntryWithoutTransactionIsATransactionOfItsOwn(): void
    {
        $query = $this->query(Post::class);
        $connection = $query->getConnection();
        $ids = \array_map(static fn (Entry $entry): int => (int) $entry->id, $query->execute());
        \assert(\count($ids) >= 2);
        $connection->executeStatement(\sprintf('UPDATE %s SET transaction_id = NULL WHERE id IN (%d, %d)', $query->getTable(), $ids[0], $ids[1]));

        $expected = $this->expected([$query]);
        $alone = array_values(array_filter($this->describe($query->transactions(100)), static fn (array $summary): bool => str_starts_with($summary[0], $query->getTable().'#')));

        $this->assertSame($expected, $this->describe($query->transactions(100)));
        $this->assertCount(2, $alone);
        $this->assertSame(\count($expected), $query->countTransactions());
        $this->assertSame(\count($this->expected([$query, $this->query(Comment::class)])), Query::countTransactionsOf([$query, $this->query(Comment::class)]));
    }

    public function testTheEntriesWithoutTransactionAreCountedUnderTheFiltersOfTheQuery(): void
    {
        $query = $this->query(Post::class);
        $entries = $query->execute();
        $kept = (string) $entries[0]->objectId;
        $other = array_values(array_filter($entries, static fn (Entry $entry): bool => $entry->objectId !== $kept));
        \assert([] !== $other);
        $query->getConnection()->executeStatement(\sprintf('UPDATE %s SET transaction_id = NULL WHERE id IN (%d, %d)', $query->getTable(), (int) $entries[0]->id, (int) $other[0]->id));

        // one of the two entries without transaction id is filtered out
        $filtered = $this->query(Post::class)->addFilter(new SimpleFilter(Query::OBJECT_ID, $kept));
        $this->assertSame(\count($this->expected([$filtered])), $filtered->countTransactions());
        $this->assertSame(\count($this->expected([$query])), $query->countTransactions());
    }

    public function testATableNotMigratedToSchemaV2(): void
    {
        $query = $this->query(Post::class);
        $expected = $this->expected([$query]);
        $this->assertSame(Query::TRANSACTION_ID, $query->getTransactionColumn());
        $query->getConnection()->executeStatement(\sprintf('ALTER TABLE %s RENAME COLUMN transaction_id TO transaction_hash', $query->getTable()));
        $query = $this->query(Post::class);

        $this->assertSame(Query::LEGACY_TRANSACTION_HASH, $query->getTransactionColumn());
        $this->assertSame($expected, $this->describe($query->transactions(100)));
        $this->assertSame(\count($expected), $query->countTransactions());
        $this->assertSame($this->byDay($query), $query->countTransactionsByDay());
    }

    public function testATableBeingMigratedToSchemaV2(): void
    {
        $query = $this->query(Post::class);
        $comments = $this->query(Comment::class);
        $expected = $this->expected([$query]);
        $both = $this->expected([$query, $comments]);
        [$converted, $legacy] = [$expected[0][0], $expected[1][0]];

        // the rows of the other transactions are not converted yet: transaction_id NULL, the old id in transaction_hash
        $connection = $query->getConnection();
        $connection->executeStatement(\sprintf('ALTER TABLE %s ADD transaction_hash VARCHAR(40) NULL', $query->getTable()));
        $connection->executeStatement(\sprintf('UPDATE %s SET transaction_hash = transaction_id, transaction_id = NULL WHERE transaction_id <> ?', $query->getTable()), [$converted]);

        $query = $this->query(Post::class);

        $this->assertSame(Query::TRANSACTION_ID, $query->getTransactionColumn());
        $this->assertSame($expected, $this->describe($query->transactions(100)), 'A row not converted yet stands for its transaction by its hash.');
        $this->assertSame(\count($expected), $query->countTransactions());
        $this->assertSame($this->byDay($query), $query->countTransactionsByDay(), 'A row not converted yet counts for its transaction.');
        $this->assertSame($both, $this->describe(Query::transactionsOf([$query, $comments], 100)));
        $this->assertSame(\count($both), Query::countTransactionsOf([$query, $comments]));

        $this->assertCount($expected[0][2], $query->transactionEntries([$converted]));
        $this->assertCount($expected[1][2], $query->transactionEntries([$legacy]));
        $entries = $query->transactionEntries([$converted, $legacy]);
        $this->assertCount($expected[0][2] + $expected[1][2], $entries);
        $this->assertSame($entries[0]->id, $query->transactionEntries([$converted, $legacy], 1)[0]->id, 'The most recent entry comes first.');
    }

    public function testEntriesOfTransactions(): void
    {
        $query = $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, 'update'));
        $all = $this->query(Post::class);
        $transactions = \array_map(static fn (TransactionSummary $summary): string => (string) $summary->transactionId, $all->transactions(100));

        $expected = array_values(array_filter($all->execute(), static fn (Entry $entry): bool => 'update' === $entry->type));
        $this->assertNotSame([], $expected);
        $this->assertSame(\array_map(static fn (Entry $entry): ?int => $entry->id, $expected), \array_map(static fn (Entry $entry): ?int => $entry->id, $query->transactionEntries($transactions)), 'The filters of the query apply.');
        $this->assertCount(1, $query->transactionEntries($transactions, 1));
        $this->assertSame([], $query->transactionEntries([]));
    }

    public function testTransactionsOfTheSameInstant(): void
    {
        $queries = [$this->query(Post::class), $this->query(Comment::class)];
        foreach ($queries as $query) {
            $query->getConnection()->executeStatement(\sprintf("UPDATE %s SET created_at = '2030-01-01 10:00:00'", $query->getTable()));
        }

        $expected = $this->expected($queries);
        $this->assertGreaterThan(2, \count($expected));
        $this->assertSame($expected, $this->describe(Query::transactionsOf($queries, 100)), 'Transactions of the same instant are ordered by transaction id.');
        $this->assertSame(\array_slice($expected, 1, 2), $this->describe(Query::transactionsOf($queries, 2, 1)));
        $this->assertSame(\array_slice($this->expected([$queries[0]]), 1, 2), $this->describe($queries[0]->transactions(2, 1)));
    }

    public function testFiltersOnSeveralValuesAcrossTables(): void
    {
        $posts = $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, ['insert', 'update']));
        $comments = $this->query(Comment::class)->addFilter(new SimpleFilter(Query::TYPE, ['insert', 'remove']));

        $this->assertSame($this->expected([$posts, $comments]), $this->describe(Query::transactionsOf([$posts, $comments], 100)));
        $this->assertSame(\count($this->expected([$posts, $comments])), Query::countTransactionsOf([$posts, $comments]));
    }

    public function testShallowAndDeepPagesOfALargeTable(): void
    {
        $query = $this->query(Post::class);
        $this->addTransactions($query, 10_050);
        $expected = $this->expected([$query]);

        // shallow pages walk the entries most recent first, over several batches; each one ends at another place of a
        // group of transactions of the same instant, whose ids run the other way of their entries
        foreach ([9_970, 9_971, 9_972] as $offset) {
            $this->assertSame(\array_slice($expected, $offset, 20), $this->describe($query->transactions(20, $offset)), \sprintf('Page at offset %d.', $offset));
        }

        // deep pages group the whole table
        $this->assertSame(\array_slice($expected, 9_995, 20), $this->describe($query->transactions(20, 9_995)));
        $this->assertSame(\array_slice($expected, -5), $this->describe($query->transactions(20, \count($expected) - 5)));
        $this->assertSame(\count($expected), $query->countTransactions());
    }

    public function testDeepPagesGroupTheTable(): void
    {
        // the fixtures behind 10,050 more recent transactions, two of their entries without transaction id
        $query = $this->query(Post::class);
        $ids = \array_map(static fn (Entry $entry): int => (int) $entry->id, (clone $query)->addFilter(new SimpleFilter(Query::TYPE, ['insert', 'update']))->execute());
        \assert(\count($ids) >= 2);
        $query->getConnection()->executeStatement(\sprintf('UPDATE %s SET transaction_id = NULL WHERE id IN (%d, %d)', $query->getTable(), $ids[0], $ids[1]));
        $this->addTransactions($query, 10_050, '2099-01-01 00:00:00');

        foreach ([$this->query(Post::class), $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, ['insert', 'update']))] as $deep) {
            $expected = \array_slice($this->expected([$deep]), 10_040);
            $this->assertCount(2, array_filter($expected, static fn (array $summary): bool => str_starts_with($summary[0], $deep->getTable().'#')));
            $this->assertSame($expected, $this->describe($deep->transactions(100, 10_040)));
        }

        $query->getConnection()->executeStatement(\sprintf('ALTER TABLE %s RENAME COLUMN transaction_id TO transaction_hash', $query->getTable()));
        $v1 = $this->query(Post::class);
        $this->assertSame(Query::LEGACY_TRANSACTION_HASH, $v1->getTransactionColumn());
        $this->assertSame(\array_slice($this->expected([$v1]), 10_040), $this->describe($v1->transactions(100, 10_040)), 'A table not migrated to schema v2.');
    }

    public function testAPageOfVeryLargeTransactionsGroupsTheTable(): void
    {
        // one recent transaction too large for a walk of the first page (26 characters: CHAR(26) on PostgreSQL pads)
        $query = $this->query(Post::class);
        $large = mb_str_pad('LARGE', 26, '0');
        $this->addTransactions($query, 3_600, '2099-01-01 00:00:00', $large);
        $expected = $this->expected([$query]);

        $this->assertSame([$large, 3_600], [$expected[0][0], $expected[0][2]]);
        $this->assertSame(\array_slice($expected, 0, 20), $this->describe($query->transactions(20)));
    }

    public function testPagesByCursor(): void
    {
        $query = $this->query(Post::class);
        $connection = $query->getConnection();
        $this->addTransactions($query, 30, '2099-01-01 00:00:00');
        $entries = $this->query(Post::class)->execute();
        $this->assertGreaterThan(40, \count($entries));

        // two entries without transaction id, and an old transaction that wrote again later: its old entries come
        // after the cursor of the transactions listed after it, and belong to the first page
        $connection->executeStatement(\sprintf('UPDATE %s SET transaction_id = NULL WHERE id IN (%d, %d)', $query->getTable(), (int) $entries[3]->id, (int) $entries[40]->id));
        $old = end($entries);
        $connection->executeStatement(\sprintf("UPDATE %s SET created_at = '2100-01-01 00:00:00' WHERE id = %d", $query->getTable(), (int) $old->id));

        foreach ([$this->query(Post::class), $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, ['insert', 'update']))] as $paged) {
            $expected = $this->expected([$paged]);
            foreach ([1, 3, 7] as $size) {
                $this->assertSame($expected, $this->describe($this->readByCursor($paged, $size)), \sprintf('Pages of %d.', $size));
            }
        }
    }

    public function testCursorPagesOfALargeTable(): void
    {
        $query = $this->query(Post::class);
        $this->addTransactions($query, 10_050);
        $expected = $this->expected([$query]);
        $summaries = $query->transactions(3, 9_993);

        // each cursor at another place of a group of transactions of the same instant
        foreach ($summaries as $index => $summary) {
            $this->assertSame(\array_slice($expected, 9_994 + $index, 20), $this->describe($query->transactionsAfter($summary, 20)));
        }

        // a page larger than a batch of the walk, whose checks run by chunks
        $this->assertSame(\array_slice($expected, 11, 1_500), $this->describe($query->transactionsAfter($query->transactions(1, 10)[0], 1_500)));

        $last = $query->transactions(1, \count($expected) - 1);
        $this->assertSame([], $query->transactionsAfter($last[0], 20), 'Nothing comes after the last transaction.');
    }

    public function testCursorPagesOfATableBeingMigrated(): void
    {
        $query = $this->query(Post::class);
        $expected = $this->expected([$query]);
        $converted = $expected[0][0];
        $connection = $query->getConnection();
        $connection->executeStatement(\sprintf('ALTER TABLE %s ADD transaction_hash VARCHAR(40) NULL', $query->getTable()));
        $connection->executeStatement(\sprintf('UPDATE %s SET transaction_hash = transaction_id, transaction_id = NULL WHERE transaction_id <> ?', $query->getTable()), [$converted]);

        $this->assertSame($expected, $this->describe($this->readByCursor($this->query(Post::class), 2)), 'The table is grouped.');
    }

    public function testCursorAfterAVeryLargeTransaction(): void
    {
        // the walk after the cursor meets the 3,600 entries of the cursor's transaction first: it groups the table
        $query = $this->query(Post::class);
        $this->addTransactions($query, 3_600, '2099-01-01 00:00:00', mb_str_pad('LARGE', 26, '0'));
        $expected = $this->expected([$query]);
        $first = $query->transactions(1);

        $this->assertSame(\array_slice($expected, 1, 20), $this->describe($query->transactionsAfter($first[0], 20)));
    }

    public function testCursorOfATransactionGone(): void
    {
        $query = $this->query(Post::class);
        $expected = $this->expected([$query]);
        $cursor = $query->transactions(1, 1)[0];
        $query->getConnection()->executeStatement(\sprintf('DELETE FROM %s WHERE transaction_id = ?', $query->getTable()), [$cursor->transactionId]);

        $this->assertSame(\array_slice($expected, 2, 2), $this->describe($query->transactionsAfter($cursor, 2)), 'The cursor stands at its date.');
    }

    public function testCursorOfATransactionWrittenSince(): void
    {
        // the transaction of the cursor writes again after its page was read: the cursor stays where it was listed
        $query = $this->query(Post::class);
        $expected = $this->expected([$query]);
        $cursor = $query->transactions(1, 1)[0];
        $query->getConnection()->executeStatement(\sprintf("UPDATE %s SET created_at = '2100-01-01 00:00:00' WHERE transaction_id = ?", $query->getTable()), [$cursor->transactionId]);

        $this->assertSame(\array_slice($expected, 2, 3), $this->describe($query->transactionsAfter($cursor, 3)));
    }

    public function testCursorOfAnotherTable(): void
    {
        $query = $this->query(Post::class);

        $this->expectException(InvalidArgumentException::class);
        $query->transactionsAfter(new TransactionSummary(null, 1, 'comment_audit', new \DateTimeImmutable(), 1), 2);
    }

    public function testInvalidCursorPage(): void
    {
        $query = $this->query(Post::class);

        $this->expectException(InvalidArgumentException::class);
        $query->transactionsAfter($query->transactions(1)[0], 0);
    }

    public function testTransactionsByDay(): void
    {
        // the entries of the fixtures spread over two days, every other one on the second: a transaction that writes on
        // both days counts on each; two entries without transaction id count one each
        $query = $this->query(Post::class);
        $connection = $query->getConnection();
        $connection->executeStatement(\sprintf("UPDATE %s SET created_at = '2030-01-01 23:59:59' WHERE id %% 2 = 0", $query->getTable()));
        $connection->executeStatement(\sprintf("UPDATE %s SET created_at = '2030-01-02 00:00:01' WHERE id %% 2 = 1", $query->getTable()));

        $ids = \array_map(static fn (Entry $entry): int => (int) $entry->id, $query->execute());
        \assert(\count($ids) >= 2);
        $connection->executeStatement(\sprintf('UPDATE %s SET transaction_id = NULL WHERE id IN (%d, %d)', $query->getTable(), $ids[0], $ids[1]));

        $expected = $this->byDay($query);
        $this->assertSame(['2030-01-01', '2030-01-02'], array_keys($expected));
        $this->assertGreaterThan(\count($this->expected([$query])), array_sum($expected), 'A transaction of the fixtures must write on both days.');
        $this->assertSame($expected, $query->countTransactionsByDay());

        $updates = $this->query(Post::class)->addFilter(new SimpleFilter(Query::TYPE, 'update'));
        $this->assertNotSame($expected, $this->byDay($updates));
        $this->assertSame($this->byDay($updates), $updates->countTransactionsByDay(), 'The filters of the query apply.');

        $this->assertSame([], $this->query(Post::class)->addFilter(new SimpleFilter(Query::OBJECT_ID, 'none'))->countTransactionsByDay());
    }

    public function testInvalidPage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->query(Post::class)->transactions(0);
    }

    private function query(string $entity): Query
    {
        return $this->createReader()->createQuery($entity, ['page_size' => null]);
    }

    /**
     * Adds $count update entries from $at backwards: by default transactions of one entry each, by groups of three of the
     * same instant, where the most recent entry (highest id) has the lowest transaction id; with $transactionId, one
     * transaction whose entries share the instant $at.
     */
    private function addTransactions(Query $query, int $count, string $at = '2020-01-01 00:00:00', ?string $transactionId = null): void
    {
        $connection = $query->getConnection();
        $model = $connection->fetchAssociative(\sprintf('SELECT * FROM %s ORDER BY id DESC', $query->getTable()));
        $this->assertIsArray($model);
        unset($model['id']);
        $columns = array_keys($model);

        $base = new \DateTimeImmutable($at);
        foreach (array_chunk(range(0, $count - 1), 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $i) {
                $values[] = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
                $row = [
                    'type' => 'update',
                    'transaction_id' => $transactionId ?? \sprintf('W%025d', $count - $i),
                    'created_at' => $base->modify(\sprintf('-%d seconds', null === $transactionId ? intdiv($i, 3) : 0))->format('Y-m-d H:i:s'),
                ] + $model;
                foreach ($columns as $column) {
                    $params[] = $row[$column];
                }
            }

            $connection->executeStatement(\sprintf('INSERT INTO %s (%s) VALUES %s', $query->getTable(), implode(', ', $columns), implode(', ', $values)), $params);
        }
    }

    /**
     * Transactions computed from the entries the queries read: key, date of the most recent entry, number of entries.
     *
     * @param list<Query> $queries
     *
     * @return list<array{string, string, int}>
     */
    private function expected(array $queries): array
    {
        $transactions = [];
        $order = [];
        foreach ($queries as $query) {
            foreach ((clone $query)->resetQueryPart('limit')->execute() as $entry) {
                $key = $entry->transactionId ?? $query->getTable().'#'.$entry->id;
                $date = max($entry->createdAt->format('Y-m-d H:i:s.u'), $transactions[$key][1] ?? '');
                $transactions[$key] = [$key, $date, ($transactions[$key][2] ?? 0) + 1];
                // most recent first, then by transaction id; entries without transaction id last, by table and id
                $order[$key] = [$date, $entry->transactionId ?? '', null === $entry->transactionId ? $query->getTable() : '', null === $entry->transactionId ? (int) $entry->id : 0];
            }
        }

        uksort($transactions, static fn (string $a, string $b): int => $order[$b] <=> $order[$a]);

        return array_values($transactions);
    }

    /**
     * Reads every transaction of the query by pages of $size, each one after the last transaction of the previous one.
     *
     * @return list<TransactionSummary>
     */
    private function readByCursor(Query $query, int $size): array
    {
        $summaries = $query->transactions($size);
        $page = $summaries;
        while (\count($page) === $size) {
            $this->assertLessThan(1_000, \count($summaries), 'The pages come to an end.');
            $page = $query->transactionsAfter($page[$size - 1], $size);
            $summaries = [...$summaries, ...$page];
        }

        return $summaries;
    }

    /**
     * Number of transactions by day computed from the entries the query reads, days in ascending order.
     *
     * @return array<string, int>
     */
    private function byDay(Query $query): array
    {
        $keys = [];
        foreach ((clone $query)->resetQueryPart('limit')->execute() as $entry) {
            $keys[$entry->createdAt->format('Y-m-d')][$entry->transactionId ?? $query->getTable().'#'.$entry->id] = true;
        }

        ksort($keys);

        return \array_map(\count(...), $keys);
    }

    /**
     * @param list<TransactionSummary> $summaries
     *
     * @return list<array{string, string, int}>
     */
    private function describe(array $summaries): array
    {
        return \array_map(static fn (TransactionSummary $summary): array => [$summary->key(), $summary->createdAt->format('Y-m-d H:i:s.u'), $summary->entries], $summaries);
    }
}
