<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\Integrity;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Doctrine\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Doctrine\Auditing\Integrity\KnownHeads;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ChainHeadsTest extends TestCase
{
    use SchemaSetupTrait;

    public function testMissingHeadsStartTheChain(): void
    {
        $this->connection()->transactional(function (Connection $connection): void {
            $heads = $this->heads();
            $heads->lock($connection, ['post_audit', 'author_audit']);
            $this->assertFalse($heads->hasMoved());
        });

        $this->assertSame([
            ['author_audit', EntryHasher::GENESIS],
            ['post_audit', EntryHasher::GENESIS],
        ], $this->storedHeads());
    }

    public function testLinkedEntriesMoveTheHead(): void
    {
        $row = ['schema_version' => 2, 'type' => 'insert', 'object_id' => '1', 'diffs' => '{}', 'created_at' => '2026-12-17 10:00:00'];

        $this->connection()->transactional(function (Connection $connection) use ($row): void {
            $heads = $this->heads();
            [$first, $previous] = $heads->link($connection, 'author_audit', $row);
            $this->assertSame(EntryHasher::GENESIS, $previous);
            $this->assertSame(EntryHasher::hash($row, EntryHasher::GENESIS), $first);

            [$second, $previous] = $heads->link($connection, 'author_audit', $row);
            $this->assertSame($first, $previous);
            $this->assertTrue($heads->hasMoved());

            $heads->save();
            $this->assertFalse($heads->hasMoved());
            $this->assertSame([['author_audit', $second]], $this->storedHeads());
        });

        // a new transaction goes on from the saved head
        $this->connection()->transactional(function (Connection $connection) use ($row): void {
            [, $previous] = $this->heads()->link($connection, 'author_audit', $row);
            $this->assertSame($this->storedHeads()[0][1], $previous);
        });
    }

    public function testHeadsAreLockedInATransactionOnly(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('in a database transaction');

        $this->heads()->lock($this->connection(), ['author_audit']);
    }

    public function testAHeadWithoutHashIsRefused(): void
    {
        $this->connection()->insert($this->chainTable(), ['audit_table' => 'author_audit', 'hash' => 'forged', 'updated_at' => '2026-12-17 10:00:00']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('holds no hash');

        $this->connection()->transactional(fn (Connection $connection) => $this->heads()->lock($connection, ['author_audit']));
    }

    public function testOnlyTheHeadsThatMovedAreSaved(): void
    {
        $row = ['schema_version' => 2, 'type' => 'insert', 'object_id' => '1', 'diffs' => '{}', 'created_at' => '2026-12-17 10:00:00'];

        $this->connection()->transactional(function (Connection $connection) use ($row): void {
            $heads = $this->heads();
            $heads->lock($connection, ['author_audit', 'post_audit']);
            $connection->executeStatement(\sprintf("UPDATE %s SET updated_at = '2000-01-01 00:00:00'", $this->chainTable()));

            $heads->link($connection, 'author_audit', $row);
            $heads->save();
            $this->assertSame(['author_audit' => false, 'post_audit' => true], $this->untouchedHeads());

            // saved heads are not written again
            $connection->executeStatement(\sprintf("UPDATE %s SET updated_at = '2000-01-01 00:00:00'", $this->chainTable()));
            $heads->save();
            $this->assertSame(['author_audit' => true, 'post_audit' => true], $this->untouchedHeads());
        });
    }

    public function testTheDatabaseSortsTheHeadsInTheOrderTheyAreLocked(): void
    {
        $connection = $this->connection();
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('PostgreSQL locks no row on a conflict: the order of the upserts does not matter.');
        }

        // "_" sorts before the digits in most collations, after them in bytes
        $tables = ['a_audit', 'a1_audit', 'A2_audit', 'ab_audit'];
        $connection->transactional(fn (Connection $connection) => $this->heads()->lock($connection, $tables));

        $sorted = $tables;
        usort($sorted, strcmp(...));
        $this->assertSame($sorted, $connection->fetchFirstColumn(\sprintf('SELECT audit_table FROM %s ORDER BY audit_table', $this->chainTable())));
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // the heads were created (upserted) in that order too
            $this->assertSame($sorted, $connection->fetchFirstColumn(\sprintf('SELECT audit_table FROM %s ORDER BY rowid', $this->chainTable())));
        }
    }

    public function testAnUnsupportedPlatformIsRefused(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLServerPlatform());
        $connection->method('isTransactionActive')->willReturn(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs MySQL, MariaDB, PostgreSQL or SQLite');

        $this->heads()->lock($connection, ['author_audit']);
    }

    public function testAHeadDeletedSinceItWasFoundIsCreatedAgain(): void
    {
        $known = new KnownHeads();
        $connection = $this->connection();
        $lock = fn () => $connection->transactional(fn (Connection $connection) => new ChainHeads($this->chainTable(), $known)->lock($connection, ['author_audit']));
        $lock();
        $lock();
        $this->assertTrue($known->has($connection, 'author_audit'));
        $connection->executeStatement(\sprintf('DELETE FROM %s', $this->chainTable()));

        $lock();
        $this->assertSame([['author_audit', EntryHasher::GENESIS]], $this->storedHeads());
        $this->assertFalse($known->has($connection, 'author_audit'), 'Created again: known once a later transaction finds it.');
    }

    public function testAHeadFoundByANestedTransactionIsNotRemembered(): void
    {
        $known = new KnownHeads();
        $connection = $this->connection();
        $lock = fn () => $connection->transactional(fn (Connection $connection) => new ChainHeads($this->chainTable(), $known)->lock($connection, ['author_audit']));
        $lock();

        // the transaction around it may have created the head, and be rolled back
        $connection->transactional($lock);
        $this->assertFalse($known->has($connection, 'author_audit'));

        $lock();
        $this->assertTrue($known->has($connection, 'author_audit'));
    }

    public function testAHeadCreatedByATransactionRolledBackIsCreatedAgain(): void
    {
        $known = new KnownHeads();
        $connection = $this->connection();
        $connection->beginTransaction();
        new ChainHeads($this->chainTable(), $known)->lock($connection, ['author_audit']);
        $connection->rollBack();

        $this->assertFalse($known->has($connection, 'author_audit'), 'A head created by this transaction is not known yet.');
        $lock = fn () => $connection->transactional(fn (Connection $connection) => new ChainHeads($this->chainTable(), $known)->lock($connection, ['author_audit']));
        $lock();
        $this->assertSame([['author_audit', EntryHasher::GENESIS]], $this->storedHeads());
        $this->assertFalse($known->has($connection, 'author_audit'));

        $lock();
        $this->assertTrue($known->has($connection, 'author_audit'), 'Found existing, then known.');
    }

    public function testAHeadThatCannotBeCreatedIsReported(): void
    {
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The insert of the head is ignored by an SQLite trigger.');
        }

        $connection->executeStatement(\sprintf('CREATE TRIGGER ignore_heads BEFORE INSERT ON %s BEGIN SELECT RAISE(IGNORE); END', $this->chainTable()));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The chain head of "author_audit" could not be created.');

        $connection->transactional(fn (Connection $connection) => $this->heads()->lock($connection, ['author_audit']));
    }

    /**
     * Whether each head still has the updated_at written by the test.
     *
     * @return array<string, bool>
     */
    private function untouchedHeads(): array
    {
        $heads = [];
        foreach ($this->connection()->fetchAllNumeric(\sprintf('SELECT audit_table, updated_at FROM %s ORDER BY audit_table', $this->chainTable())) as [$auditTable, $updatedAt]) {
            $heads[(string) $auditTable] = str_starts_with((string) $updatedAt, '2000-01-01');
        }

        return $heads;
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['integrity' => true]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
        ]);
    }

    private function heads(): ChainHeads
    {
        return new ChainHeads($this->chainTable());
    }

    /**
     * @return list<array{string, string}>
     */
    private function storedHeads(): array
    {
        return \array_map(
            static fn (array $row): array => [(string) $row[0], mb_trim((string) $row[1])],
            $this->connection()->fetchAllNumeric(\sprintf('SELECT audit_table, hash FROM %s ORDER BY audit_table', $this->chainTable())),
        );
    }

    private function chainTable(): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration->getChainTableName();
    }

    private function connection(): Connection
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager()->getConnection();
    }
}
