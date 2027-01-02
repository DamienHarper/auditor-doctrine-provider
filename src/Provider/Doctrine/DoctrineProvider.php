<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine;

use DH\Auditor\Auditor;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\ProviderException;
use DH\Auditor\Masking\MaskStrategy;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Doctrine\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditInsertBuffer;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditor;
use DH\Auditor\Provider\Doctrine\Auditing\Event\DoctrineSubscriber;
use DH\Auditor\Provider\Doctrine\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Doctrine\Auditing\Integrity\KnownHeads;
use DH\Auditor\Provider\Doctrine\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Doctrine\Auditing\Transaction\TransactionManager;
use DH\Auditor\Provider\Doctrine\Model\Transaction;
use DH\Auditor\Provider\Doctrine\Persistence\Event\CreateSchemaListener;
use DH\Auditor\Provider\Doctrine\Persistence\Event\TableSchemaListener;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Provider\ProviderInterface;
use DH\Auditor\Provider\Service\AuditingServiceInterface;
use DH\Auditor\Tests\Provider\Doctrine\DoctrineProviderTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\ToolEvents;
use Gedmo\SoftDeleteable\SoftDeleteableListener;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @see DoctrineProviderTest
 */
final class DoctrineProvider extends AbstractProvider implements LoggerAwareInterface, ResetInterface
{
    /**
     * Item of the ORM metadata cache that holds the auditing attributes of the entities.
     *
     * @internal
     */
    public const string ATTRIBUTES_CACHE_KEY = '__DH_ATTRIBUTES__';

    /**
     * Retention options that, when given in the configuration, take precedence over the #[Auditable] ones.
     */
    private const array RETENTION_OPTIONS = ['max_age', 'max_entries'];

    /**
     * Maps each column name to its 1-based bind position for prepared statements.
     * Computed once from AuditInsertBuffer::COLUMNS and cached for the process lifetime.
     *
     * @var null|array<string, int>
     */
    private static ?array $fieldIndex = null;

    private readonly TransactionManager $transactionManager;

    /** @var array<string, Statement> */
    private array $preparedStatements = [];

    private ?DoctrineSubscriber $doctrineSubscriber = null;

    /**
     * Whether registerAuditingService() attaches the Doctrine listeners to the event manager of the entity manager.
     */
    private bool $attachesListeners = true;

    private ?DirectQueryAuditor $directQueryAuditor = null;

    private ?ContainerInterface $diffLabelResolverLocator = null;

    /**
     * Storage mappers configured by class name, by class name.
     *
     * @var array<class-string, object>
     */
    private array $storageMappers = [];

    private LoggerInterface $logger;

    /**
     * Buffer of the database transaction being committed, if any: with a positive `batch_size`, audit entries are
     * buffered instead of being inserted one by one.
     */
    private ?AuditInsertBuffer $activeBuffer = null;

    /**
     * Batch size of the active buffer, chosen when the buffer is set (see Configuration::isBatchSizeAuto()).
     */
    private int $activeBatchSize = 0;

    /**
     * Buffers replaced by useInsertBuffer(), with their batch size, most recent last: a buffer restored once a nested
     * commit is processed goes on with the size its first entries were written with.
     *
     * @var list<array{?AuditInsertBuffer, int}>
     */
    private array $replacedBuffers = [];

    /**
     * Root index rows already written for the current transaction id: an object with several entries in one
     * transaction (an insert and associations, several flushes) is indexed once per root and path.
     *
     * @var array<string, true>
     */
    private array $writtenRootRows = [];

    /**
     * Chain heads of the database transaction being committed, if any (integrity).
     */
    private ?ChainHeads $chainHeads = null;

    /**
     * Chain heads known to exist (integrity).
     */
    private readonly KnownHeads $knownHeads;

    private ?string $writtenRootRowsTransaction = null;

    public function __construct(ConfigurationInterface $configuration)
    {
        $this->configuration = $configuration;
        $this->logger = new NullLogger();
        $this->transactionManager = new TransactionManager($this);
        $this->knownHeads = new KnownHeads();

        \assert($this->configuration instanceof Configuration);    // helps PHPStan
        $this->configuration->setProvider($this);
    }

    public function getTransactionManager(): TransactionManager
    {
        return $this->transactionManager;
    }

