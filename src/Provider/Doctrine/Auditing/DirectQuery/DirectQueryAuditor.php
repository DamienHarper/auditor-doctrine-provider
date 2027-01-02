<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorConnection;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditorTest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDB1052Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Watches the UPDATE, DELETE and TRUNCATE statements run on the tables of the audited entities outside of a flush
 * ("direct queries": DQL, the query builder of DBAL, SQL run on the connection), which the unit of work never sees.
 *
 * With `direct_queries: 'warn'`, each such statement is reported by a warning on the logger of the provider once
 * it has run, when it changed rows. With `'audit'`, the rows it is about to change are read first, with its own condition (and locked,
 * `SELECT … FOR UPDATE`, where the platform has it), then it runs, then the rows of an UPDATE are read again by
 * identifier. Each row changed gives an entry, built by the code of the flush from a copy of the entity filled with
 * the row (never managed by the entity manager), marked `"direct": true` and written when the database transaction
 * is committed. A statement run outside of a transaction runs in one, so that it is not committed without its
 * entries. Once a statement has run, a DirectQueryEvent tells what became of it.
 *
 * @internal
 *
 * @see DirectQueryAuditorTest
 */
final class DirectQueryAuditor
{
    /** Identifiers per statement when the rows of an UPDATE are read again. */
    private const int CHUNK_SIZE = 500;

    /** Statements kept once read. */
    private const int CACHE_SIZE = 100;

    /**
     * Per connection of the driver: the connection of its entity manager, and the audited entities by table.
     *
     * @var \WeakMap<AuditorConnection, array{string, ?Connection, array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}>}>
     */
    private \WeakMap $tables;

    /**
     * Per connection of the driver (MySQL, MariaDB without INSERT … RETURNING): `innodb_autoinc_lock_mode` and
     * `auto_increment_increment`.
     *
     * @var \WeakMap<AuditorConnection, array{int, int}>
     */
    private \WeakMap $autoIncrements;

    /**
     * Per connection of the driver: the schema (database on MySQL) its unqualified names are in.
     *
     * @var \WeakMap<AuditorConnection, string>
     */
    private \WeakMap $defaultSchemas;

    /**
     * Statements read, by SQL and platform kind (the same statements come back: prepared statements, loops).
     *
     * @var array<string, ?SqlStatement>
     */
    private array $statements = [];

    /** @var array<string, string> the statements of the warnings, without their literals */
    private array $redacted = [];

    public function __construct(private readonly DoctrineProvider $provider)
    {
        $this->tables = new \WeakMap();
        $this->defaultSchemas = new \WeakMap();
        $this->autoIncrements = new \WeakMap();
    }

    /**
     * Whether direct queries are watched at all.
     */
    public function isEnabled(): bool
    {
        return $this->configuration()->watchesDirectQueries();
    }

    /**
     * The statement when it is an UPDATE, DELETE, TRUNCATE or INSERT statement on the table of audited entities, null
     * otherwise. With $collectionDeletion (a DELETE while a flush deletes a replaced collection with orphanRemoval), it
     * is returned whatever the mode of the audited entities: the connection tells it from a direct query.
     */
    public function inspect(AuditorConnection $driverConnection, string $sql, bool $collectionDeletion = false): ?DirectWrite
    {
        if (!$collectionDeletion && !$this->isEnabled()) {
            return null;
        }

        [$connection, $tables] = $this->tablesOf($driverConnection);
        if (!$connection instanceof Connection || [] === $tables) {
            return null;
        }

        $statement = $this->parse($sql, $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform);
        if (!$statement instanceof SqlStatement) {
            return null;
        }

        foreach ($statement->tables as $table) {
            $found = $tables[$table] ?? $this->inDefaultSchema($tables, $connection, $driverConnection, $table);
            if (null === $found) {
                continue;
            }

            [$entityManager, $classes] = $found;
            // a statement on several tables is looked at for the first one whose entities do not ignore it
            $entities = array_values(array_filter(\array_map(static fn (ClassMetadata $meta): string => $meta->getName(), $classes), $this->provider->isAudited(...)));
            $mode = [] === $entities ? Configuration::DIRECT_QUERIES_IGNORE : $this->modeOf($entities);
            if (Configuration::DIRECT_QUERIES_IGNORE === $mode && (!$collectionDeletion || [] === $entities)) {
                continue;
            }

            // the rows of an INSERT are read through a RETURNING clause where the database has one; the statement of
            // the application, which returns no row, is run with it
            $runSql = null;
            if (SqlStatement::INSERT === $statement->kind && Configuration::DIRECT_QUERIES_AUDIT === $mode && null === $statement->unsupported && !$statement->returning && $this->hasInsertReturning($connection)) {
                $runSql = mb_substr($sql, 0, $statement->insertEnd ?? mb_strlen($sql, '8bit'), '8bit')."\nRETURNING *";
            }

            return new DirectWrite($statement, $sql, $connection, $table, $entityManager, $classes, $statement->unsupported, $driverConnection->getAuditorDriver(), $runSql, $driverConnection);
        }

        return null;
    }

