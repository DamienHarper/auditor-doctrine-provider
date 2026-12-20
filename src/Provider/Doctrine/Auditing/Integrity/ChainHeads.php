<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Tests\Provider\Doctrine\Auditing\Integrity\ChainHeadsTest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Heads of the chained audit tables written by one database transaction.
 *
 * The head of an audit table (a row of the chain table) holds the hash of its last entry. A transaction locks the
 * heads of the tables it writes to (SELECT … FOR UPDATE) before its first chained entry, so that the entries of
 * concurrent transactions are chained one transaction after the other: the lock is held until the COMMIT, and the ids
 * of the entries follow the chain. The heads known up front are locked at once, in the byte order of their names (the
 * order of the index of the chain table), so that two transactions never wait for each other; a table found later is
 * locked when its first entry is linked.
 *
 * save() writes the heads that moved: it must run in the same database transaction, before the COMMIT.
 *
 * A head is only locked once it exists: a locking read of a missing row would lock the gap where concurrent
 * transactions create it, and they would deadlock (InnoDB). A head not known to exist yet (KnownHeads, per provider)
 * is first created if missing, by a statement that leaves an existing one as it is.
 *
 * SQLite has no row lock: the heads are "locked" by a statement that writes them unchanged, which takes the write lock
 * of the database before they are read (a transaction that reads first, then writes, fails when another one writes
 * meanwhile, busy timeout or not); held until the COMMIT, it serializes the writers the same way.
 *
 * @internal
 *
 * @see ChainHeadsTest
 */
final class ChainHeads
{
    /**
     * Heads read or moved, by connection and lowercased table: connection, table, hash, whether it moved.
     *
     * @var array<string, array{Connection, string, string, bool}>
     */
    private array $heads = [];

    private readonly KnownHeads $known;

    /**
     * Ids of the transactions whose entries are committed with $connection.
     *
     * @var array<string, true>
     */
    private array $transactionIds = [];

    /**
     * @param null|Connection $connection the connection whose transaction is committed (a flush):
     *                                    the heads of another connection are refused, null when any is accepted
     */
    public function __construct(private readonly string $chainTable, ?KnownHeads $known = null, private readonly ?Connection $connection = null)
    {
        $this->known = $known ?? new KnownHeads();
    }

    /**
     * Records a transaction whose entries are committed with the connection of these heads.
     */
    public function addTransaction(string $transactionId): void
    {
        $this->transactionIds[$transactionId] = true;
    }

    /**
     * Whether the entries of the transaction are committed with the connection of these heads.
     */
    public function hasTransaction(mixed $transactionId): bool
    {
        return \is_string($transactionId) && isset($this->transactionIds[$transactionId]);
    }

    /**
     * Whether the heads of the chained tables of $connection can be locked: an entry written on another connection
     * than the one whose transaction is committed would be committed apart from it.
     */
    public function accepts(Connection $connection): bool
    {
        return !$this->connection instanceof Connection || $this->connection === $connection;
    }

