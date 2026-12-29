<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditor;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * @interal
 */
final class AuditorDriver extends AbstractDriverMiddleware
{
    /** @var array<callable> */
    private array $flusherList = [];

    /**
     * Callbacks registered by the flushers of the commit in progress, run once the database transaction
     * is known to be rolled back: they discard the audit entries already written on another connection.
     *
     * @var array<callable>
     */
    private array $rollbackHandlerList = [];

    /**
     * Innermost savepoint of the database transaction in progress, tracked from the statements run by the connection.
     */
    private ?Savepoint $currentSavepoint = null;

    /**
     * Audit entries of the commit in progress written with multi-row INSERT statements (`batch_size` option).
     */
    private readonly AuditInsertBuffer $insertBuffer;

    /**
     * Watches the UPDATE and DELETE statements run outside of a flush (`direct_queries` option).
     */
    private ?DirectQueryAuditor $directQueryAuditor = null;

    /**
     * @param null|\Closure(): mixed $directQueryLoader called once, at the first statement that may be an UPDATE or a
     *                                                  DELETE, when no auditor of the direct queries watches the
     *                                                  connection yet: a dependency injection container builds the
     *                                                  provider there, which then watches it
     */
    public function __construct(Driver $wrappedDriver, private ?\Closure $directQueryLoader = null)
    {
        parent::__construct($wrappedDriver);

        $this->insertBuffer = new AuditInsertBuffer();
    }

    #[\Override]
    public function connect(array $params): AuditorConnection
    {
        return new AuditorConnection(parent::connect($params), $this);
    }

    public function getInsertBuffer(): AuditInsertBuffer
    {
        return $this->insertBuffer;
    }

    /**
     * Watches the UPDATE and DELETE statements of the connections of this driver, or stops watching them (null).
     */
    public function watchDirectQueries(?DirectQueryAuditor $auditor): void
    {
        $this->directQueryAuditor = $auditor;
        $this->directQueryLoader = null;
    }

    /**
     * Whether the statements of the connections may go through an auditor of the direct queries: false by default,
     * so that nothing is looked at.
     */
    public function watchesDirectQueries(): bool
    {
        return $this->directQueryAuditor instanceof DirectQueryAuditor || $this->directQueryLoader instanceof \Closure;
    }

    /**
     * The auditor of the direct queries, after the loader has run once if it is not known yet.
     */
    public function getDirectQueryAuditor(): ?DirectQueryAuditor
    {
        if (!$this->directQueryAuditor instanceof DirectQueryAuditor && $this->directQueryLoader instanceof \Closure) {
            $loader = $this->directQueryLoader;
            $this->directQueryLoader = null;
            $loader();
        }

        return $this->directQueryAuditor;
    }

    public function addFlusher(callable $flusher): void
    {
        $this->flusherList[] = $flusher;
    }

    public function resetFlusherList(): void
    {
        $this->flusherList = [];
    }

    public function getFlusherList(): array
    {
        return $this->flusherList;
    }

    public function addRollbackHandler(callable $handler): void
    {
        $this->rollbackHandlerList[] = $handler;
    }

    public function resetRollbackHandlerList(): void
    {
        $this->rollbackHandlerList = [];
    }

    /**
     * @return array<callable>
     */
    public function getRollbackHandlerList(): array
    {
        return $this->rollbackHandlerList;
    }

    public function getCurrentSavepoint(): ?Savepoint
    {
        return $this->currentSavepoint;
    }

    public function createSavepoint(string $name): void
    {
        $this->currentSavepoint = new Savepoint($name, $this->currentSavepoint);
    }

    /**
     * Releasing a savepoint also releases the ones created after it: their changes now belong to its parent.
     */
    public function releaseSavepoint(string $name): void
    {
        $savepoint = $this->findSavepoint($name);
        if ($savepoint instanceof Savepoint) {
            $this->currentSavepoint = $savepoint->parent;
        }
    }

    /**
     * The savepoint rolled back to stays established: the changes made after the rollback start a new one.
     */
    public function rollbackSavepoint(string $name): void
    {
        $savepoint = $this->findSavepoint($name);
        if ($savepoint instanceof Savepoint) {
            $savepoint->rollBack();
            $this->currentSavepoint = new Savepoint($savepoint->name, $savepoint->parent);
        }
    }

    public function resetSavepoints(): void
    {
        $this->currentSavepoint = null;
    }

    private function findSavepoint(string $name): ?Savepoint
    {
        for ($savepoint = $this->currentSavepoint; $savepoint instanceof Savepoint; $savepoint = $savepoint->parent) {
            if ($savepoint->name === $name) {
                return $savepoint;
            }
        }

        return null;
    }
}