    /**
     * Runs the statement ($execute), reporting its changes first.
     *
     * @template T
     *
     * @param \Closure(): T                    $execute
     * @param array<int|string, mixed>         $parameters values bound to the statement, by position (from 1) or name
     * @param array<int|string, ParameterType> $types      their types
     *
     * @return T
     */
    public function run(DirectWrite $write, \Closure $execute, array $parameters = [], array $types = []): mixed
    {
        $entities = array_values(array_filter($write->entityNames(), $this->provider->isAudited(...)));
        if ($write->collectionDeletion) {
            return $this->auditCollectionDeletion($write, $entities, $execute, $parameters, $types);
        }

        $mode = $this->modeOf($entities);
        if ([] === $entities || Configuration::DIRECT_QUERIES_IGNORE === $mode) {
            return $this->withoutReturnedRows($write, $execute());
        }

        if (Configuration::DIRECT_QUERIES_AUDIT === $mode) {
            return $this->audit($write, $entities, $execute, $parameters, $types);
        }

        $result = $this->withoutReturnedRows($write, $execute());
        $rows = $this->changedRows($write, $result);
        if (null === $rows || $rows > 0) {
            $this->provider->getLogger()->warning('A direct {type} statement on "{table}" changed rows of {entities} outside of a flush: its changes are not audited.', [
                'type' => mb_strtoupper($write->statement->kind),
                'table' => $write->table,
                'entities' => implode(', ', $entities),
                'rows' => $rows,
                'sql' => $this->redact($write),
            ]);
        }

        $this->dispatch($write, $entities, DirectQueryOutcome::Reported);

        return $result;
    }

    /**
     * Forgets the tables of the audited entities, the connections of the entity managers and their schemas.
     */
    public function reset(): void
    {
        $this->tables = new \WeakMap();
        $this->defaultSchemas = new \WeakMap();
        $this->autoIncrements = new \WeakMap();
        $this->statements = [];
        $this->redacted = [];
    }

    /**
     * The mode of the entities stored in a table (a single table inheritance): the strongest of their
     * "direct_queries" options, so that a statement is audited when one of them is.
     *
     * @param list<class-string> $entities
     */
    private function modeOf(array $entities): string
    {
        $modes = \array_map($this->configuration()->getDirectQueriesFor(...), $entities);
        foreach ([Configuration::DIRECT_QUERIES_AUDIT, Configuration::DIRECT_QUERIES_WARN] as $mode) {
            if (\in_array($mode, $modes, true)) {
                return $mode;
            }
        }

        return Configuration::DIRECT_QUERIES_IGNORE;
    }

