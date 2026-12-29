<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditor;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectWrite;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\SqlStatement;
use Doctrine\DBAL\Driver\Connection as ConnectionInterface;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Persisters\Collection\ManyToManyPersister;
use Doctrine\ORM\Persisters\Collection\OneToManyPersister;

/**
 * @interal
 */
final class AuditorConnection extends AbstractConnectionMiddleware
{
    /**
     * SQLSTATE values of a COMMIT failure after which the server has rolled the transaction back (serialization
     * failure, transaction integrity constraint violation, deadlock), besides class 23 (integrity constraint
     * violation, e.g. a deferred constraint checked at COMMIT).
     */
    private const array ROLLED_BACK_SQLSTATES = ['40001', '40002', '40P01'];

    /**
     * Savepoint statements of the DBAL platforms: SAVEPOINT, RELEASE SAVEPOINT and ROLLBACK TO SAVEPOINT, or
     * SAVE TRANSACTION and ROLLBACK TRANSACTION (SQL Server).
     */
    private const string SAVEPOINT_PATTERN = '/^\s*(SAVEPOINT|SAVE\s+TRANSACTION|RELEASE\s+SAVEPOINT|ROLLBACK\s+TO\s+SAVEPOINT|ROLLBACK\s+TRANSACTION)\s+(\S+?)\s*;?\s*$/i';

    /**
     * Persisters of the ORM whose statements belong to a flush that the unit of work audits itself: those of the
     * entities, and the one of the join tables (not watched). The DELETE that OneToManyPersister runs for a replaced
     * collection with orphanRemoval deletes rows the unit of work does not audit: the auditor of the direct queries
     * reads them, and they get the remove entries of the flush.
     */
    private const string ORM_ENTITY_PERSISTERS = 'Doctrine\ORM\Persisters\Entity\\';

    private const string ORM_MANY_TO_MANY_PERSISTER = ManyToManyPersister::class;

    private const string ORM_ONE_TO_MANY_PERSISTER = OneToManyPersister::class;

    /** Frames looked at to tell a statement of the persisters of the ORM. */
    private const int BACKTRACE_DEPTH = 30;

    /** The last identifier of a direct INSERT audited, kept for the application until its next INSERT. */
    private int|string|null $lastInsertId = null;

    /** Whether the provider writes the audit entries (the flushers of a commit): its INSERTs are not the application's. */
    private bool $writesAudit = false;

    public function __construct(ConnectionInterface $connection, private readonly AuditorDriver $auditorDriver)
    {
        parent::__construct($connection);
    }

    public function getAuditorDriver(): AuditorDriver
    {
        return $this->auditorDriver;
    }

    /**
     * An UPDATE, DELETE, TRUNCATE or INSERT statement on the table of audited entities run outside of a flush goes
     * through the auditor of the direct queries (`direct_queries` option), here and in query() and exec(). An INSERT
     * audited may run with a RETURNING clause of the auditor ({@see DirectWrite::$runSql}).
     */
    #[\Override]
    public function prepare(string $sql): Statement
    {
        $write = $this->directWrite($sql);

        return null !== $write ? new AuditorStatement(parent::prepare($write[1]->runSql ?? $sql), $write[0], $write[1]) : parent::prepare($sql);
    }

    #[\Override]
    public function query(string $sql): Result
    {
        $write = $this->directWrite($sql);

        return null !== $write ? $write[0]->run($write[1], fn (): Result => parent::query($write[1]->runSql ?? $sql)) : parent::query($sql);
    }

    /**
     * The identifier of the last direct INSERT audited until the application runs another INSERT: the reads of the
     * auditor and the audit INSERTs written at the commit change the one of the database. While the entries are written
     * at the commit, the one of the database: the provider reads the identifiers of its audit INSERTs.
     */
    #[\Override]
    public function lastInsertId(): int|string
    {
        return $this->writesAudit ? parent::lastInsertId() : $this->lastInsertId ?? parent::lastInsertId();
    }

    /**
     * The last identifier of the database, as the wrapped connection reads it.
     */
    public function wrappedLastInsertId(): int|string
    {
        return parent::lastInsertId();
    }

    public function keepLastInsertId(int|string $lastInsertId): void
    {
        $this->lastInsertId = $lastInsertId;
    }

    /**
     * DBAL runs the savepoint statements of the nested transactions through exec(): they are tracked so that the
     * audit entries of a rolled-back nested transaction are not written.
     */
    #[\Override]
    public function exec(string $sql): int|string
    {
        $write = $this->directWrite($sql);
        if (null !== $write && null !== $write[1]->runSql) {
            // the rows of the RETURNING clause are read from a result, which exec() has not
            $runSql = $write[1]->runSql;
            $result = $write[0]->run($write[1], fn (): Result => parent::query($runSql))->rowCount();
        } else {
            $result = null !== $write ? $write[0]->run($write[1], fn (): int|string => parent::exec($sql)) : parent::exec($sql);
        }

        $firstLetter = mb_strtoupper(mb_ltrim($sql)[0] ?? '');
        if (('S' === $firstLetter || 'R' === $firstLetter) && 1 === preg_match(self::SAVEPOINT_PATTERN, $sql, $matches)) {
            match (mb_strtoupper((string) preg_replace('/\s+/', ' ', $matches[1]))) {
                'SAVEPOINT', 'SAVE TRANSACTION' => $this->auditorDriver->createSavepoint($matches[2]),
                'RELEASE SAVEPOINT' => $this->auditorDriver->releaseSavepoint($matches[2]),
                default => $this->auditorDriver->rollbackSavepoint($matches[2]),
            };
        }

        return $result;
    }