    /**
     * Locks the heads of the given audit tables (names as they appear in SQL) that are not locked yet, creating the
     * missing ones at the start of the chain.
     *
     * @param iterable<string> $auditTables
     */
    public function lock(Connection $connection, iterable $auditTables): void
    {
        $missing = [];
        foreach ($auditTables as $auditTable) {
            if (!isset($this->heads[$this->key($connection, $auditTable)])) {
                $missing[mb_strtolower($auditTable)] = $auditTable;
            }
        }

        if ([] === $missing) {
            return;
        }

        self::assertSupportedPlatform($connection->getDatabasePlatform());
        $this->assertTransaction($connection);
        // in the byte order of the names: the order of the index of the chain table (a binary collation on MySQL and
        // MariaDB), in which the locking read locks the rows, so that the upserts of existing heads lock them in the
        // same order (PostgreSQL locks no row on a conflict, SQLite none at all)
        uasort($missing, strcmp(...));

        $unknown = array_filter($missing, fn (string $auditTable): bool => !$this->known->has($connection, $auditTable));
        if ([] !== $unknown) {
            // A table chained for the first time (or created by a migration, which writes no rows) gets its head at
            // the start of the chain; an existing head is left as it is. A concurrent transaction creating the same
            // head waits for this one, then creates nothing. Only the heads found existing become known: one created
            // here is rolled back with the transaction if it fails, and the next one creates it again. The known heads
            // are upserted too: an upsert locks an existing head at once (MySQL, MariaDB), so the heads are all locked
            // by the upserts, in byte order, never some by the upserts and the others by the locking read after them.
            $existing = $this->createHeads($connection, $missing);
            if (1 === $connection->getTransactionNestingLevel()) {
                // remembered by the outermost transaction only, which commits once the entries are written: a nested
                // one may find a head created by an earlier statement of the transaction around it, rolled back with it
                $this->known->add($connection, $existing);
            }
        }

        $missing = $this->read($connection, $missing);
        if ([] === $missing) {
            return;
        }

        // deleted since they were found: created again (known again once a later transaction finds them)
        $this->known->forget($connection, $missing);
        $this->createHeads($connection, $missing);
        $missing = $this->read($connection, $missing);
        if ([] !== $missing) {
            throw new \LogicException(\sprintf('The chain head of "%s" could not be created.', implode('", "', $missing)));
        }
    }

    /**
     * Links an entry to the chain of its table: returns its hash and the one of the entry before it, and moves the
     * head. The head is locked first if needed.
     *
     * @param array<string, mixed> $row the columns of the entry, as written
     *
     * @return array{string, string} hash, previous hash
     *
     * @throws InvalidArgumentException when a column of the entry cannot be read
     */
    public function link(Connection $connection, string $auditTable, array $row): array
    {
        [$hash, $previous] = $this->next($connection, $auditTable, $row);
        $this->move($connection, $auditTable, $hash);

        return [$hash, $previous];
    }

    /**
     * The hash an entry gets linked to the chain of its table, and the one of the entry before it, without moving
     * the head (move() does, once the entry is written). The head is locked first if needed.
     *
     * @param array<string, mixed> $row the columns of the entry, as written
     *
     * @return array{string, string} hash, previous hash
     *
     * @throws InvalidArgumentException when a column of the entry cannot be read
     */
    public function next(Connection $connection, string $auditTable, array $row): array
    {
        $key = $this->key($connection, $auditTable);
        if (!isset($this->heads[$key])) {
            $this->lock($connection, [$auditTable]);
        }

        $previous = $this->heads[$key][2];

        return [EntryHasher::hash($row, $previous), $previous];
    }

    /**
     * Moves the head of a locked table to the hash of the entry just written.
     */
    public function move(Connection $connection, string $auditTable, string $hash): void
    {
        $key = $this->key($connection, $auditTable);
        if (!isset($this->heads[$key])) {
            throw new \LogicException(\sprintf('The chain head of "%s" is not locked.', $auditTable));
        }

        $this->heads[$key][2] = $hash;
        $this->heads[$key][3] = true;
    }

    /**
     * Writes the heads that moved: one statement prepared, executed for each table.
     */
    public function save(): void
    {
        $updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        // one statement prepared per connection, executed for each head
        $statements = [];
        foreach ($this->heads as $key => [$connection, $auditTable, $hash, $moved]) {
            if (!$moved) {
                continue;
            }

            $statement = $statements[spl_object_id($connection)] ??= $connection->prepare(\sprintf('UPDATE %s SET hash = ?, updated_at = ? WHERE audit_table = ?', $this->chainTable));
            $statement->bindValue(1, $hash);
            $statement->bindValue(2, $updatedAt);
            $statement->bindValue(3, $auditTable);
            $statement->executeStatement();
            $this->heads[$key][3] = false;
        }
    }

    /**
     * Whether a head moved since it was read or saved.
     */
    public function hasMoved(): bool
    {
        return array_any($this->heads, static fn (array $head): bool => $head[3]);
    }