    /**
     * Runs the statement and records its changes.
     *
     * @template T
     *
     * @param list<class-string>               $entities   the audited entities of the table
     * @param \Closure(): T                    $execute
     * @param array<int|string, mixed>         $parameters
     * @param array<int|string, ParameterType> $types
     *
     * @return T
     */
    private function audit(DirectWrite $write, array $entities, \Closure $execute, array $parameters, array $types): mixed
    {
        $connection = $write->connection;
        // without a transaction, a flusher is that of a flush whose transaction has not begun yet (the statement is run
        // by an onFlush listener): the changes of the statement join that transaction, a transaction of their own would
        // run the flusher before the flush has written anything
        $isOwnTransaction = !$connection->isTransactionActive() && [] === ($write->driver?->getFlusherList() ?? []);
        $unsupported = $write->unsupported ?? $this->unsupported($write) ?? $this->unsupportedInsert($write);
        // SQLite cannot commit while the rows of a RETURNING clause are left to read: the transaction of the statement
        // would end after the caller has read them, or never
        if (null === $unsupported && $isOwnTransaction && $write->statement->returning && $connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $unsupported = 'it has a RETURNING clause outside of a transaction (SQLite cannot commit the transaction it would run in before its rows are read)';
        }

        if (null !== $unsupported) {
            $this->refuse($write, $entities, $unsupported);
            $result = $this->withoutReturnedRows($write, $execute());
            $this->reportUnaudited($write, $entities, $unsupported, $result);
            $this->dispatch($write, $entities, DirectQueryOutcome::NotAudited, $unsupported);

            return $result;
        }

        if ($isOwnTransaction) {
            $connection->beginTransaction();
        }

        $executed = false;
        $run = static function () use ($execute, &$executed): mixed {
            $result = $execute();
            $executed = true;

            return $result;
        };

        try {
            /** @var array{T, ?string, int} $recorded */
            $recorded = SqlStatement::INSERT === $write->statement->kind
                ? $this->recordInsertions($write, $entities, $run)
                : $this->recordChanges($write, $entities, $run, $parameters, $types);
            if ($isOwnTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $throwable) {
            if ($isOwnTransaction && $connection->isTransactionActive()) {
                try {
                    $connection->rollBack();
                } catch (\Throwable) {
                    // the failure of the statement or of its audit is the one to report
                }
            } elseif ($executed && $connection->isTransactionActive()) {
                // the statement ran in the transaction of the application but its changes could not be recorded
                // (a root resolver that throws…): the transaction can only be rolled back, never committed without them
                $connection->setRollbackOnly();
            }

            throw $throwable;
        }

        [$result, $reason, $changes] = $recorded;
        $this->dispatch($write, $entities, null === $reason ? DirectQueryOutcome::Audited : DirectQueryOutcome::NotAudited, $reason, $changes);

        return $result;
    }

    /**
     * Runs the DELETE of a replaced collection with orphanRemoval, which a flush runs in its transaction, and records
     * the removal of its rows as the flush does (no "direct" mark, no event, no row limit), with the unit of work of
     * the flushing entity manager. One that cannot be audited (class table inheritance, derived identifier) or not
     * fully (rows deleted without being read) is never refused: a flush does not fail for it, it is logged.
     *
     * @template T
     *
     * @param list<class-string>               $entities
     * @param \Closure(): T                    $execute
     * @param array<int|string, mixed>         $parameters
     * @param array<int|string, ParameterType> $types
     *
     * @return T
     */
    private function auditCollectionDeletion(DirectWrite $write, array $entities, \Closure $execute, array $parameters, array $types): mixed
    {
        $unsupported = $write->unsupported ?? $this->unsupported($write);
        if (null !== $unsupported) {
            $result = $execute();
            $this->reportUnauditedCollection($write, $entities, $unsupported, $result);

            return $result;
        }

        // a failure is thrown to the flush, which rolls its transaction back
        [$result, $reason] = $this->recordChanges($write, $entities, $execute, $parameters, $types);
        if (null !== $reason) {
            $this->reportUnauditedCollection($write, $entities, $reason, $result);
        }

        return $result;
    }

    /**
     * Logs the DELETE of a replaced collection with orphanRemoval whose rows, or some of them, got no entry, when it
     * deleted rows.
     *
     * @param list<class-string> $entities
     */
    private function reportUnauditedCollection(DirectWrite $write, array $entities, string $reason, mixed $result): void
    {
        $rows = $this->changedRows($write, $result);
        if (0 === $rows) {
            return;
        }

        $this->provider->getLogger()->warning('A flush deleted rows of {entities} in "{table}" for a replaced collection with orphanRemoval without auditing all of them ({reason}).', [
            'table' => $write->table,
            'entities' => implode(', ', $entities),
            'reason' => $reason,
            'rows' => $rows,
            'sql' => $this->redact($write),
        ]);
    }

    /**
     * Runs an INSERT and records its rows: those returned by the RETURNING clause of the auditor, or read back by the
     * identifiers the database generated (MySQL, MariaDB older than 10.5).
     *
     * @param list<class-string> $entities
     * @param \Closure(): mixed  $execute
     *
     * @return array{mixed, ?string, int} the result of the statement (rows of the RETURNING clause of the auditor
     *                                    replaced by their number), why it could not be audited (null when it was),
     *                                    and the number of rows recorded
     */
    private function recordInsertions(DirectWrite $write, array $entities, \Closure $execute): array
    {
        $rows = new RowHydrator($write->entityManager, $write->classes[0]);
        $maxRows = $this->configuration()->getDirectQueriesMaxRows();
        $result = $execute();
        $inserted = [];
        if (null !== $write->runSql) {
            \assert($result instanceof Result);
            $count = 0;
            $first = null;
            $last = null;
            while (false !== ($row = $result->fetchAssociative())) {
                $first ??= $row;
                $last = $row;
                if (++$count <= $maxRows) {
                    $inserted[] = self::readStreams($row);
                }
            }

            $result->free();

            $result = new InsertedRows($count);
            // the identifier the database gives without the RETURNING clause, when it generated it: of the first row
            // on MariaDB (LAST_INSERT_ID(), which tells none for a statement with RETURNING), of the last one on
            // PostgreSQL (lastval(), read by a statement) and SQLite
            $generated = $write->classes[0]->isIdGeneratorIdentity() || $write->classes[0]->isIdGeneratorSequence();
            $identified = $write->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform ? $first : $last;
            $lastInsertId = null !== $identified && $generated ? $rows->key(self::readStreams($identified)) : null;
        } else {
            $count = (int) $this->changedRows($write, $result);
            $lastInsertId = $this->wrappedLastInsertId($write);
        }

        // the reads and the audit INSERTs that follow change the last identifier of the connection: the application
        // gets the one of its statement
        if (null !== $lastInsertId && '' !== $lastInsertId) {
            $write->driverConnection?->keepLastInsertId($lastInsertId);
        }

        if ($count > $maxRows) {
            $reason = \sprintf('it inserted more than %d rows ("direct_queries_max_rows" option)', $maxRows);
            $this->refuse($write, $entities, $reason);
            $this->reportUnaudited($write, $entities, $reason, $result);

            return [$result, $reason, 0];
        }

        if (null === $write->runSql && $count > 0) {
            // consecutive identifiers (one row, or innodb_autoinc_lock_mode 0 or 1), apart by auto_increment_increment
            $first = (int) $lastInsertId;
            $increment = $this->autoIncrement($write)[1];
            $inserted = array_values($this->reselectRows($write, $rows, \array_map(static fn (int $k): string => (string) ($first + $k * $increment), range(0, $count - 1))));
            if (\count($inserted) !== $count) {
                $reason = \sprintf('%d of the %d rows it inserted could be read back by their identifiers', \count($inserted), $count);
                $this->refuse($write, $entities, $reason);
                $this->reportUnaudited($write, $entities, $reason, $result);

                return [$result, $reason, 0];
            }
        }

        $insertions = [];
        foreach ($inserted as $row) {
            $meta = $rows->classOf($row);
            if ($meta instanceof ClassMetadata && \in_array($meta->getName(), $entities, true)) {
                $insertions[] = [$rows->hydrate($meta, $row), $rows->insertion($meta, $row)];
            }
        }

        if ([] !== $insertions) {
            $this->provider->getDoctrineSubscriber()->addDirectChanges($write->entityManager, [], [], $insertions);
        }

        return [$result, null, \count($insertions)];
    }

    private function wrappedLastInsertId(DirectWrite $write): int|string|null
    {
        try {
            return $write->driverConnection?->wrappedLastInsertId();
        } catch (DriverException) {
            // no identifier generated (no row inserted)
            return null;
        }
    }

    /**
     * Why the rows of an INSERT cannot be read back, null when they can (or for another statement).
     */
    private function unsupportedInsert(DirectWrite $write): ?string
    {
        $statement = $write->statement;
        if (SqlStatement::INSERT !== $statement->kind) {
            return null;
        }

        if ($statement->returning) {
            return 'it has a RETURNING clause of its own, which cannot hold the rows the audit reads';
        }

        $maxRows = $this->configuration()->getDirectQueriesMaxRows();
        if (null !== $statement->insertedRows && $statement->insertedRows > $maxRows) {
            return \sprintf('it inserts more than %d rows ("direct_queries_max_rows" option)', $maxRows);
        }

        if (null !== $write->runSql) {
            return null;
        }

        if (!$write->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return 'its rows cannot be read back: the database has no INSERT … RETURNING (SQLite older than 3.35)';
        }

        // MySQL, MariaDB older than 10.5: the rows are read back by the identifiers the database generated
        $meta = $write->classes[0];
        if (!$meta->isIdGeneratorIdentity()) {
            return 'without INSERT … RETURNING (MySQL), only rows whose identifier the database generates (IDENTITY) can be read back';
        }

        if (null === $statement->insertedColumns || \in_array(mb_strtolower($meta->getSingleIdentifierColumnName()), $statement->insertedColumns, true)) {
            return 'it sets the identifier of the rows, which cannot be read back without INSERT … RETURNING (MySQL)';
        }

        if ($statement->ignoresConflicts) {
            return 'the rows INSERT IGNORE skips leave gaps in the identifiers (MySQL): its rows cannot be read back';
        }

        // a "simple insert" (rows known before it runs: VALUES) gets consecutive identifiers in every lock mode, a
        // "bulk insert" (INSERT … SELECT) only with the table lock of the modes 0 and 1
        if (null === $statement->insertedRows && 2 === $this->autoIncrement($write)[0]) {
            return 'its rows may get identifiers that are not consecutive (INSERT … SELECT, "innodb_autoinc_lock_mode" is 2): they cannot be read back';
        }

        return null;
    }

    /**
     * Whether the database has INSERT … RETURNING: PostgreSQL, SQLite 3.35+, MariaDB 10.5+ (not MySQL).
     */
    private function hasInsertReturning(Connection $connection): bool
    {
        $platform = $connection->getDatabasePlatform();

        return $platform instanceof PostgreSQLPlatform
            || $platform instanceof MariaDB1052Platform
            || ($platform instanceof SQLitePlatform && version_compare($connection->getServerVersion(), '3.35.0', '>='));
    }

    /**
     * `innodb_autoinc_lock_mode` and `auto_increment_increment` of a MySQL connection, read once.
     *
     * @return array{int, int}
     */
    private function autoIncrement(DirectWrite $write): array
    {
        $key = $write->driverConnection;
        if ($key instanceof AuditorConnection && isset($this->autoIncrements[$key])) {
            return $this->autoIncrements[$key];
        }

        $row = $write->connection->fetchNumeric('SELECT @@innodb_autoinc_lock_mode, @@auto_increment_increment');
        $values = [(int) (\is_array($row) && is_numeric($row[0] ?? null) ? $row[0] : 2), max(1, (int) (\is_array($row) && is_numeric($row[1] ?? null) ? $row[1] : 1))];
        if ($key instanceof AuditorConnection) {
            $this->autoIncrements[$key] = $values;
        }

        return $values;
    }

    /**
     * The result the application gets for an INSERT run with the RETURNING clause of the auditor, when its rows are not
     * recorded: the number of rows, no row.
     *
     * @template T
     *
     * @param T $result
     *
     * @return T
     */
    private function withoutReturnedRows(DirectWrite $write, mixed $result): mixed
    {
        if (null === $write->runSql || !$result instanceof Result) {
            return $result;
        }

        $count = 0;
        while (false !== $result->fetchNumeric()) {
            ++$count;
        }

        $result->free();

        return new InsertedRows($count);
    }

    /**
     * @template T
     *
     * @param list<class-string>               $entities
     * @param \Closure(): T                    $execute
     * @param array<int|string, mixed>         $parameters
     * @param array<int|string, ParameterType> $types
     *
     * @return array{T, ?string, int} the result of the statement, why it could not be audited (null when it was),
     *                                and the number of rows whose changes are recorded
     */
    private function recordChanges(DirectWrite $write, array $entities, \Closure $execute, array $parameters, array $types): mixed
    {
        $statement = $write->statement;
        $rows = new RowHydrator($write->entityManager, $write->classes[0]);
        // the DELETE of a collection is part of a flush: no limit, as for the entities a flush removes
        $maxRows = $write->collectionDeletion ? null : $this->configuration()->getDirectQueriesMaxRows();

        $before = $this->selectRows($write, $rows, $parameters, $types, null === $maxRows ? null : $maxRows + 1);
        if (null !== $maxRows && \count($before) > $maxRows) {
            $reason = \sprintf('it changes more than %d rows ("direct_queries_max_rows" option)', $maxRows);
            $this->refuse($write, $entities, $reason);
            $result = $execute();
            $this->reportUnaudited($write, $entities, $reason, $result);

            return [$result, $reason, 0];
        }

        $result = $execute();
        $changed = $this->changedRows($write, $result);
        // rows that started matching the condition after the read (inserted or changed by another transaction under
        // READ COMMITTED, which FOR UPDATE does not lock) were changed without being read: the statement has run and
        // cannot be audited, thrown (the transaction is rolled back) or logged without any entry
        $reason = null;
        if (null !== $changed && $changed > \count($before)) {
            $reason = \sprintf('it changed %d rows, %d of them read before it ran: rows started matching its condition in between', $changed, \count($before));
        }

        // the rows of a collection read under the lock of the flush are deleted: they get their entries, the others are
        // reported by auditCollectionDeletion() (a flush is never refused)
        if (null !== $reason && !$write->collectionDeletion) {
            $this->refuse($write, $entities, $reason);
            $this->reportUnaudited($write, $entities, $reason, $result);

            return [$result, $reason, 0];
        }

        if ([] === $before) {
            return [$result, $reason, 0];
        }

        $after = [];
        if (SqlStatement::UPDATE === $statement->kind) {
            $after = $this->reselectRows($write, $rows, array_keys($before));
        } elseif (null === $changed || $changed < \count($before)) {
            // rows a DELETE left (DELETE IGNORE, a trigger), or a count not told (RETURNING on SQLite): the rows read
            // again get no entry
            $after = $this->reselectRows($write, $rows, array_keys($before));
        }

        $updates = [];
        $removals = [];
        foreach ($before as $key => $row) {
            $meta = $rows->classOf($row);
            if (!$meta instanceof ClassMetadata || !\in_array($meta->getName(), $entities, true)) {
                continue;
            }

            // an element the flush removes itself (explicitly, as an orphan, or by a soft delete) has its entry already
            if ($write->collectionDeletion && $this->removedByTheFlush($write->entityManager, $meta, $rows->identifier($meta, $row))) {
                continue;
            }

            if (SqlStatement::DELETE === $statement->kind) {
                if (!isset($after[$key])) {
                    $removals[] = [$rows->hydrate($meta, $row), $rows->identifier($meta, $row)];
                }

                continue;
            }

            // a row deleted meanwhile (by a trigger) has no new state to tell
            if (isset($after[$key])) {
                $changeset = $rows->changeset($meta, $row, $after[$key]);
                if ([] !== $changeset) {
                    $updates[] = [$rows->hydrate($meta, $after[$key]), $changeset];
                }
            }
        }

        if ([] !== $updates || [] !== $removals) {
            $this->provider->getDoctrineSubscriber()->addDirectChanges($write->entityManager, $updates, $removals, direct: !$write->collectionDeletion);
        }

        return [$result, $reason, \count($updates) + \count($removals)];
    }

    /**
     * Rows the statement is about to change, by identifier, locked until the end of the transaction where the
     * platform supports it: at most $limit (null: all of them).
     *
     * @param array<int|string, mixed>         $parameters
     * @param array<int|string, ParameterType> $types
     *
     * @return array<string, array<string, mixed>>
     */
    private function selectRows(DirectWrite $write, RowHydrator $rows, array $parameters, array $types, ?int $limit): array
    {
        $statement = $write->statement;
        $connection = $write->connection;
        $platform = $connection->getDatabasePlatform();
        // the statement reads one table: "*" is its columns (SQLite refuses a name with its schema before ".*")
        $sql = 'SELECT '.(null === $statement->alias ? '*' : $statement->alias.'.*').' FROM '.$statement->tableSql.(null === $statement->alias ? '' : ' '.$statement->alias);
        if (null !== $statement->where) {
            $sql .= ' WHERE '.$statement->where;
        }

        // its own ORDER BY and LIMIT (MySQL, MariaDB, SQLite) select the same rows
        $sql = match (true) {
            null !== $statement->tail => $sql.' '.$statement->tail,
            null !== $limit => $platform->modifyLimitQuery($sql, $limit),
            default => $sql,
        };

        $sql .= self::lockingClause($platform);

        [$values, $valueTypes] = $this->whereParameters($statement, $parameters, $types);
        $result = $connection->executeQuery($sql, $values, $valueTypes);

        $selected = [];
        while (false !== ($row = $result->fetchAssociative())) {
            $row = self::readStreams($row);
            $selected[$rows->key($row)] = $row;
            if (null !== $limit && \count($selected) >= $limit) {
                break;
            }
        }

        $result->free();

        return $selected;
    }

    /**
     * Whether the flush in progress removes itself the entity of a row (by its identifier, as the ORM reads it): only
     * a managed entity can be.
     *
     * @param ClassMetadata<object> $meta
     */
    private function removedByTheFlush(EntityManagerInterface $entityManager, ClassMetadata $meta, mixed $identifier): bool
    {
        $entity = null === $identifier ? false : $entityManager->getUnitOfWork()->tryGetById([$meta->getSingleIdentifierFieldName() => $identifier], $meta->rootEntityName);

        return \is_object($entity) && $this->provider->getDoctrineSubscriber()->removesItself($entityManager, $entity);
    }

    /**
     * Rows changed by an UPDATE, read again by identifier.
     *
     * @param list<string> $keys
     *
     * @return array<string, array<string, mixed>>
     */
    private function reselectRows(DirectWrite $write, RowHydrator $rows, array $keys): array
    {
        $connection = $write->connection;
        $table = $write->statement->tableSql;
        // quoted by the quote strategy when the mapping quotes it, as the table
        $identifier = $rows->identifierColumn();
        $selected = [];
        foreach (array_chunk($keys, self::CHUNK_SIZE) as $chunk) {
            // a locking read: under REPEATABLE READ (MySQL, MariaDB), a plain read would see the snapshot of the
            // transaction, older than the rows read first for a row the statement left unchanged
            $result = $connection->executeQuery(
                'SELECT * FROM '.$table.' WHERE '.$identifier.' IN (?)'.self::lockingClause($connection->getDatabasePlatform()),
                [$chunk],
                [ArrayParameterType::STRING],
            );
            while (false !== ($row = $result->fetchAssociative())) {
                $row = self::readStreams($row);
                $selected[$rows->key($row)] = $row;
            }

            $result->free();
        }

        return $selected;
    }

    /**
     * The clause that makes a SELECT read the last committed rows and lock them; none on SQLite, which locks the whole
     * database for writing, and SQL Server, which takes a table hint instead (not supported).
     */
    private static function lockingClause(AbstractPlatform $platform): string
    {
        return $platform instanceof SQLitePlatform || $platform instanceof SQLServerPlatform ? '' : ' FOR UPDATE';
    }

    /**
     * A row with lowercase keys, its binary columns read as strings: pdo_pgsql returns them as streams, which
     * would compare as different and could be read once only.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function readStreams(array $row): array
    {
        foreach ($row as $column => $value) {
            if (\is_resource($value)) {
                $row[$column] = stream_get_contents($value);
            }
        }

        return array_change_key_case($row, CASE_LOWER);
    }

    /**
     * Values and types of the parameters of the WHERE clause (and of ORDER BY and LIMIT), as the SELECT binds them.
     *
     * @param array<int|string, mixed>         $parameters
     * @param array<int|string, ParameterType> $types
     *
     * @return array{array<int|string, mixed>, array<int|string, ParameterType>}
     */
    private function whereParameters(SqlStatement $statement, array $parameters, array $types): array
    {
        $values = [];
        $valueTypes = [];
        foreach ($statement->whereParameters as $parameter) {
            if (\is_int($parameter)) {
                $values[] = $parameters[$parameter] ?? null;
                $valueTypes[] = $types[$parameter] ?? ParameterType::STRING;
            } else {
                $values[$parameter] = $parameters[$parameter] ?? null;
                $valueTypes[$parameter] = $types[$parameter] ?? ParameterType::STRING;
            }
        }

        return [$values, $valueTypes];
    }

    /**
     * Why the changes of a statement that could be read cannot be audited, null when they can.
     */
    private function unsupported(DirectWrite $write): ?string
    {
        $meta = $write->classes[0];
        if ($meta->isInheritanceTypeJoined()) {
            return 'the entity uses class table inheritance (JOINED): its rows span several tables';
        }

        if ($meta->isIdentifierComposite) {
            return 'the entity has a composite identifier';
        }

        if ($meta->hasAssociation($meta->getSingleIdentifierFieldName())) {
            return 'the identifier of the entity is an association (derived identity)';
        }

        $identifier = mb_strtolower($meta->getSingleIdentifierColumnName());
        $discriminator = null === $meta->discriminatorColumn ? null : mb_strtolower($meta->discriminatorColumn->name);
        foreach ($write->statement->assignedColumns as $column) {
            if ($column === $identifier) {
                return 'it changes the identifier of the rows';
            }

            if ($column === $discriminator) {
                return 'it changes the discriminator of the rows';
            }
        }

        return null;
    }

    /**
     * Refuses a statement that cannot be audited, unless the `direct_queries_unsupported` option is "log": it then runs
     * without audit (reportUnaudited()).
     *
     * @param list<class-string> $entities
     *
     * @throws UnauditableQueryException
     */
    private function refuse(DirectWrite $write, array $entities, string $reason): void
    {
        if (Configuration::DIRECT_QUERIES_UNSUPPORTED_THROW === $this->configuration()->getDirectQueriesUnsupported()) {
            throw new UnauditableQueryException($write->table, $entities, $reason);
        }
    }

    /**
     * Reports a statement that ran without audit (`direct_queries_unsupported: 'log'`), when it changed rows.
     *
     * @param list<class-string> $entities
     */
    private function reportUnaudited(DirectWrite $write, array $entities, string $reason, mixed $result): void
    {
        $rows = $this->changedRows($write, $result);
        if (0 === $rows) {
            return;
        }

        $this->provider->getLogger()->warning('A direct {type} statement on "{table}" changed rows of {entities} outside of a flush and could not be audited ({reason}): it ran without audit.', [
            'type' => mb_strtoupper($write->statement->kind),
            'table' => $write->table,
            'entities' => implode(', ', $entities),
            'reason' => $reason,
            'rows' => $rows,
            'sql' => $this->redact($write),
        ]);
    }

    /**
     * The number of rows a statement that has run changed, as the database tells it; null for a TRUNCATE, whose count
     * is not told.
     */
    private function changedRows(DirectWrite $write, mixed $result): ?int
    {
        if (1 === preg_match('~^(?:\s++|/\*.*?\*/|--[^\n]*+\n)*+TRUNCATE\b~is', $write->sql)) {
            return null;
        }

        // SQLite counts no row for a statement with a RETURNING clause
        if ($write->connection->getDatabasePlatform() instanceof SQLitePlatform && 1 === preg_match('~\bRETURNING\b~i', $write->sql)) {
            return null;
        }

        return match (true) {
            $result instanceof Result => (int) $result->rowCount(),
            \is_int($result), \is_string($result) && is_numeric($result) => (int) $result,
            default => null,
        };
    }

    /**
     * Tells the listeners what became of a statement that has run.
     *
     * @param list<class-string> $entities
     */
    private function dispatch(DirectWrite $write, array $entities, DirectQueryOutcome $outcome, ?string $reason = null, int $changes = 0): void
    {
        if ($this->provider->isRegistered()) {
            $this->provider->getAuditor()->getEventDispatcher()->dispatch(new DirectQueryEvent($write->connection, $write->sql, $write->table, $entities, $outcome, $reason, $changes));
        }
    }

    /**
     * The connection of the auditing entity manager whose driver connection is $driverConnection, and the audited
     * entities of the auditing entity managers on that connection, by table.
     *
     * @return array{?Connection, array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}>}
     */
    private function tablesOf(AuditorConnection $driverConnection): array
    {
        $entities = array_keys($this->configuration()->getEntities());
        $services = $this->provider->getAuditingServices();

        // the audited entities and the auditing entity managers can change after the first statement
        $version = implode("\0", $entities)."\0".implode(',', \array_map(spl_object_id(...), $services));
        if (isset($this->tables[$driverConnection]) && $this->tables[$driverConnection][0] === $version) {
            return [$this->tables[$driverConnection][1], $this->tables[$driverConnection][2]];
        }

        $connection = null;
        $tables = [];
        foreach ($services as $service) {
            \assert($service instanceof AuditingService);   // helps PHPStan
            $entityManager = $service->getEntityManager();
            $candidate = $entityManager->getConnection();

            // a connection not connected yet is not the one running the statement
            if (!$candidate->isConnected() || $candidate->getNativeConnection() !== $driverConnection->getNativeConnection()) {
                continue;
            }

            $connection = $candidate;
            foreach ($entities as $entity) {
                $this->addTables($tables, $entityManager, $entity);
            }
        }

        // the connection of an entity manager not connected yet when the statement runs is looked for again next time
        if ($connection instanceof Connection) {
            $this->tables[$driverConnection] = [$version, $connection, $tables];
        }

        return [$connection, $tables];
    }

    /**
     * The entities mapped without schema of a table named with the schema its connection is on (`main.post` on SQLite,
     * `public.post` on PostgreSQL, the database on MySQL); null for any other name.
     *
     * @param array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}> $tables
     *
     * @return null|array{EntityManagerInterface, list<ClassMetadata<object>>}
     */
    private function inDefaultSchema(array $tables, Connection $connection, AuditorConnection $driverConnection, string $table): ?array
    {
        $dot = mb_strrpos($table, '.');
        if (false === $dot) {
            return null;
        }

        $this->defaultSchemas[$driverConnection] ??= $this->defaultSchema($connection);
        $name = mb_substr($table, $dot + 1);
        if (mb_substr($table, 0, $dot) !== $this->defaultSchemas[$driverConnection] || !isset($tables[$name])) {
            return null;
        }

        // an entity mapped with a schema is in another table of that name
        [$entityManager, $classes] = $tables[$name];
        $classes = array_values(array_filter($classes, static fn (ClassMetadata $meta): bool => \in_array($meta->getSchemaName(), [null, ''], true)));

        return [] === $classes ? null : [$entityManager, $classes];
    }

    private function defaultSchema(Connection $connection): string
    {
        $platform = $connection->getDatabasePlatform();
        $schema = match (true) {
            $platform instanceof SQLitePlatform => 'main',
            $platform instanceof PostgreSQLPlatform => $connection->fetchOne('SELECT current_schema()'),
            $platform instanceof AbstractMySQLPlatform => $connection->fetchOne('SELECT DATABASE()'),
            default => null,
        };

        return \is_string($schema) ? SqlStatement::normalize($schema) : '';
    }

    /**
     * @param array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}> $tables
     */
    private function addTables(array &$tables, EntityManagerInterface $entityManager, string $entity): void
    {
        if (!class_exists($entity) || $entityManager->getMetadataFactory()->isTransient($entity)) {
            return;
        }

        $meta = $entityManager->getClassMetadata($entity);
        if ($meta->isMappedSuperclass || $meta->isEmbeddedClass) {
            return;
        }

        $names = [SqlStatement::normalize($meta->getTableName())];
        $schema = $meta->getSchemaName();
        if (null !== $schema && '' !== $schema) {
            $names[] = SqlStatement::normalize($schema.'.'.$meta->getTableName());
        }

        // the tables of the parents of a class table inheritance hold rows of the entity too
        if ($meta->isInheritanceTypeJoined()) {
            foreach ($meta->parentClasses as $parent) {
                $names[] = SqlStatement::normalize($entityManager->getClassMetadata($parent)->getTableName());
            }
        }

        foreach (array_unique($names) as $name) {
            $tables[$name] ??= [$entityManager, []];
            if ($tables[$name][0] !== $entityManager) {
                // the table is mapped by two entity managers of the same connection: the first one tells the entries
                continue;
            }

            // the entity mapping the table first, then the subclasses of a single table inheritance
            if ($meta->rootEntityName === $meta->name) {
                array_unshift($tables[$name][1], $meta);
            } else {
                $tables[$name][1][] = $meta;
            }
        }
    }

    private function parse(string $sql, bool $backslashEscapes): ?SqlStatement
    {
        $key = ($backslashEscapes ? '1' : '0').$sql;
        if (\array_key_exists($key, $this->statements)) {
            return $this->statements[$key];
        }

        if (\count($this->statements) >= self::CACHE_SIZE) {
            // the oldest statement read goes first
            unset($this->statements[array_key_first($this->statements)]);
        }

        return $this->statements[$key] = SqlStatement::parse($sql, $backslashEscapes);
    }

    private function redact(DirectWrite $write): string
    {
        if (!isset($this->redacted[$write->sql]) && \count($this->redacted) >= self::CACHE_SIZE) {
            unset($this->redacted[array_key_first($this->redacted)]);
        }

        return $this->redacted[$write->sql] ??= SqlStatement::redact($write->sql, $write->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan

        return $configuration;
    }
}