    #[\Override]
    public function commit(): void
    {
        $insertBuffer = $this->auditorDriver->getInsertBuffer();

        $this->writesAudit = true;

        try {
            // A flusher may register another one, e.g. when a listener of the audit events flushes another entity
            // manager sharing this connection: it runs in the same pass, before the COMMIT.
            while ([] !== ($flusherList = $this->auditorDriver->getFlusherList())) {
                $this->auditorDriver->resetFlusherList();
                foreach ($flusherList as $flusher) {
                    ($flusher)();
                }
            }

            // audit entries buffered by the flushers (`batch_size` option), written before the COMMIT so that
            // a failure fails the commit
            $insertBuffer->flush();
        } catch (\Throwable $throwable) {
            $this->writesAudit = false;

            // DBAL counts the transaction as finished even though commit() threw, so nobody calls
            // rollBack() afterwards: the flusher would stay in the list and fail every later commit
            // on this connection, and the server-side transaction would stay open.
            $this->auditorDriver->resetFlusherList();

            // A failed early batch happened first and is the probable cause of $throwable: e.g. on PostgreSQL, every
            // query following a failed INSERT fails because the transaction is aborted.
            $failure = $insertBuffer->takeFailure() ?? $throwable;
            $insertBuffer->discard();

            try {
                parent::rollBack();
            } catch (\Throwable) {
                // the audit failure is the root cause: a failing rollback (e.g. lost connection) must not hide it
            }

            // No COMMIT was sent: the transaction is not committed, whether the rollback succeeded or not.
            $this->auditorDriver->resetSavepoints();
            $this->runRollbackHandlers();

            throw $failure;
        }

        $this->writesAudit = false;

        try {
            parent::commit();
        } catch (DriverException $driverException) {
            // Audit entries written on another connection are discarded only when the server reports that
            // the transaction was rolled back. When the outcome is unknown (e.g. connection lost during the
            // COMMIT), the changes may be committed: an orphan entry is better than a missing one.
            if ($this->isRolledBack($driverException)) {
                $this->runRollbackHandlers();
            }

            throw $driverException;
        } finally {
            $this->auditorDriver->resetSavepoints();
            $this->auditorDriver->resetRollbackHandlerList();
        }
    }

    #[\Override]
    public function rollBack(): void
    {
        $this->auditorDriver->resetFlusherList();
        $this->auditorDriver->getInsertBuffer()->discard();
        $this->auditorDriver->resetRollbackHandlerList();
        $this->auditorDriver->resetSavepoints();

        parent::rollBack();
    }

    /**
     * The auditor of the direct queries and the statement, when $sql is an UPDATE, DELETE or TRUNCATE statement on the
     * table of audited entities that is not run by a flush.
     *
     * @return null|array{DirectQueryAuditor, DirectWrite}
     */
    private function directWrite(string $sql): ?array
    {
        // an INSERT of the application gives the last identifier of the database again; while the entries are written
        // at the commit, only one on the table of an entity (below): the provider writes the entries
        $isInsert = null !== $this->lastInsertId && SqlStatement::startsWith($sql, 'INSERT', 'REPLACE');
        if ($isInsert && !$this->writesAudit) {
            $this->lastInsertId = null;
        }

        if (!$this->auditorDriver->watchesDirectQueries() || !SqlStatement::mayWrite($sql)) {
            return null;
        }

        $auditor = $this->auditorDriver->getDirectQueryAuditor();
        if (!$auditor instanceof DirectQueryAuditor) {
            return null;
        }

        // a flush that deletes a replaced collection with orphanRemoval: its DELETE is read whatever the mode (one of a
        // class table inheritance too; the rows of its temporary table are on no audited table)
        $flushing = $this->auditorDriver->getCollectionDeletions();
        $collectionDeletion = $flushing instanceof EntityManagerInterface && SqlStatement::startsWith($sql, 'DELETE') && $this->runBy(self::ORM_ONE_TO_MANY_PERSISTER);

        // "ignore" for the provider and every entity: nothing more is looked at (the auditor stays attached, the
        // entities and their modes can change)
        if (!$collectionDeletion && !$auditor->isEnabled()) {
            return null;
        }

        // the table first (the audit INSERTs of the provider are on tables of no entity), then the call stack
        $write = $auditor->inspect($this, $sql, $collectionDeletion);
        if (!$write instanceof DirectWrite) {
            return null;
        }

        if ($collectionDeletion) {
            return [$auditor, $write->asCollectionDeletion($flushing)];
        }

        if ($isInsert) {
            $this->lastInsertId = null;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::BACKTRACE_DEPTH) as $frame) {
            if (isset($frame['class']) && (str_starts_with($frame['class'], self::ORM_ENTITY_PERSISTERS) || self::ORM_MANY_TO_MANY_PERSISTER === $frame['class'])) {
                return null;
            }
        }

        return [$auditor, $write];
    }

    private function runBy(string $class): bool
    {
        return array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::BACKTRACE_DEPTH), static fn (array $frame): bool => ($frame['class'] ?? null) === $class);
    }

    private function isRolledBack(DriverException $exception): bool
    {
        $sqlState = $exception->getSQLState();

        return null !== $sqlState
            && (\in_array($sqlState, self::ROLLED_BACK_SQLSTATES, true) || str_starts_with($sqlState, '23'));
    }

    private function runRollbackHandlers(): void
    {
        $handlerList = $this->auditorDriver->getRollbackHandlerList();
        $this->auditorDriver->resetRollbackHandlerList();

        foreach ($handlerList as $handler) {
            try {
                $handler();
            } catch (\Throwable) {
                // Last resort: a handler reports its own failures (the provider's ones log them), the commit failure
                // must not be hidden and the remaining handlers still run.
            }
        }
    }
}
