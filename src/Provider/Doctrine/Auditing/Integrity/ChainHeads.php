<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Tests\Provider\Doctrine\Auditing\Integrity\ChainHeadsTest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Heads of the chained audit tables written by one database transaction.
 *
 * The head of an audit table (a row of the chain table) holds the hash of its last entry. A transaction locks the
 * heads of the tables it writes to (SELECT … FOR UPDATE) before its first chained entry, so that the entries of
 * concurrent transactions are chained one transaction after the other: the lock is held until the COMMIT, and the ids
 * of the entries follow the chain. The heads known up front are locked at once, in the order of their names, so that
 * two transactions never wait for each other; a table found later is locked when its first entry is linked.
 *
 * save() writes the heads that moved: it must run in the same database transaction, before the COMMIT.
 *
 * A head is only locked once it exists: a locking read of a missing row would lock the gap where concurrent
 * transactions create it, and they would deadlock (InnoDB). A head not known to exist yet (KnownHeads, per provider)
 * is first created if missing, by a statement that leaves an existing one as it is.
 *
 * SQLite has no row lock: a transaction that has written to the database holds its write lock until the COMMIT,
 * which serializes the writers the same way.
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

    public function __construct(private readonly string $chainTable, ?KnownHeads $known = null)
    {
        $this->known = $known ?? new KnownHeads();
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
        ksort($missing, SORT_STRING);

        $unknown = array_filter($missing, fn (string $auditTable): bool => !$this->known->has($connection, $auditTable));
        if ([] !== $unknown) {
            // A table chained for the first time (or created by a migration, which writes no rows) gets its head at
            // the start of the chain. The heads found by a read without lock are left to the locking read below, so
            // that the rows of existing heads are only ever locked in one order, the one of the database (see
            // createHeads() for MySQL). A concurrent transaction creating the same head creates nothing.
            $absent = array_diff_key($unknown, $this->existing($connection, $unknown));
            if ([] !== $absent) {
                $this->createHeads($connection, $absent);
            }

            $this->known->add($connection, $unknown);
        }

        $missing = $this->read($connection, $missing);
        if ([] === $missing) {
            return;
        }

        // deleted since they were found: created again
        $this->known->forget($connection, $missing);
        $this->createHeads($connection, $missing);
        $missing = $this->read($connection, $missing);
        if ([] !== $missing) {
            throw new \LogicException(\sprintf('The chain head of "%s" could not be created.', implode('", "', $missing)));
        }

        $this->known->add($connection, $missing);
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
     * The hash of the head of a locked table.
     */
    public function head(Connection $connection, string $auditTable): string
    {
        $key = $this->key($connection, $auditTable);
        if (!isset($this->heads[$key])) {
            throw new \LogicException(\sprintf('The chain head of "%s" is not locked.', $auditTable));
        }

        return $this->heads[$key][2];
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
     * The heads of $auditTables that exist, read without lock.
     *
     * @param array<string, string> $auditTables by lowercased name
     *
     * @return array<string, true> by lowercased name
     */
    private function existing(Connection $connection, array $auditTables): array
    {
        $existing = [];
        $found = $connection->fetchFirstColumn(
            \sprintf('SELECT audit_table FROM %s WHERE audit_table IN (?)', $this->chainTable),
            [array_values($auditTables)],
            [ArrayParameterType::STRING],
        );
        foreach ($found as $auditTable) {
            $existing[mb_strtolower((string) $auditTable)] = true;
        }

        return $existing;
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
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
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
     * Creates the missing heads at the start of their chain.
     *
     * On MySQL, the heads are created and committed on a connection of their own, among the ones it does not find:
     * an upsert in the audited transaction would lock the row of a head created meanwhile (hidden by the snapshot of
     * REPEATABLE READ) out of the order of the locking read, and two transactions could deadlock. MariaDB refuses to
     * lock in REPEATABLE READ a row committed after the snapshot of the transaction: there, as on PostgreSQL and
     * SQLite (which lock no row on a conflict), they are created in the audited transaction.
     *
     * @param array<string, string> $auditTables by lowercased name
     */
    private function createHeads(Connection $connection, array $auditTables): void
    {
        $platform = $connection->getDatabasePlatform();
        if (!$platform instanceof AbstractMySQLPlatform) {
            $this->insertHeads($connection, $auditTables, ' ON CONFLICT (audit_table) DO NOTHING');

            return;
        }

        if ($platform instanceof MariaDBPlatform) {
            $this->insertHeads($connection, $auditTables, ' ON DUPLICATE KEY UPDATE hash = hash');

            return;
        }

        $creator = DriverManager::getConnection($connection->getParams(), $connection->getConfiguration());

        try {
            $absent = array_diff_key($auditTables, $this->existing($creator, $auditTables));
            if ([] !== $absent) {
                $this->insertHeads($creator, $absent, ' ON DUPLICATE KEY UPDATE hash = hash');
            }
        } finally {
            $creator->close();
        }
    }

    /**
     * @param array<string, string> $auditTables
     */
    private function insertHeads(Connection $connection, array $auditTables, string $conflict): void
    {
        $updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        foreach ($auditTables as $auditTable) {
            $connection->executeStatement(
                \sprintf('INSERT INTO %s (audit_table, hash, updated_at) VALUES (?, ?, ?)%s', $this->chainTable, $conflict),
                [$auditTable, EntryHasher::GENESIS, $updatedAt],
            );
        }
    }

    private function assertTransaction(Connection $connection): void
    {
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('The entries of a chained audit table must be written in a database transaction of its storage connection: store the audit table on the connection of the entity manager it audits.');
        }
    }

    private function key(Connection $connection, string $auditTable): string
    {
        return spl_object_id($connection).'.'.mb_strtolower($auditTable);
    }
}
