<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\Event;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\Savepoint;
use DH\Auditor\Provider\Doctrine\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Doctrine\Auditing\Root\RootResolver;
use DH\Auditor\Provider\Doctrine\Auditing\Transaction\AuditTrait;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Model\Transaction;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Symfony\Contracts\Service\ResetInterface;

final class DoctrineSubscriber implements ResetInterface
{
    use AuditTrait;

    /** @var Transaction[] */
    private array $transactions = [];

    private ?RootResolver $rootResolver = null;

    /**
     * Flusher registered for each entity manager's transaction model, until it runs or is dropped.
     *
     * @var array<int, \Closure>
     */
    private array $flushers = [];

    /**
     * Entries of a flush run inside an outer database transaction, kept apart until postFlush confirms the flush,
     * with the unit of work they come from.
     *
     * @var array<int, array{Transaction, UnitOfWork}>
     */
    private array $pendingTransactions = [];

    /**
     * Entries of the flushes run inside an outer database transaction and confirmed by postFlush, with the savepoint
     * current when they were confirmed: they are not written if the database transaction is rolled back to that
     * savepoint, or to one of its parents, before it is committed.
     *
     * @var array<int, list<array{Transaction, ?Savepoint}>>
     */
    private array $confirmedTransactions = [];

    /**
     * Entity managers whose flusher is running.
     *
     * @var array<int, true>
     */
    private array $runningFlushers = [];

    /**
     * Audit tables stored on another connection than each entity manager's one, grouped by connection.
     *
     * @var array<int, list<array{Connection, list<string>, bool}>>
     */
    private array $remoteAuditTables = [];

    /**
     * Auditor driver of each connection (false when the auditor middleware is not configured on it).
     *
     * @var null|\WeakMap<Connection, AuditorDriver|false>
     */
    private ?\WeakMap $auditorDrivers = null;

    public function __construct(
        private readonly DoctrineProvider $provider
    ) {}

    /**
     * It is called at the start of EntityManager#flush(). Outside of a database transaction, nothing is waiting for a
     * commit: the entries left come from a flush that failed before its transaction began (an onFlush listener that
     * throws, a lost connection), which neither commits nor rolls back. They must not be written with this flush.
     *
     * Not done by onFlush: Gedmo dispatches the postSoftDelete events of the current flush before it. Nor when the
     * transaction fails to begin: a connection that reconnects by itself begins it again.
     *
     * @see https://www.doctrine-project.org/projects/doctrine-orm/en/latest/reference/events.html#preflush
     */
    public function preFlush(PreFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $entityManagerId = spl_object_id($entityManager);
        $transaction = $this->transactions[$entityManagerId] ?? null;
        if (!$transaction instanceof Transaction
            || ($this->isEmpty($transaction) && !isset($this->confirmedTransactions[$entityManagerId]))
            || 0 !== $entityManager->getConnection()->getTransactionNestingLevel()
            || $this->isNestedFlush($entityManager)
        ) {
            return;
        }

        unset($this->confirmedTransactions[$entityManagerId]);
        $transaction->reset();
    }

