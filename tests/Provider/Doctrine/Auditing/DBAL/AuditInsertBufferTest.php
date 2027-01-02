<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DBAL;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditInsertBuffer;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Statement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class AuditInsertBufferTest extends TestCase
{
    private StatementLoggerMiddleware $logger;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->logger = new StatementLoggerMiddleware();
        $configuration = new Configuration();
        $configuration->setMiddlewares([$this->logger]);

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $this->createAuditTable('author_audit');
        $this->createAuditTable('post_audit');
        $this->logger->clear();
    }

    public function testRowsAreWrittenByASingleStatementOnFlush(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);
        $buffer->add($this->connection, 'author_audit', $this->row('3'), 100);

        $this->assertCount(3, $buffer);
        $this->assertSame([], $this->logger->statementsStartingWith('INSERT'), 'Nothing is written before the flush.');

        $buffer->flush();

        $this->assertCount(1, $this->logger->statementsStartingWith('INSERT'));
        $this->assertSame(['1', '2', '3'], $this->objectIds('author_audit'), 'Rows are written in the order they were added.');
    }

    /**
     * pdo_pgsql prepares a statement on the server: preparing one for every flush of a single entity costs two round
     * trips.
     */
    public function testASingleRowIsWrittenByAStatementPreparedOnce(): void
    {
        $buffer = new AuditInsertBuffer();
        foreach (['1', '2', '3'] as $objectId) {
            $buffer->add($this->connection, 'author_audit', $this->row($objectId), 100);
            $buffer->flush();
        }

        $buffer->add($this->connection, 'post_audit', $this->row('4'), 100);
        $buffer->flush();

        $this->assertCount(2, $this->logger->statementsStartingWith('INSERT'), 'One statement per table.');
        $this->assertSame(['1', '2', '3'], $this->objectIds('author_audit'));
        $this->assertSame(['4'], $this->objectIds('post_audit'));
    }

    public function testTheStatementOfASingleRowIsPreparedAgainOnANewConnection(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'auditor');
        $configuration = new Configuration();
        $configuration->setMiddlewares([$this->logger]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path], $configuration);

        try {
            $this->createAuditTable('author_audit', $connection);
            $this->logger->clear();
            $buffer = new AuditInsertBuffer();
            $buffer->add($connection, 'author_audit', $this->row('1'), 100);
            $buffer->flush();

            // a statement prepared before would write on the closed connection
            $connection->close();
            $buffer->add($connection, 'author_audit', $this->row('2'), 100);
            $buffer->flush();

            $this->assertCount(2, $this->logger->statementsStartingWith('INSERT'));
            $this->assertSame(['1', '2'], $this->objectIds('author_audit', $connection));
        } finally {
            $connection->close();
            unlink($path);
        }
    }

    /**
     * A kept statement holds its native connection, and so the database connection, open.
     */
    public function testTheStatementsOfAClosedConnectionAreDroppedAtTheNextWrite(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'auditor');
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

        try {
            $this->createAuditTable('author_audit', $connection);
            $buffer = new AuditInsertBuffer();
            $buffer->add($connection, 'author_audit', $this->row('1'), 100);
            $buffer->flush();
            $native = \WeakReference::create($connection->getNativeConnection());
            $connection->close();

            $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);
            $buffer->flush();
            gc_collect_cycles();

            $this->assertNull($native->get(), 'The native connection is released.');
            $this->assertFalse($connection->isConnected(), 'The closed connection is not opened again.');
        } finally {
            $connection->close();
            unlink($path);
        }
    }

    public function testTheStatementsOfAReplacedNativeConnectionAreDroppedAtTheNextWrite(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'auditor');
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

        try {
            $this->createAuditTable('author_audit', $connection);
            $buffer = new AuditInsertBuffer();
            $buffer->add($connection, 'author_audit', $this->row('1'), 100);
            $buffer->flush();
            $native = \WeakReference::create($connection->getNativeConnection());
            $connection->close();
            $connection->executeQuery('SELECT 1'); // reconnects

            $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);
            $buffer->flush();
            gc_collect_cycles();

            $this->assertNull($native->get(), 'The previous native connection is released.');
        } finally {
            $connection->close();
            unlink($path);
        }
    }

    public function testTheLeastRecentlyUsedStatementIsDroppedPastAHundred(): void
    {
        $prepared = new \ArrayObject();
        $connection = $this->preparingConnection($prepared, new \ArrayObject());
        $buffer = new AuditInsertBuffer();
        $write = static function (string $table) use ($buffer, $connection): void {
            $buffer->add($connection, $table, ['1'], 100, ['object_id']);
            $buffer->flush();
        };

        for ($i = 0; $i < 100; ++$i) {
            $write('t'.$i.'_audit');
        }

        $write('t0_audit');   // used again: t1 is now the least recently used
        $write('t100_audit'); // drops t1
        $write('t0_audit');
        $this->assertCount(101, $prepared);

        $write('t1_audit');
        $this->assertCount(102, $prepared, 'The statement of t1 was dropped.');
    }

    public function testAKeptStatementDoesNotKeepTheValuesOfItsLastRow(): void
    {
        $bound = new \ArrayObject();
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->preparingConnection(new \ArrayObject(), $bound), 'author_audit', $this->row('1'), 100);
        $buffer->flush();

        $this->assertSame(array_fill(1, \count(AuditInsertBuffer::COLUMNS), null), $bound->getArrayCopy());
    }

    public function testAStatementIsPreparedAgainForOtherColumns(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->flush();
        $columns = array_values(array_diff(AuditInsertBuffer::COLUMNS, ['extra_data']));
        $buffer->add($this->connection, 'author_audit', array_values(array_diff_key($this->row('2'), [6 => null])), 100, $columns);
        $buffer->flush();

        $this->assertCount(2, $this->logger->statementsStartingWith('INSERT'));
        $this->assertSame(['1', '2'], $this->objectIds('author_audit'));
    }

    public function testForgottenStatementsArePreparedAgain(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->flush();
        $buffer->forgetStatements();
        $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);
        $buffer->flush();

        $this->assertCount(2, $this->logger->statementsStartingWith('INSERT'));
        $this->assertSame(['1', '2'], $this->objectIds('author_audit'));
    }

    public function testEveryColumnIsWrittenAsGiven(): void
    {
        $buffer = new AuditInsertBuffer();
        $row = $this->row('42');
        $buffer->add($this->connection, 'author_audit', $row, 100);
        $buffer->flush();

        $written = $this->connection->fetchAssociative('SELECT '.implode(', ', AuditInsertBuffer::COLUMNS).' FROM author_audit');
        $this->assertIsArray($written);
        $this->assertSame(array_combine(AuditInsertBuffer::COLUMNS, $row), $written);
    }

    public function testRowsAreSplitIntoStatementsOfAtMostThePlatformLimit(): void
    {
        $buffer = new AuditInsertBuffer();
        for ($i = 1; $i <= 250; ++$i) {
            $buffer->add($this->connection, 'author_audit', $this->row((string) $i), 1_000);
        }

        $buffer->flush();

        $this->assertCount(3, $this->logger->statementsStartingWith('INSERT'), 'SQLite: at most 99 rows per statement.');
        $this->assertSame(250, $this->countRows('author_audit'));
        $this->assertSame(\array_map(\strval(...), range(1, 250)), $this->objectIds('author_audit'));
    }

    public function testEachAuditTableIsWrittenByItsOwnStatementInTheOrderOfTheirFirstRow(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'post_audit', $this->row('1'), 100);
        $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);
        $buffer->add($this->connection, 'post_audit', $this->row('3'), 100);

        $buffer->flush();

        $inserts = $this->logger->statementsStartingWith('INSERT');
        $this->assertCount(2, $inserts);
        $this->assertStringStartsWith('INSERT INTO post_audit ', $inserts[0]);
        $this->assertStringStartsWith('INSERT INTO author_audit ', $inserts[1]);
        $this->assertSame(['1', '3'], $this->objectIds('post_audit'));
        $this->assertSame(['2'], $this->objectIds('author_audit'));
    }

    public function testRowsOfEachConnectionAreWrittenOnThatConnection(): void
    {
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createAuditTable('author_audit', $other);

        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->add($other, 'author_audit', $this->row('2'), 100);
        $buffer->flush();

        $this->assertSame(['1'], $this->objectIds('author_audit'));
        $this->assertSame(['2'], $this->objectIds('author_audit', $other));
    }

    public function testFlushClearsTheBuffer(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->flush();

        $this->assertCount(0, $buffer);

        $this->logger->clear();
        $buffer->flush();

        $this->assertSame([], $this->logger->statementsStartingWith('INSERT'), 'A second flush writes nothing.');
        $this->assertSame(1, $this->countRows('author_audit'));
    }

    public function testFlushOfAnEmptyBufferWritesNothing(): void
    {
        new AuditInsertBuffer()->flush();

        $this->assertSame([], $this->logger->statementsStartingWith('INSERT'));
    }

    public function testDiscardWritesNothing(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->discard();

        $this->assertCount(0, $buffer);

        $buffer->flush();

        $this->assertSame([], $this->logger->statementsStartingWith('INSERT'));
        $this->assertSame(0, $this->countRows('author_audit'));
    }

    public function testReachingTheBatchSizeFlushesEarly(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 3);
        $buffer->add($this->connection, 'post_audit', $this->row('2'), 3);
        $this->assertSame(0, $this->countRows('author_audit') + $this->countRows('post_audit'));

        $buffer->add($this->connection, 'author_audit', $this->row('3'), 3);

        $this->assertCount(0, $buffer, 'The batch size counts the rows of every audit table.');
        $this->assertSame(['1', '3'], $this->objectIds('author_audit'));
        $this->assertSame(['2'], $this->objectIds('post_audit'));

        $buffer->add($this->connection, 'author_audit', $this->row('4'), 3);
        $buffer->flush();

        $this->assertSame(['1', '3', '4'], $this->objectIds('author_audit'));
        $this->assertCount(3, $this->logger->statementsStartingWith('INSERT'));
    }

    public function testAFailingFlushPropagatesAndClearsTheBuffer(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'missing_audit', $this->row('1'), 100);

        try {
            $buffer->flush();
            $this->fail('The flush must fail.');
        } catch (TableNotFoundException) {
        }

        $this->assertCount(0, $buffer);
        $buffer->flush();
    }

    public function testAFailingEarlyFlushIsRethrownByTheNextFlush(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 2);

        // the early flush runs while the audit entry is persisted, where the auditor ignores exceptions
        $buffer->add($this->connection, 'missing_audit', $this->row('2'), 2);

        $this->assertCount(0, $buffer);

        $buffer->add($this->connection, 'author_audit', $this->row('3'), 2);
        $buffer->add($this->connection, 'author_audit', $this->row('4'), 2);

        $this->assertCount(0, $buffer, 'Rows added after a failure are ignored.');

        try {
            $buffer->flush();
            $this->fail('The flush must rethrow the failure of the early flush.');
        } catch (TableNotFoundException) {
        }

        $this->assertSame(['1'], $this->objectIds('author_audit'), 'Rows added after the failure are not written.');

        // the failure is reported once: the buffer can be used again
        $buffer->add($this->connection, 'author_audit', $this->row('5'), 100);
        $buffer->flush();

        $this->assertSame(['1', '5'], $this->objectIds('author_audit'));
    }

    public function testFailDropsTheRowsAndKeepsTheFirstFailure(): void
    {
        $first = new \RuntimeException('first');
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'author_audit', $this->row('1'), 100);
        $buffer->fail($first);
        $buffer->fail(new \RuntimeException('second'));
        $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);

        $this->assertCount(0, $buffer);

        try {
            $buffer->flush();
            $this->fail('The flush must rethrow the first failure.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame($first, $runtimeException);
        }

        $this->assertSame([], $this->objectIds('author_audit'));
    }

    public function testDiscardForgetsAFailingEarlyFlush(): void
    {
        $buffer = new AuditInsertBuffer();
        $buffer->add($this->connection, 'missing_audit', $this->row('1'), 1);
        $buffer->discard();

        $buffer->flush();

        $buffer->add($this->connection, 'author_audit', $this->row('2'), 100);
        $buffer->flush();

        $this->assertSame(['2'], $this->objectIds('author_audit'));
    }

    /**
     * MySQL and MariaDB reject a statement larger than max_allowed_packet (64 MiB by default since MySQL 8.0, as
     * low as 1 MiB on older or tuned servers).
     */
    public function testStatementsAreSplitWhenTheirValuesExceedTheByteCap(): void
    {
        $statements = new \ArrayObject();
        $connection = $this->recordingConnection(new MySQLPlatform(), $statements);

        $buffer = new AuditInsertBuffer();
        $large = str_repeat('x', 400 * 1_024);
        $huge = str_repeat('x', 2 * 1_024 * 1_024);
        foreach ([$large, $large, $large, $huge, 'small'] as $i => $diffs) {
            $row = $this->row((string) $i);
            $row[5] = $diffs;
            $buffer->add($connection, 'author_audit', $row, 10_000);
        }

        $buffer->flush();

        $columns = \count(AuditInsertBuffer::COLUMNS);
        $this->assertSame(
            [2 * $columns, $columns, $columns, $columns],
            \array_map(static fn (array $statement): int => \count($statement[1]), $statements->getArrayCopy()),
            'A statement closes before its values exceed 1 MiB, a larger row is written alone.',
        );
    }

    public function testTheByteCapCountsBytesNotCharacters(): void
    {
        $statements = new \ArrayObject();
        $connection = $this->recordingConnection(new MySQLPlatform(), $statements);

        $buffer = new AuditInsertBuffer();
        // 600 KiB, 300 Ki characters
        $multibyte = str_repeat('é', 300 * 1_024);
        foreach ([$multibyte, $multibyte] as $i => $diffs) {
            $row = $this->row((string) $i);
            $row[5] = $diffs;
            $buffer->add($connection, 'author_audit', $row, 10_000);
        }

        $buffer->flush();

        $this->assertCount(2, $statements);
    }

    #[DataProvider('provideStatementsFollowThePlatformCases')]
    public function testStatementsFollowThePlatform(AbstractPlatform $platform, int $maxRows, string $jsonPlaceholder): void
    {
        $statements = new \ArrayObject();
        $connection = $this->recordingConnection($platform, $statements);

        $buffer = new AuditInsertBuffer();
        for ($i = 1; $i <= $maxRows + 1; ++$i) {
            $buffer->add($connection, 'author_audit', $this->row((string) $i), 10_000);
        }

        $buffer->flush();

        $this->assertCount(2, $statements);
        $columns = \count(AuditInsertBuffer::COLUMNS);
        $this->assertCount($maxRows * $columns, $statements[0][1]);
        $this->assertCount($columns, $statements[1][1]);

        $row = \sprintf('(?, ?, ?, ?, ?, %1$s, %1$s, ?, %1$s, ?)', $jsonPlaceholder);
        $this->assertSame(
            'INSERT INTO author_audit (schema_version, type, object_id, discriminator, transaction_id, diffs, extra_data, blame_id, blame, created_at) VALUES '.$row,
            $statements[1][0],
        );
        $this->assertSame($maxRows + 1, mb_substr_count($statements[0][0], '('), 'The column list and one group of placeholders per row.');
    }

    /**
     * @return iterable<string, array{AbstractPlatform, int, string}>
     */
    public static function provideStatementsFollowThePlatformCases(): iterable
    {
        yield 'PostgreSQL' => [new PostgreSQLPlatform(), 500, '?::jsonb'];

        yield 'MySQL' => [new MySQLPlatform(), 500, '?'];

        yield 'MariaDB' => [new MariaDBPlatform(), 500, '?'];

        yield 'other platform' => [new SQLServerPlatform(), 99, '?'];
    }

    /**
     * A connection of $platform that records the SQL and the values of every statement it runs, prepared or not.
     *
     * @param \ArrayObject<int, array{string, list<mixed>}> $statements
     */
    private function recordingConnection(AbstractPlatform $platform, \ArrayObject $statements): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getNativeConnection')->willReturn(new \stdClass());
        $connection->method('isConnected')->willReturn(true);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params) use ($statements): int {
            $statements[] = [$sql, array_values($params)];

            return 1;
        });
        $connection->method('prepare')->willReturnCallback(function (string $sql) use ($statements): Statement {
            $values = new \ArrayObject();
            $statement = $this->createStub(Statement::class);
            $statement->method('bindValue')->willReturnCallback(static function (int $position, mixed $value) use ($values): void {
                $values[$position - 1] = $value;
            });
            $statement->method('executeStatement')->willReturnCallback(static function () use ($sql, $values, $statements): int {
                $statements[] = [$sql, $values->getArrayCopy()];
                $values->exchangeArray([]);

                return 1;
            });

            return $statement;
        });

        return $connection;
    }

    /**
     * A connection on SQLite that records the SQL of the statements it prepares, and the values last bound to them.
     *
     * @param \ArrayObject<int, string> $prepared
     * @param \ArrayObject<int, mixed>  $bound    by position
     */
    private function preparingConnection(\ArrayObject $prepared, \ArrayObject $bound): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLitePlatform());
        $connection->method('getNativeConnection')->willReturn(new \stdClass());
        $connection->method('isConnected')->willReturn(true);
        $connection->method('prepare')->willReturnCallback(function (string $sql) use ($prepared, $bound): Statement {
            $prepared[] = $sql;
            $statement = $this->createStub(Statement::class);
            $statement->method('bindValue')->willReturnCallback(static function (int $position, mixed $value) use ($bound): void {
                $bound[$position] = $value;
            });

            return $statement;
        });

        return $connection;
    }

    /**
     * @return list<mixed>
     */
    private function row(string $objectId): array
    {
        return [
            2,
            'insert',
            $objectId,
            null,
            '01JD0000000000000000000000',
            '{"fullname":{"new":"John"}}',
            null,
            '1',
            '{"username":"dark.vador"}',
            '2026-01-01 00:00:00.000000',
        ];
    }

    private function createAuditTable(string $table, ?Connection $connection = null): void
    {
        ($connection ?? $this->connection)->executeStatement(\sprintf(
            'CREATE TABLE %s (id INTEGER PRIMARY KEY AUTOINCREMENT, schema_version INTEGER NOT NULL, type VARCHAR(11) NOT NULL, object_id VARCHAR(255) NOT NULL, discriminator VARCHAR(255) DEFAULT NULL, transaction_id VARCHAR(26) DEFAULT NULL, diffs CLOB DEFAULT NULL, extra_data CLOB DEFAULT NULL, blame_id VARCHAR(255) DEFAULT NULL, blame CLOB DEFAULT NULL, created_at DATETIME NOT NULL)',
            $table,
        ));
    }

    private function countRows(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    /**
     * @return list<string>
     */
    private function objectIds(string $table, ?Connection $connection = null): array
    {
        /** @var list<string> */
        return ($connection ?? $this->connection)->fetchFirstColumn('SELECT object_id FROM '.$table.' ORDER BY id');
    }
}