    /**
     * Refuses a platform whose locking and upsert statements are not known: MySQL, MariaDB, PostgreSQL and SQLite only.
     *
     * @throws \LogicException
     */
    public static function assertSupportedPlatform(AbstractPlatform $platform): void
    {
        if (!$platform instanceof AbstractMySQLPlatform && !$platform instanceof PostgreSQLPlatform && !$platform instanceof SQLitePlatform) {
            throw new \LogicException(\sprintf('The integrity of the audit tables needs MySQL, MariaDB, PostgreSQL or SQLite: %s is not supported.', $platform::class));
        }
    }

    /**
     * Reads and locks the heads of $auditTables, and returns the tables without head.
     *
     * @param array<string, string> $auditTables by lowercased name, sorted
     *
     * @return array<string, string>
     */
    private function read(Connection $connection, array $auditTables): array
    {
        $sql = \sprintf('SELECT audit_table, hash FROM %s WHERE audit_table IN (?) ORDER BY audit_table', $this->chainTable);
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // the write lock of the database, taken (or waited for) before the heads are read
            $connection->executeStatement(\sprintf('UPDATE %s SET hash = hash WHERE audit_table IN (?)', $this->chainTable), [array_values($auditTables)], [ArrayParameterType::STRING]);
        } else {
            $sql .= ' FOR UPDATE';
        }

        $rows = $connection->executeQuery($sql, [array_values($auditTables)], [ArrayParameterType::STRING])->fetchAllNumeric();
        foreach ($rows as [$auditTable, $hash]) {
            \assert(\is_string($auditTable) && \is_string($hash));
            $hash = mb_trim($hash);
            if (!EntryHasher::isHash($hash)) {
                throw new \LogicException(\sprintf('The chain head of "%s" holds no hash: it was modified.', $auditTable));
            }

            $lowercased = mb_strtolower($auditTable);
            if (isset($auditTables[$lowercased])) {
                $this->heads[$this->key($connection, $auditTables[$lowercased])] = [$connection, $auditTables[$lowercased], $hash, false];
                unset($auditTables[$lowercased]);
            }
        }

        return $auditTables;
    }

    /**
     * Creates the missing heads at the start of their chain, and returns the tables whose head already existed. On
     * MySQL and MariaDB, the row found is locked for update at once: the shared lock INSERT IGNORE takes on a row
     * created meanwhile would deadlock with the FOR UPDATE that follows.
     *
     * @param array<string, string> $auditTables
     *
     * @return list<string>
     */
    private function createHeads(Connection $connection, array $auditTables): array
    {
        $conflict = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? ' ON DUPLICATE KEY UPDATE hash = hash'
            : ' ON CONFLICT (audit_table) DO NOTHING';   // PostgreSQL, SQLite

        $updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $existing = [];
        foreach ($auditTables as $auditTable) {
            $inserted = $connection->executeStatement(
                \sprintf('INSERT INTO %s (audit_table, hash, updated_at) VALUES (?, ?, ?)%s', $this->chainTable, $conflict),
                [$auditTable, EntryHasher::GENESIS, $updatedAt],
            );
            // no row inserted: it existed (on MySQL with PDO::MYSQL_ATTR_FOUND_ROWS, 1 either way: never known, then)
            if (0 === (int) $inserted) {
                $existing[] = $auditTable;
            }
        }

        return $existing;
    }

    private function assertTransaction(Connection $connection): void
    {
        // another connection may have a transaction of its own open: committed apart from the one committed here
        if (!$this->accepts($connection) || !$connection->isTransactionActive()) {
            throw new \LogicException('The entries of a chained audit table must be written in a database transaction of its storage connection: store the audit table on the connection of the entity manager it audits.');
        }
    }

    private function key(Connection $connection, string $auditTable): string
    {
        return spl_object_id($connection).'.'.mb_strtolower($auditTable);
    }
}