    /**
     * It is called inside EntityManager#flush() after the changes to all the managed entities
     * and their associations have been computed.
     *
     * @see https://www.doctrine-project.org/projects/doctrine-orm/en/latest/reference/events.html#onflush
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $args->getObjectManager();
        $driver = $this->auditorDriver($entityManager);
        $transaction = $this->transaction($entityManager, $driver);
        // Populate transaction, with the blame context current during this flush: the audits are written at commit
        // time, when the context may already have been popped
        $flushTransaction = $this->flushTransaction($entityManager, $transaction);
        $flushTransaction->setBlameContext($this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->current());
        $this->provider->getTransactionManager()->populate($flushTransaction);

        // A single flusher per database transaction processes everything populated until the commit.
        if ($driver instanceof AuditorDriver) {
            $this->registerFlusher($entityManager, $transaction, $driver);
            // the DELETE of a replaced collection with orphanRemoval removes rows the unit of work does not audit
            $driver->armCollectionDeletions($this->deletesOrphans($entityManager) ? $entityManager : null);
        }
    }

    /**
     * Records the changes of an UPDATE, DELETE or INSERT statement run outside of a flush (`direct_queries: 'audit'`): they
     * are written with the entries of the flushes when the database transaction is committed, unless it is rolled
     * back to a savepoint created before the statement.
     *
     * @param list<array{object, array<string, array{mixed, mixed}>}> $updates    copies of the entities filled with their
     *                                                                            new row, and their changesets
     * @param list<array{object, mixed}>                              $removals   copies of the entities filled with their
     *                                                                            former row, and their identifiers
     * @param list<array{object, array<string, array{mixed, mixed}>}> $insertions copies of the entities filled with
     *                                                                            their row, and their changesets
     * @param bool                                                    $direct     false for the rows of a replaced
     *                                                                            collection with orphanRemoval that a
     *                                                                            flush deletes: entries of the flush
     */
    public function addDirectChanges(EntityManagerInterface $entityManager, array $updates, array $removals, array $insertions = [], bool $direct = true): void
    {
        $entityManagerId = spl_object_id($entityManager);
        $driver = $this->auditorDriver($entityManager);
        $transaction = $this->transaction($entityManager, $driver);

        $changes = new Transaction($entityManager, $transaction->getTransactionId());
        if ($direct) {
            $changes->markDirect();
        }

        $changes->setBlameContext($this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->current());
        foreach ($insertions as [$entity, $changeset]) {
            $changes->insert($entity, $changeset);
        }

        foreach ($updates as [$entity, $changeset]) {
            $changes->update($entity, $changeset);
        }

        foreach ($removals as [$entity, $id]) {
            $changes->remove($entity, $id);
            $changes->rememberRemovedId($entity, $id);
        }

        // the roots are resolved now, with the former values of the changed associations, as at the onFlush of a flush
        $configuration = $this->provider->getConfiguration();
        if ($configuration instanceof Configuration && $configuration->hasRoots()) {
            $this->rootResolver ??= new RootResolver($this->provider);
            foreach ([...$insertions, ...$updates, ...array_map(static fn (array $removal): array => [$removal[0], []], $removals)] as [$entity, $changeset]) {
                if ($configuration->hasRoots(DoctrineHelper::getRealClassName($entity))) {
                    $changes->addRoots($entity, $this->rootResolver->resolve($entityManager, $entity, $changeset));
                }
            }
        }

        $this->confirmedTransactions[$entityManagerId][] = [$changes, $driver?->getCurrentSavepoint()];
        if ($driver instanceof AuditorDriver) {
            $this->registerFlusher($entityManager, $transaction, $driver);
        }
    }