    /**
     * Reports the failures that cannot be thrown without hiding the original one, e.g. audit entries stored on
     * another connection that could not be deleted after their transaction was rolled back.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    public function setDiffLabelResolverLocator(ContainerInterface $locator): void
    {
        $this->diffLabelResolverLocator = $locator;
    }

    public function getDiffLabelResolverLocator(): ?ContainerInterface
    {
        return $this->diffLabelResolverLocator;
    }

    #[\Override]
    public function registerAuditingService(AuditingServiceInterface $service): ProviderInterface
    {
        parent::registerAuditingService($service);

        \assert($service instanceof AuditingService);    // helps PHPStan
        $entityManager = $service->getEntityManager();

        // UPDATE and DELETE statements run outside of a flush (`direct_queries` option), watched by the DBAL
        // middleware: the listeners of the flush are not involved, the bundle leaving them to the container
        $this->watchDirectQueries($entityManager);

        if (!$this->attachesListeners) {
            return $this;
        }
        $evm = $entityManager->getEventManager();

        // Register audit listeners
        $evm->addEventListener([Events::loadClassMetadata], new TableSchemaListener());
        $evm->addEventListener([ToolEvents::postGenerateSchemaTable], new CreateSchemaListener($this));

        // A single subscriber for every entity manager: its state is kept per entity manager, and entity managers
        // sharing an event manager do not get it twice
        $doctrineSubscriber = $this->getDoctrineSubscriber();
        $evm->addEventListener([Events::preFlush, Events::onFlush, Events::postFlush], $doctrineSubscriber);

        // Register soft delete listener if Gedmo SoftDeleteable is available
        if (class_exists(SoftDeleteableListener::class)) {
            $evm->addEventListener([SoftDeleteableListener::POST_SOFT_DELETE], $doctrineSubscriber);
        }

        return $this;
    }

    /**
     * Leaves the Doctrine listeners to the caller: registerAuditingService() no longer attaches them to the event
     * manager of the entity manager, and the caller attaches getDoctrineSubscriber() (preFlush, onFlush, postFlush and
     * Gedmo's postSoftDelete) and CreateSchemaListener (postGenerateSchemaTable) itself.
     *
     * A dependency injection container uses it to declare them as lazy listeners of the event managers: they are
     * registered with an event manager when it is created and build the provider on the first flush, so the flushes
     * run before anything else builds the provider are audited too. TableSchemaListener does nothing any more and is
     * not needed.
     *
     * @throws ProviderException when auditing services are already registered: their listeners are attached
     */
    public function disableListenerAttachment(): void
    {
        if ([] !== $this->auditingServices) {
            throw new ProviderException('The Doctrine listeners are already attached: disable their attachment before registering the auditing services.');
        }

        $this->attachesListeners = false;
    }

    /**
     * The subscriber that audits the flushes of the auditing entity managers (preFlush, onFlush, postFlush and
     * Gedmo's postSoftDelete), shared by all of them and reset by reset().
     */
    public function getDoctrineSubscriber(): DoctrineSubscriber
    {
        if (!$this->doctrineSubscriber instanceof DoctrineSubscriber) {
            $this->doctrineSubscriber = new DoctrineSubscriber($this);
        }

        return $this->doctrineSubscriber;
    }

    /**
     * The auditor of the UPDATE and DELETE statements run outside of a flush (`direct_queries` option).
     */
    public function getDirectQueryAuditor(): DirectQueryAuditor
    {
        return $this->directQueryAuditor ??= new DirectQueryAuditor($this);
    }

    /**
     * Resets the provider state for long-running processes (e.g. Symfony Messenger workers).
     *
     * Clears cached prepared statements that may reference stale database connections
     * after a connection reset, and resets the transaction caches of the subscriber.
     */
    public function reset(): void
    {
        // The buffer of a commit in progress is left in use: it is restored by the flusher processing that commit,
        // and without it an INSERT failure would be ignored by the auditor instead of failing the commit.
        $this->preparedStatements = [];
        $this->knownHeads->clear();

        $this->doctrineSubscriber?->reset();
        $this->directQueryAuditor?->reset();
    }

    public function isStorageMapperRequired(): bool
    {
        return \count($this->getStorageServices()) > 1;
    }