    /**
     * Whether the flush of $entityManager in progress has a removal entry of $entity already: scheduled for deletion, or
     * soft deleted by Gedmo (which keeps the row), inside an outer database transaction or not.
     */
    public function removesItself(EntityManagerInterface $entityManager, object $entity): bool
    {
        $entityManagerId = spl_object_id($entityManager);
        foreach ([$this->pendingTransactions[$entityManagerId][0] ?? null, $this->transactions[$entityManagerId] ?? null] as $transaction) {
            foreach ($transaction?->getRemoved() ?? [] as $removal) {
                if ($removal->source === $entity) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * It is called at the end of a successful EntityManager#flush(): the entries of a flush run inside an outer
     * database transaction join the ones that will be written when that transaction is committed (or by the running
     * flusher of the entity manager), unless the transaction is rolled back to a savepoint created before the flush.
     *
     * @see https://www.doctrine-project.org/projects/doctrine-orm/en/latest/reference/events.html#postflush
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $entityManagerId = spl_object_id($entityManager);
        $this->auditorDriver($entityManager)?->armCollectionDeletions(null);
        if (!isset($this->pendingTransactions[$entityManagerId])) {
            return;
        }

        [$pending] = $this->pendingTransactions[$entityManagerId];
        unset($this->pendingTransactions[$entityManagerId]);

        $driver = $this->auditorDriver($entityManager);
        $outer = $this->transaction($entityManager, $driver);
        $transaction = new Transaction($entityManager, $outer->getTransactionId(), $outer);
        $transaction->setBlameContext($pending->getBlameContext());
        $this->confirmedTransactions[$entityManagerId][] = [$transaction, $driver?->getCurrentSavepoint()];

        foreach ($pending->getInserted() as $dto) {
            $transaction->insert($dto->source, $dto->getChangeset());
        }

        foreach ($pending->getUpdated() as $dto) {
            $transaction->update($dto->source, $dto->getChangeset());
        }

        foreach ($pending->getRemoved() as $dto) {
            $transaction->remove($dto->source, $dto->getId());
        }

        foreach ($pending->getAssociated() as $dto) {
            $transaction->associate($dto->source, $dto->getTarget(), $dto->getMapping());
        }

        foreach ($pending->getAllRoots() as $entity => $roots) {
            $transaction->addRoots($entity, array_values($roots));
        }

        foreach ($pending->getDissociated() as $dto) {
            $transaction->dissociate($dto->source, $dto->getTarget(), $dto->getMapping());
        }

        // Identifiers of the entities deleted by this flush, captured before Doctrine reset them. The entries of the
        // previous flushes are not written yet: they name these entities too.
        $transaction->rememberRemovedIdsOf($pending);
    }

    public function postSoftDelete(LifecycleEventArgs $args): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $args->getObjectManager();
        $transaction = $this->transaction($entityManager, $this->auditorDriver($entityManager));

        if ($this->provider->isAudited($args->getObject())) {
            $this->flushTransaction($entityManager, $transaction)->remove(
                $args->getObject(),
                $this->id($entityManager, $args->getObject()),
            );
        }
    }

    /**
     * Forgets an entity manager that is not used any more, once its entries are written.
     */
    public function forget(EntityManagerInterface $entityManager): void
    {
        $id = spl_object_id($entityManager);
        // inside an outer database transaction, the entries are written later: when it is committed
        if (!$entityManager->getConnection()->isTransactionActive()) {
            unset($this->transactions[$id], $this->flushers[$id], $this->pendingTransactions[$id], $this->confirmedTransactions[$id], $this->runningFlushers[$id], $this->remoteAuditTables[$id]);
        }
    }

    public function reset(): void
    {
        $transactionActive = false;

        // the single-row statements kept by the insert buffers may reference stale database connections
        foreach ($this->provider->getAuditingServices() as $auditingService) {
            \assert($auditingService instanceof AuditingService);
            $entityManager = $auditingService->getEntityManager();
            $driver = $this->auditorDriver($entityManager);
            $driver?->getInsertBuffer()->forgetStatements();

            if (0 === $entityManager->getConnection()->getTransactionNestingLevel()) {
                // the flushers left come from flushes that failed before their transaction began
                $driver?->resetFlusherList();
            } else {
                $transactionActive = true;
            }
        }

        // The entries of a transaction in progress are still to be written. DBAL also counts one as active when it
        // failed to begin, until the connection is closed: preFlush drops its entries then.
        if ($transactionActive) {
            return;
        }

        $this->transactions = [];
        $this->flushers = [];
        $this->pendingTransactions = [];
        $this->confirmedTransactions = [];
        $this->runningFlushers = [];
        $this->remoteAuditTables = [];
    }

    /**
     * @internal this method is used to retrieve the wrapped driver from the given driver
     */
    public function getWrappedDriver(Driver $driver): \Closure|Driver
    {
        $that = $this;

        // if the driver is already a DHDriver, return it
        if ($driver instanceof AuditorDriver) {
            return $driver;
        }

        // if the driver is an instance of AbstractDriverMiddleware, return the wrapped driver
        if ($driver instanceof AbstractDriverMiddleware) {
            return \Closure::bind(fn (): \Closure|\Doctrine\DBAL\Driver
                // @var AbstractDriverMiddleware $this
                => $that->getWrappedDriver($this->wrappedDriver), $driver, AbstractDriverMiddleware::class)();
        }

        return \Closure::bind(function () use ($that): \Closure|Driver|null {
            /** @var Driver $this */
            $properties = new \ReflectionClass($this)->getProperties();
            foreach ($properties as $property) {
                $value = $property->getValue($this);
                if ($value instanceof Driver) {
                    return $that->getWrappedDriver($value);
                }
            }

            return null;
        }, $driver, Driver::class)() ?: $driver;
    }

    /**
     * Registers the flusher of the database transaction of the entity manager, unless it is registered already: it
     * processes, before the COMMIT, the entries of its transaction model and those confirmed since.
     */
    private function registerFlusher(EntityManagerInterface $entityManager, Transaction $transaction, AuditorDriver $driver): void
    {
        $entityManagerId = spl_object_id($entityManager);
        if (!isset($this->flushers[$entityManagerId])) {
            $this->flushers[$entityManagerId] = function () use ($transaction, $entityManager, $entityManagerId, $driver): void {
                $this->runningFlushers[$entityManagerId] = true;
                $hasEntries = false;
                // with a positive `batch_size`, audit entries are written by the driver when the transaction is committed
                $previousBuffer = $this->provider->useInsertBuffer($driver->getInsertBuffer());
                $previousChainHeads = $this->provider->useChainHeads(null);

                try {
                    // chained audit tables (integrity): their heads are locked until the COMMIT; an invalid integrity
                    // configuration throws here, and the flusher is still dropped
                    $chainHeads = $this->provider->createChainHeads($entityManager->getConnection());
                    $this->provider->useChainHeads($chainHeads);
                    if ($chainHeads instanceof ChainHeads) {
                        $this->provider->lockChainHeads($chainHeads, $entityManager->getConnection(), [
                            $transaction,
                            ...array_column($this->confirmedTransactions[$entityManagerId] ?? [], 0),
                        ]);
                    }

                    // a listener of the audit events may flush again: its entries are written in the same pass
                    for ($batch = $transaction; $batch instanceof Transaction; $batch = $this->nextConfirmedTransaction($entityManagerId)) {
                        $chainHeads?->addTransaction($batch->getTransactionId());
                        $hasEntries = $hasEntries || !$this->isEmpty($batch);
                        $this->provider->getTransactionManager()->process($batch);
                    }

                    $chainHeads?->save();
                } finally {
                    // a listener may have committed another transaction while this one is processed
                    $this->provider->useInsertBuffer($previousBuffer);
                    $this->provider->useChainHeads($previousChainHeads);
                    unset($this->runningFlushers[$entityManagerId], $this->confirmedTransactions[$entityManagerId], $this->flushers[$entityManagerId]);
                    if ($hasEntries) {
                        $this->addRollbackHandler($driver, $entityManager, $transaction->getTransactionId());
                    }

                    $transaction->reset();
                }
            };
            $driver->addFlusher($this->flushers[$entityManagerId]);
        }
    }

    /**
     * Whether the flush deletes a replaced collection with orphanRemoval (one-to-many: the ORM deletes the rows of the
     * elements) whose elements, or some of them (subclasses of a single table inheritance), are audited.
     */
    private function deletesOrphans(EntityManagerInterface $entityManager): bool
    {
        foreach ($entityManager->getUnitOfWork()->getScheduledCollectionDeletions() as $collection) {
            $mapping = $collection->getMapping();
            if (!$mapping->isOneToMany() || !$mapping->orphanRemoval) {
                continue;
            }

            $meta = $entityManager->getClassMetadata($mapping->targetEntity);
            foreach ([$meta->getName(), ...$meta->subClasses] as $class) {
                if ($this->provider->isAudited($class)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function auditorDriver(EntityManagerInterface $entityManager): ?AuditorDriver
    {
        // the driver of a connection never changes: unwrapped once per connection, not on every flush
        $connection = $entityManager->getConnection();
        $this->auditorDrivers ??= new \WeakMap();
        if (!$this->auditorDrivers->offsetExists($connection)) {
            $driver = $this->getWrappedDriver($connection->getDriver());
            $this->auditorDrivers[$connection] = $driver instanceof AuditorDriver ? $driver : false;
        }

        $driver = $this->auditorDrivers[$connection];

        return $driver instanceof AuditorDriver ? $driver : null;
    }

    /**
     * Returns the cached transaction model of the entity manager (one per entity manager).
     *
     * A flusher that ran forgets itself. One that left the driver's list without running was dropped because its
     * database transaction was rolled back or failed to commit: the entries left in the transaction model must not
     * be written with the next commit. A running flusher has left the list too.
     */
    private function transaction(EntityManagerInterface $entityManager, ?AuditorDriver $driver): Transaction
    {
        $entityManagerId = spl_object_id($entityManager);
        $transaction = ($this->transactions[$entityManagerId] ??= new Transaction($entityManager));

        $flusher = $this->flushers[$entityManagerId] ?? null;
        if ($flusher instanceof \Closure
            && !isset($this->runningFlushers[$entityManagerId])
            && !\in_array($flusher, $driver?->getFlusherList() ?? [], true)
        ) {
            unset($this->flushers[$entityManagerId], $this->confirmedTransactions[$entityManagerId]);
            $transaction->reset();
        }

        return $transaction;
    }

    /**
     * Returns the transaction model the current flush populates.
     *
     * A flush that opens its own database transaction populates the entity manager's transaction model: if the
     * flush fails, that whole transaction is rolled back and its flusher dropped. Inside an outer transaction,
     * a failed flush only rolls back to its savepoint: its entries are kept apart until postFlush confirms it.
     * Entries left by a flush that never reached postFlush are discarded once the outer transaction is over, or
     * once the entity manager has been reset (a failed flush closes it).
     */
    private function flushTransaction(EntityManagerInterface $entityManager, Transaction $transaction): Transaction
    {
        $entityManagerId = spl_object_id($entityManager);
        $unitOfWork = $entityManager->getUnitOfWork();

        if (0 === $entityManager->getConnection()->getTransactionNestingLevel()) {
            unset($this->pendingTransactions[$entityManagerId]);

            return $transaction;
        }

        if (($this->pendingTransactions[$entityManagerId][1] ?? null) !== $unitOfWork) {
            $this->pendingTransactions[$entityManagerId] = [new Transaction($entityManager), $unitOfWork];
        }

        return $this->pendingTransactions[$entityManagerId][0];
    }

    /**
     * Audit entries stored on another connection are written outside of the audited database transaction: they
     * are deleted if that transaction turns out to be rolled back after they were written.
     */
    private function addRollbackHandler(AuditorDriver $driver, EntityManagerInterface $entityManager, string $transactionId): void
    {
        $remoteAuditTables = $this->remoteAuditTables($entityManager);
        if ([] === $remoteAuditTables) {
            return;
        }

        $logger = $this->provider->getLogger();
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan
        $indexTable = $configuration->getRootIndexTableName();
        $driver->addRollbackHandler(static function () use ($remoteAuditTables, $transactionId, $logger, $indexTable): void {
            foreach ($remoteAuditTables as [$connection, $auditTables, $hasRoots]) {
                // the index rows of the transaction go with its entries
                foreach ($hasRoots ? [...$auditTables, $indexTable] : $auditTables as $auditTable) {
                    try {
                        $connection->executeStatement(\sprintf('DELETE FROM %s WHERE transaction_id = ?', $auditTable), [$transactionId]);
                    } catch (\Throwable $throwable) {
                        // The rollback is being reported: the failure is logged, not thrown, and the other audit
                        // tables are still cleaned up. The transaction id identifies the entries left behind.
                        $logger->error('The audit entries of the rolled-back transaction {transaction_id} could not be deleted from {table}.', [
                            'transaction_id' => $transactionId,
                            'table' => $auditTable,
                            'exception' => $throwable,
                        ]);
                    }
                }
            }
        });
    }

    /**
     * Returns the next entries confirmed by postFlush whose changes were not rolled back to a savepoint.
     */
    private function nextConfirmedTransaction(int $entityManagerId): ?Transaction
    {
        while ([] !== ($this->confirmedTransactions[$entityManagerId] ?? [])) {
            $confirmed = array_shift($this->confirmedTransactions[$entityManagerId]);
            [$transaction, $savepoint] = $confirmed;
            if (!$savepoint instanceof Savepoint || !$savepoint->isRolledBack()) {
                return $transaction;
            }
        }

        return null;
    }

    /**
     * Whether the flush that starts was called by a listener of another flush of the same entity manager, whose entries
     * are still to be written. Read from the call stack: a flush that failed leaves no other trace than its entries.
     */
    private function isNestedFlush(EntityManagerInterface $entityManager): bool
    {
        $unitOfWork = $entityManager->getUnitOfWork();
        $flushes = 0;
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ('commit' === $frame['function'] && ($frame['object'] ?? null) === $unitOfWork) {
                ++$flushes;
            }
        }

        return $flushes > 1;
    }

    private function isEmpty(Transaction $transaction): bool
    {
        return [] === $transaction->getInserted()
            && [] === $transaction->getUpdated()
            && [] === $transaction->getRemoved()
            && [] === $transaction->getAssociated()
            && [] === $transaction->getDissociated();
    }

    /**
     * Audit tables of the audited entities stored on another connection than the entity manager's one. Deleting
     * by transaction id in a table this transaction did not write to is harmless.
     *
     * @return list<array{Connection, list<string>, bool}> connection, audit tables, whether an entity stored there has roots
     */
    private function remoteAuditTables(EntityManagerInterface $entityManager): array
    {
        $entityManagerId = spl_object_id($entityManager);
        if (isset($this->remoteAuditTables[$entityManagerId])) {
            return $this->remoteAuditTables[$entityManagerId];
        }

        $connection = $entityManager->getConnection();
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan

        $remoteAuditTables = [];
        foreach ($configuration->getEntities() as $entity => $entityConfiguration) {
            $auditTable = $entityConfiguration['computed_audit_table_name'] ?? null;
            if (!\is_string($auditTable) || '' === $auditTable) {
                continue;
            }

            try {
                $storageConnection = $this->provider->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
            } catch (\Exception) {
                continue;
            }

            if ($storageConnection !== $connection) {
                $remoteAuditTables[spl_object_id($storageConnection)] ??= [$storageConnection, [], false];
                $remoteAuditTables[spl_object_id($storageConnection)][1][] = $auditTable;
                $remoteAuditTables[spl_object_id($storageConnection)][2] = $remoteAuditTables[spl_object_id($storageConnection)][2] || $configuration->hasRoots((string) $entity);
            }
        }

        return $this->remoteAuditTables[$entityManagerId] = array_values($remoteAuditTables);
    }
}