    public function getAuditingServiceForEntity(string $entity): AuditingService
    {
        foreach ($this->auditingServices as $service) {
            \assert($service instanceof AuditingService);   // helps PHPStan

            try {
                // entity is managed by the entity manager of this service
                $service->getEntityManager()->getClassMetadata($entity)->getTableName();

                return $service;
            } catch (\Exception) {
            }
        }

        throw new InvalidArgumentException(\sprintf('Auditing service not found for "%s".', $entity));
    }

    public function getStorageServiceForEntity(string $entity): StorageService
    {
        $this->checkStorageMapper();

        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $storageMapper = $this->configuration->getStorageMapper();

        if (null === $storageMapper || 1 === \count($this->getStorageServices())) {
            // No mapper and only 1 storage entity manager
            /** @var array<StorageService> $services */
            $services = $this->getStorageServices();

            return array_values($services)[0];
        }

        if (\is_string($storageMapper) && class_exists($storageMapper)) {
            // instantiated once, not for every audit entry
            $storageMapper = $this->storageMappers[$storageMapper] ??= new $storageMapper();
        }

        \assert(\is_callable($storageMapper));   // helps PHPStan

        return $storageMapper($entity, $this->getStorageServices());
    }

    /**
     * Sets the chain heads the entries of chained audit tables are linked with, and returns the previous ones. The
     * caller saves them before the COMMIT, then restores the previous ones.
     *
     * @internal
     */
    public function useChainHeads(?ChainHeads $chainHeads): ?ChainHeads
    {
        $previous = $this->chainHeads;
        $this->chainHeads = $chainHeads;

        return $previous;
    }

    /**
     * New chain heads for the database transaction of $connection, null when no audit table is chained.
     *
     * @internal
     */
    public function createChainHeads(?Connection $connection = null): ?ChainHeads
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        return $this->configuration->hasIntegrity() ? $this->newChainHeads($connection) : null;
    }

    /**
     * New chain heads, e.g. to write a checkpoint; with $connection, the heads of another connection are refused.
     *
     * @internal
     */
    public function newChainHeads(?Connection $connection = null): ChainHeads
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        return new ChainHeads($this->configuration->getChainTableName(), $this->knownHeads, $connection);
    }

    /**
     * Locks at once the heads of the chained audit tables the given transaction models write to on $connection, so
     * that concurrent transactions lock them in the same order. A table missed here is locked at its first entry.
     *
     * @internal
     *
     * @param iterable<Transaction> $transactions
     */
    public function lockChainHeads(ChainHeads $chainHeads, Connection $connection, iterable $transactions): void
    {
        $auditTables = [];
        $classes = [];
        foreach ($transactions as $transaction) {
            foreach ([$transaction->getInserted(), $transaction->getUpdated(), $transaction->getRemoved()] as $dtos) {
                foreach ($dtos as $dto) {
                    $classes[$dto->source::class] = true;
                }
            }

            foreach ([$transaction->getAssociated(), $transaction->getDissociated()] as $dtos) {
                foreach ($dtos as $dto) {
                    $classes[$dto->source::class] = true;
                    $classes[$dto->getTarget()::class] = true;
                }
            }
        }

        foreach (array_keys($classes) as $class) {
            $auditTable = $this->chainedAuditTable($class, $connection);
            if (null !== $auditTable) {
                $auditTables[] = $auditTable;
            }
        }

        $chainHeads->lock($connection, $auditTables);
    }

    /**
     * The audit table of an entity class when it is chained and stored on $connection, null otherwise.
     *
     * @internal
     */
    public function chainedAuditTable(string $class, Connection $connection): ?string
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $class = DoctrineHelper::getRealClassName($class);
        $entities = $this->configuration->getEntities();
        $auditTable = \is_array($entities[$class] ?? null) ? ($entities[$class]['computed_audit_table_name'] ?? null) : null;

        return \is_string($auditTable) && $this->configuration->isChainedAuditTable($auditTable)
            && $this->getStorageServiceForEntity($class)->getEntityManager()->getConnection() === $connection ? $auditTable : null;
    }

    /**
     * Sets the buffer of the database transaction being committed (null when no commit is in progress) and returns
     * the previous one, to restore once that commit is processed: a commit may happen while another one is processed.
     *
     * @internal
     */
    public function useInsertBuffer(?AuditInsertBuffer $buffer): ?AuditInsertBuffer
    {
        $previous = $this->activeBuffer;
        $last = array_key_last($this->replacedBuffers);
        $replaced = null === $last ? null : $this->replacedBuffers[$last];
        if (null !== $replaced && $replaced[0] === $buffer) {
            // the buffer of a commit still being processed is restored
            array_pop($this->replacedBuffers);
            $this->activeBatchSize = $replaced[1];
        } else {
            $this->replacedBuffers[] = [$previous, $this->activeBatchSize];
            $this->activeBatchSize = $buffer instanceof AuditInsertBuffer ? ($buffer->batchSize ?? $this->batchSize()) : 0;
        }

        $this->activeBuffer = $buffer;

        return $previous;
    }

    public function persist(LifecycleEvent $event): void
    {
        $payload = $event->getPayload();
        $auditTable = $payload['table'];
        $entity = $payload['entity'];
        $roots = \is_array($payload['roots'] ?? null) ? $payload['roots'] : [];
        unset($payload['table'], $payload['entity'], $payload['roots']);

        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $isChained = $this->configuration->isChainedAuditTable($auditTable);
        if ($isChained && \is_string($payload['created_at'] ?? null)) {
            // a chained table stores the date to the second: its hash covers the value read back, and MySQL DATETIME
            // and PostgreSQL TIMESTAMP(0) round a fraction (also one set by a listener, or an entry dispatched by hand)
            $payload['created_at'] = mb_substr($payload['created_at'], 0, 19);
        }

        if ($isChained && $this->isPersistedApart($entity, $payload['transaction_id'] ?? null)) {
            // outside of a commit (an entry dispatched by hand, also while another connection commits): linked in a
            // database transaction of its own, or in a savepoint of the current one
            $this->persistLinked($event, $entity);

            return;
        }

        $columns = $isChained ? AuditInsertBuffer::CHAINED_COLUMNS : AuditInsertBuffer::COLUMNS;
        $buffer = $this->activeBuffer;
        $batchSize = $this->activeBatchSize;
        if ($batchSize > 0 && $buffer instanceof AuditInsertBuffer) {
            // written when the database transaction is committed: the id of the audit entry is not known yet
            try {
                $connection = $this->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
                if ($isChained) {
                    \assert($this->chainHeads instanceof ChainHeads);
                    [$payload['hash'], $payload['previous_hash']] = $this->chainHeads->link($connection, $auditTable, $payload);
                }

                $buffer->add($connection, $auditTable, $this->row($payload, $columns), $batchSize, $columns);
                foreach ($this->rootRows($roots, $auditTable, $payload) as $rootRow) {
                    $buffer->add($connection, $this->rootIndexTable(), $rootRow, $batchSize, AuditInsertBuffer::ROOT_COLUMNS);
                }
            } catch (\Throwable $throwable) {
                // the auditor ignores this exception: the buffer reports it when the transaction is committed
                $buffer->fail($throwable);
            }

            return;
        }

        $connection = $this->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
        if ($isChained) {
            // the head moves once the entry is written: an INSERT that fails (its exception may be ignored when
            // another storage provider stored the entry) leaves the chain as it was
            \assert($this->chainHeads instanceof ChainHeads);
            [$payload['hash'], $payload['previous_hash']] = $this->chainHeads->next($connection, $auditTable, $payload);
        }

        $cacheKey = spl_object_id($connection).'.'.$auditTable;
        $isPostgreSQL = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;

        if (!isset($this->preparedStatements[$cacheKey])) {
            // PostgreSQL requires an explicit ::jsonb cast for jsonb columns in prepared statements
            // (the driver otherwise infers the placeholder type as text, causing a type mismatch).
            $jsonCast = $isPostgreSQL ? '::jsonb' : '';
            $keys = $columns;
            $placeholders = \array_map(
                static fn (string $col): string => \in_array($col, AuditInsertBuffer::JSON_COLUMNS, true)
                    ? '?'.$jsonCast
                    : '?',
                $keys
            );
            $query = \sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $auditTable,
                implode(', ', $keys),
                implode(', ', $placeholders)
            );

            // On PostgreSQL, lastInsertId() runs a SELECT LASTVAL() query: the id is returned by the INSERT instead.
            if ($isPostgreSQL) {
                $query .= ' RETURNING id';
            }

            $this->preparedStatements[$cacheKey] = $connection->prepare($query);
        }

        $statement = $this->preparedStatements[$cacheKey];

        // the chained columns start with the other ones: one index serves both
        $fieldIndex = self::$fieldIndex ??= \array_map(
            static fn (int $i): int => $i + 1,
            array_flip(AuditInsertBuffer::CHAINED_COLUMNS)
        );

        foreach ($payload as $key => $value) {
            $statement->bindValue($fieldIndex[$key], $value);
        }

        if ($isPostgreSQL) {
            $id = $statement->executeQuery()->fetchOne();
        } else {
            $statement->executeStatement();
            $id = $connection->lastInsertId();
        }

        if ($isChained) {
            \assert($this->chainHeads instanceof ChainHeads && \is_string($payload['hash']));
            $this->chainHeads->move($connection, $auditTable, $payload['hash']);
        }

        $rootRows = $this->rootRows($roots, $auditTable, $payload);
        if ([] !== $rootRows) {
            $rootCacheKey = spl_object_id($connection).'.'.$this->rootIndexTable();
            $this->preparedStatements[$rootCacheKey] ??= $connection->prepare(\sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $this->rootIndexTable(),
                implode(', ', AuditInsertBuffer::ROOT_COLUMNS),
                implode(', ', array_fill(0, \count(AuditInsertBuffer::ROOT_COLUMNS), '?')),
            ));

            foreach ($rootRows as $rootRow) {
                foreach ($rootRow as $index => $value) {
                    $this->preparedStatements[$rootCacheKey]->bindValue($index + 1, $value);
                }

                $this->preparedStatements[$rootCacheKey]->executeStatement();
            }
        }

        $payload = $event->getPayload();
        $payload['id'] = is_numeric($id) ? (int) $id : 0;
        $event->setPayload($payload);
    }

    /**
     * Returns true if $entity is auditable.
     */
    public function isAuditable(object|string $entity): bool
    {
        $class = DoctrineHelper::getRealClassName($entity);
        // is $entity part of audited entities?
        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        // no => $entity is not audited
        return \array_key_exists($class, $this->configuration->getEntities());
    }

    /**
     * Returns true if $entity is auditable and has an audit table.
     *
     * An auditable entity has no audit table when the "skip_disabled_entities" option is on and the entity is
     * disabled by its configuration (e.g. #[Auditable(enabled: false)]).
     */
    public function hasAuditTable(object|string $entity): bool
    {
        if (!$this->isAuditable($entity)) {
            return false;
        }

        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        return !$this->configuration->isAuditTableSkipped(DoctrineHelper::getRealClassName($entity));
    }

    /**
     * Returns true if $entity is audited.
     */
    public function isAudited(object|string $entity): bool
    {
        return !$this->getEntityNotAuditedReason($entity) instanceof NotAuditedReason;
    }

    /**
     * Returns true if $field is audited.
     *
     * A field is audited when its entity is audited, the field is not ignored (globally, for its entity, or by
     * #[Ignore]) and, when "audited_columns" is set for its entity, is listed there. When $entity is an object, the
     * "ignored_columns_resolver" is applied too.
     */
    public function isAuditedField(object|string $entity, string $field): bool
    {
        return !$this->getFieldNotAuditedReason($entity, $field) instanceof NotAuditedReason;
    }

    /**
     * Why the changes of $entity, or of its $field when given, are not audited; null when they are. It is what
     * isAudited() and isAuditedField() answer from.
     */
    public function getNotAuditedReason(object|string $entity, ?string $field = null): ?NotAuditedReason
    {
        return null === $field ? $this->getEntityNotAuditedReason($entity) : $this->getFieldNotAuditedReason($entity, $field);
    }

    public function supportsStorage(): bool
    {
        return true;
    }

    public function supportsAuditing(): bool
    {
        return true;
    }

    public function setStorageMapper(callable $storageMapper): void
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $this->configuration->setStorageMapper($storageMapper);
    }

    public function loadAttributes(EntityManagerInterface $entityManager, array $entities): self
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $ormConfiguration = $entityManager->getConfiguration();
        $metadataCache = $ormConfiguration->getMetadataCache();

        $attributeLoader = new AttributeLoader($entityManager);

        if ($metadataCache instanceof CacheItemPoolInterface) {
            $item = $metadataCache->getItem(self::ATTRIBUTES_CACHE_KEY);
            if (!$item->isHit() || !\is_array($attributeEntities = $item->get())) {
                $attributeEntities = $attributeLoader->load();
                $item->set($attributeEntities);
                $metadataCache->save($item);
            }
        } else {
            $attributeEntities = $attributeLoader->load();
        }

        $merged = array_merge($entities, $attributeEntities);

        foreach (array_keys($attributeEntities) as $entity) {
            if (!\is_array($entities[$entity] ?? null)) {
                continue;
            }

            if (!\is_array($merged[$entity])) {
                continue;
            }

            // Retention settings given in the configuration (e.g. bundle YAML) take precedence over the attribute
            // ones, key by key, so that they can be overridden per environment (an explicit null disables the
            // attribute value).
            foreach (self::RETENTION_OPTIONS as $option) {
                if (\array_key_exists($option, $entities[$entity])) {
                    $merged[$entity][$option] = $entities[$entity][$option];
                }
            }

            // So does a configured "integrity", unless null: null leaves the choice to the attribute, then to the
            // provider option.
            if (null !== ($entities[$entity]['integrity'] ?? null)) {
                $merged[$entity]['integrity'] = $entities[$entity]['integrity'];
            }

            // And a configured "direct_queries", unless null.
            if (null !== ($entities[$entity]['direct_queries'] ?? null)) {
                $merged[$entity]['direct_queries'] = $entities[$entity]['direct_queries'];
            }

            // An entity disabled in the configuration is loaded disabled despite #[Auditable]. A configured `true`
            // cannot re-enable an #[Auditable(enabled: false)] entity: auditor-bundle sets it by default on every entity.
            if (false === ($entities[$entity]['enabled'] ?? null)) {
                $merged[$entity]['enabled'] = false;
            }

            // Roles given in the configuration take precedence over the #[Security] ones, scope by scope: an empty
            // array or a scope missing from the configuration (e.g. a typo) never lifts a #[Security] restriction.
            if (\is_array($entities[$entity]['roles'] ?? null)) {
                $attributeRoles = $merged[$entity]['roles'] ?? null;
                $merged[$entity]['roles'] = array_replace(\is_array($attributeRoles) ? $attributeRoles : [], $entities[$entity]['roles']);
            }

            // Properties ignored in the configuration are added to the #[Ignore] ones: neither can audit a property
            // that the other ignores.
            if (\is_array($entities[$entity]['ignored_columns'] ?? null)) {
                $attributeIgnoredColumns = $merged[$entity]['ignored_columns'] ?? [];
                $merged[$entity]['ignored_columns'] = array_values(array_unique([
                    ...(\is_array($attributeIgnoredColumns) ? $attributeIgnoredColumns : []),
                    ...$entities[$entity]['ignored_columns'],
                ]));
            }

            // Roots given in the configuration are added to the #[AuditRoot] ones.
            if (\is_array($entities[$entity]['roots'] ?? null)) {
                $attributeRoots = $merged[$entity]['roots'] ?? [];
                $merged[$entity]['roots'] = array_values(array_unique([
                    ...(\is_array($attributeRoots) ? $attributeRoots : []),
                    ...$entities[$entity]['roots'],
                ]));
            }

            // The allowlist only exists in the configuration.
            if (\array_key_exists('audited_columns', $entities[$entity])) {
                $merged[$entity]['audited_columns'] = $entities[$entity]['audited_columns'];
            }
        }

        // A keyed hash without its secret would only fail at the first flush of the entity: fail when the entities are
        // loaded instead.
        if (null === $this->configuration->getMaskSecret()) {
            foreach ($attributeEntities as $entity => $options) {
                $masks = \is_array($options) ? ($options['masks'] ?? []) : [];
                if (\is_array($masks) && \in_array(MaskStrategy::KeyedHash->value, $masks, true)) {
                    throw new InvalidArgumentException(\sprintf('"%s" has a #[Mask] field with the "keyed_hash" strategy, which needs the "mask_secret" option of the provider.', $entity));
                }
            }
        }

        $this->configuration->setEntities($merged);

        return $this;
    }

    private function getEntityNotAuditedReason(object|string $entity): ?NotAuditedReason
    {
        \assert($this->auditor instanceof Auditor);
        if (!$this->auditor->getConfiguration()->enabled) {
            return NotAuditedReason::AuditorDisabled;
        }

        // auditing switched off for this provider with Auditor::disableAuditing()
        if ($this->auditor->hasProvider(self::class) && !$this->auditor->isAuditingEnabled($this)) {
            return NotAuditedReason::ProviderDisabled;
        }

        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $entities = $this->configuration->getEntities();
        $class = DoctrineHelper::getRealClassName($entity);
        if (!\array_key_exists($class, $entities)) {
            return NotAuditedReason::EntityNotAuditable;
        }

        return (bool) ($entities[$class]['enabled'] ?? true) ? null : NotAuditedReason::EntityDisabled;
    }

    private function getFieldNotAuditedReason(object|string $entity, string $field): ?NotAuditedReason
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        if (\in_array($field, $this->configuration->getIgnoredColumns(), true)) {
            return NotAuditedReason::FieldIgnoredGlobally;
        }

        $reason = $this->getEntityNotAuditedReason($entity);
        if ($reason instanceof NotAuditedReason) {
            return $reason;
        }

        $entityOptions = $this->configuration->getEntities()[DoctrineHelper::getRealClassName($entity)];
        if (isset($entityOptions['ignored_columns']) && \in_array($field, $entityOptions['ignored_columns'], true)) {
            return NotAuditedReason::FieldIgnored;
        }

        if (\is_array($entityOptions['audited_columns'] ?? null) && !\in_array($field, $entityOptions['audited_columns'], true)) {
            return NotAuditedReason::FieldNotListed;
        }

        return \is_object($entity) && \in_array($field, $this->configuration->resolveIgnoredColumns($entity), true)
            ? NotAuditedReason::FieldIgnoredByResolver
            : null;
    }

    /**
     * Has the DBAL middleware of the connection of $entityManager report the UPDATE and DELETE statements run outside
     * of a flush, unless the `direct_queries` option is "ignore" (the default). With "ignore", an entity may still set
     * its own: the first statement that may write tells (the entities are known by then), and the middleware stops
     * looking when none does.
     */
    private function watchDirectQueries(EntityManagerInterface $entityManager): void
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $driver = $this->getDoctrineSubscriber()->getWrappedDriver($entityManager->getConnection()->getDriver());
        if ($driver instanceof AuditorDriver) {
            // a provider built again for the same connection (tests, workers) replaces the previous one
            $driver->watchDirectQueries($this->getDirectQueryAuditor());
        }
    }

    /**
     * Batch size of the audit entries of a transaction: the `batch_size` option, or with "auto", AUTO_BATCH_SIZE unless
     * something could read the id of a persisted entry, which a buffered entry does not have.
     */
    private function batchSize(): int
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        if (!$this->configuration->isBatchSizeAuto()) {
            return $this->configuration->getBatchSize();
        }

        return $this->canReadEntryIds() ? 0 : $this->configuration->getBatchSize();
    }

    /**
     * Whether a LifecycleEvent listener runs after the auditor's subscriber, which persists the entries, or a storage
     * provider persists them after this one: both get the payload once this provider has added the id to it. Listeners
     * are compared by their position in the sorted list, so that one of the same priority added later counts too.
     */
    private function canReadEntryIds(): bool
    {
        $auditor = $this->getAuditor();
        $subscriberSeen = false;
        foreach ($auditor->getEventDispatcher()->getListeners(LifecycleEvent::class) as $listener) {
            if ($subscriberSeen) {
                return true;
            }

            $subscriberSeen = $listener instanceof AuditEventSubscriber || (\is_array($listener) && ($listener[0] ?? null) instanceof AuditEventSubscriber);
        }

        if (!$subscriberSeen) {
            // the subscriber is not listed as such (a listener wrapped by a decorator, such as the TraceableEventDispatcher
            // of the Symfony profiler while it dispatches): nothing tells when the other listeners run
            return true;
        }

        $after = false;
        foreach ($auditor->getProviders() as $provider) {
            if ($provider === $this) {
                $after = true;
            } elseif ($after && $provider->supportsStorage() && $auditor->isStorageEnabled($provider)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rows of the audit root index for an audit entry, ordered like AuditInsertBuffer::ROOT_COLUMNS.
     *
     * @param array<array-key, mixed> $roots
     * @param array<array-key, mixed> $payload
     *
     * @return list<list<mixed>>
     */
    private function rootRows(array $roots, string $auditTable, array $payload): array
    {
        $transactionId = \is_string($payload['transaction_id'] ?? null) ? $payload['transaction_id'] : null;
        if ($transactionId !== $this->writtenRootRowsTransaction) {
            $this->writtenRootRows = [];
            $this->writtenRootRowsTransaction = $transactionId;
        }

        $rows = [];
        foreach ($roots as $root) {
            if (!\is_array($root)) {
                continue;
            }

            $key = implode("\0", [$root['root_class'] ?? '', $root['root_id'] ?? '', $root['root_path'] ?? '', $auditTable, $payload['object_id'] ?? '']);
            if (isset($this->writtenRootRows[$key])) {
                continue;
            }

            $this->writtenRootRows[$key] = true;
            $rows[] = [
                $root['root_class'] ?? null,
                $root['root_id'] ?? null,
                $root['root_path'] ?? null,
                $auditTable,
                $payload['object_id'],
                $payload['transaction_id'],
                $payload['created_at'],
            ];
        }

        return $rows;
    }

    private function rootIndexTable(): string
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        return $this->configuration->getRootIndexTableName();
    }

    /**
     * Whether an entry of a chained audit table is persisted apart from the commit in progress: there is none, or it
     * commits another connection and the entry is not one of its transactions (an entry dispatched by hand). An entry
     * of that transaction stored on another connection is refused when its head is locked.
     */
    private function isPersistedApart(string $entity, mixed $transactionId): bool
    {
        if (!$this->chainHeads instanceof ChainHeads) {
            return true;
        }

        return !$this->chainHeads->accepts($this->getStorageServiceForEntity($entity)->getEntityManager()->getConnection())
            && !$this->chainHeads->hasTransaction($transactionId);
    }

    /**
     * Persists an entry of a chained audit table outside of a commit: its chain head is locked and saved around it,
     * in a database transaction of its own, or a savepoint of the current one.
     */
    private function persistLinked(LifecycleEvent $event, string $entity): void
    {
        $connection = $this->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
        $persist = function () use ($event): void {
            \assert($this->configuration instanceof Configuration);   // helps PHPStan
            $chainHeads = $this->newChainHeads();
            $previous = $this->useChainHeads($chainHeads);
            // written now, with its head: never in the buffer of a commit of another connection, written later
            [$buffer, $batchSize] = [$this->activeBuffer, $this->activeBatchSize];
            [$this->activeBuffer, $this->activeBatchSize] = [null, 0];

            try {
                $this->persist($event);
                $chainHeads->save();
            } finally {
                [$this->activeBuffer, $this->activeBatchSize] = [$buffer, $batchSize];
                $this->useChainHeads($previous);
            }
        };

        // in the current database transaction, a savepoint: a failure leaves neither the entry nor a moved head
        $connection->transactional($persist);
    }

    /**
     * Values of the audit entry, ordered like $columns (AuditInsertBuffer::COLUMNS, or CHAINED_COLUMNS).
     *
     * @param array<array-key, mixed> $payload
     * @param list<string>            $columns
     *
     * @return list<mixed>
     */
    private function row(array $payload, array $columns = AuditInsertBuffer::COLUMNS): array
    {
        $row = [];
        foreach ($columns as $column) {
            if (!\array_key_exists($column, $payload)) {
                // LifecycleEvent requires every column it knows of: guards against a column it does not require yet
                throw new \LogicException(\sprintf('The audit entry has no "%s" value.', $column));
            }

            $row[] = $payload[$column];
        }

        return $row;
    }

    private function checkStorageMapper(): self
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        if (null === $this->configuration->getStorageMapper() && $this->isStorageMapperRequired()) {
            throw new ProviderException('You must provide a mapper callback to map audits to storage.');
        }

        return $this;
    }
}
