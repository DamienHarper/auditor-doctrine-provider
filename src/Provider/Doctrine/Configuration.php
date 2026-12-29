<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\ConfigurationTest;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @see ConfigurationTest
 */
final class Configuration implements ConfigurationInterface
{
    /**
     * Minimum length, in bytes, of the "mask_secret" option.
     */
    public const int MASK_SECRET_MIN_LENGTH = 32;

    /**
     * Value of the "batch_size" option that buffers the audit entries unless something can read their id.
     */
    public const string BATCH_SIZE_AUTO = 'auto';

    /**
     * Batch size of the "auto" value.
     */
    public const int AUTO_BATCH_SIZE = 500;

    /** `direct_queries`: the UPDATE, DELETE and INSERT statements run outside of a flush are left alone. */
    public const string DIRECT_QUERIES_IGNORE = 'ignore';

    /** `direct_queries`: a warning is logged for each UPDATE, DELETE or INSERT on an audited table outside of a flush. */
    public const string DIRECT_QUERIES_WARN = 'warn';

    /** `direct_queries`: the rows an UPDATE, DELETE or INSERT statement run outside of a flush changes are audited. */
    public const string DIRECT_QUERIES_AUDIT = 'audit';

    /** `direct_queries_unsupported`: a statement that cannot be audited is refused before it runs. */
    public const string DIRECT_QUERIES_UNSUPPORTED_THROW = 'throw';

    /** `direct_queries_unsupported`: a statement that cannot be audited runs without audit, and a warning is logged. */
    public const string DIRECT_QUERIES_UNSUPPORTED_LOG = 'log';

    private ?DoctrineProvider $provider = null;

    private readonly string $tablePrefix;

    private readonly string $tableSuffix;

    /**
     * @var array<string>
     */
    private readonly array $ignoredColumns;

    private ?array $entities = null;

    private bool $isViewerEnabled;

    private int $viewerPageSize;

    private readonly bool $utf8Convert;

    private readonly bool $fullSnapshotOnRemove;

    private readonly ?string $maskSecret;

    private readonly int $batchSize;

    private readonly bool $batchSizeAuto;

    private readonly bool $compression;

    /** @var self::DIRECT_QUERIES_AUDIT|self::DIRECT_QUERIES_IGNORE|self::DIRECT_QUERIES_WARN */
    private readonly string $directQueries;

    private readonly int $directQueriesMaxRows;

    /** @var self::DIRECT_QUERIES_UNSUPPORTED_* */
    private readonly string $directQueriesUnsupported;

    private readonly bool $skipDisabledEntities;

    private readonly bool $integrity;

    private readonly ?string $integritySigningKey;

    /**
     * @var list<string>
     */
    private readonly array $integrityVerifyKeys;

    private ?CheckpointSigner $checkpointSigner = null;

    /**
     * @var list<TimestampAuthorityInterface>
     */
    private readonly array $timestampAuthorities;

    /**
     * @var list<string>
     */
    private readonly array $timestampTrustedCertificates;

    /**
     * @var list<string>
     */
    private readonly array $timestampUntrustedCertificates;

    /**
     * Whether each audit table is chained, by lowercased table name (see getChainedAuditTables()).
     *
     * @var null|array<string, bool>
     */
    private ?array $chainedAuditTables = null;

    /** Whether a direct query may be looked at (see watchesDirectQueries()), once known. */
    private ?bool $watchesDirectQueries = null;

    /**
     * Entities disabled by their configuration (before any runtime change), when "skip_disabled_entities" is on.
     *
     * @var null|array<string, true>
     */
    private ?array $skippedEntities = null;

    /**
     * Entities enabled (true) or disabled (false) at runtime before the provider has loaded the attributes: applied
     * once they are loaded, after the snapshot of the skipped entities.
     *
     * @var array<string, bool>
     */
    private array $pendingEnabled = [];

    private bool $initialized = false;

    /**
     * @var null|callable
     */
    private $storageMapper;

    /**
     * @var null|callable(object): mixed
     */
    private $ignoredColumnsResolver;

    /**
     * @var null|callable(object): mixed
     */
    private $rootResolver;

    /**
     * @var null|callable(object): ?string
     */
    private $entityLabelResolver;

    /**
     * @var null|callable(Query, string): void
     */
    private $readScope;

    private array $attributeLoaded = [];

    public function __construct(array $options)
    {
        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $config = $resolver->resolve($options);

        $this->tablePrefix = $config['table_prefix'];
        $this->tableSuffix = $config['table_suffix'];
        $this->ignoredColumns = $config['ignored_columns'];

        if (isset($config['entities']) && !empty($config['entities'])) {
            // use entity names as array keys for easier lookup
            foreach ($config['entities'] as $auditedEntity => $entityOptions) {
                $this->entities[$auditedEntity] = $entityOptions;
            }
        }

        $this->isViewerEnabled = self::isViewerEnabledInConfig($config['viewer']);
        $this->viewerPageSize = self::getViewerPageSizeFromConfig($config['viewer']);
        $this->utf8Convert = $config['utf8_convert'];
        $this->fullSnapshotOnRemove = $config['full_snapshot_on_remove'];
        $this->maskSecret = $config['mask_secret'];
        $this->batchSizeAuto = self::BATCH_SIZE_AUTO === $config['batch_size'];
        $this->batchSize = \is_int($config['batch_size']) ? $config['batch_size'] : self::AUTO_BATCH_SIZE;
        $this->skipDisabledEntities = $config['skip_disabled_entities'];
        $this->compression = $config['compression'];
        $this->directQueries = $config['direct_queries'];
        $this->directQueriesMaxRows = $config['direct_queries_max_rows'];
        $this->directQueriesUnsupported = $config['direct_queries_unsupported'];
        $this->storageMapper = $config['storage_mapper'];
        $this->ignoredColumnsResolver = $config['ignored_columns_resolver'];
        $this->rootResolver = $config['root_resolver'];
        $this->entityLabelResolver = $config['entity_label_resolver'];
        $this->readScope = $config['read_scope'];
        $this->integrity = $config['integrity'];
        $this->integritySigningKey = $config['integrity_signing_key'];
        $this->integrityVerifyKeys = array_values($config['integrity_verify_keys']);
        $this->timestampAuthorities = array_values($config['integrity_timestamp_authorities']);
        $this->timestampTrustedCertificates = array_values($config['integrity_timestamp_trusted_certificates']);
        $this->timestampUntrustedCertificates = array_values($config['integrity_timestamp_untrusted_certificates']);

        if (null !== $this->integritySigningKey || [] !== $this->integrityVerifyKeys) {
            // a malformed key fails when the provider is configured, not at the first checkpoint
            $this->checkpointSigner = new CheckpointSigner($this->integritySigningKey, $this->integrityVerifyKeys);
        }
    }

    public static function isViewerEnabledInConfig(mixed $config): bool
    {
        if (\is_array($config)) {
            if (!\array_key_exists('enabled', $config) || !\is_bool($config['enabled'])) {
                return false;
            }

            return $config['enabled'];
        }

        // "viewer" is disabled by default
        return \is_bool($config) && $config;
    }

    public static function getViewerPageSizeFromConfig(mixed $config): int
    {
        $pageSize = \is_array($config) ? $config['page_size'] ?? null : $config;

        return \is_int($pageSize) ? self::checkViewerPageSize($pageSize) : Reader::PAGE_SIZE;
    }

    /**
     * Set the value of entities.
     *
     * This method completely overrides entities configuration
     * including attribute configuration
     *
     * @param array<int|string, mixed> $entities
     */
    public function setEntities(array $entities): self
    {
        $this->entities = $entities;
        $this->initialized = false;
        $this->skippedEntities = null;
        $this->chainedAuditTables = null;
        $this->watchesDirectQueries = null;
        $this->pendingEnabled = [];

        return $this;
    }

    /**
     * enable audit Controller and its routing.
     *
     * @return $this
     */
    public function enableViewer(): self
    {
        $this->isViewerEnabled = true;

        return $this;
    }

    /**
     * disable audit Controller and its routing.
     *
     * @return $this
     */
    public function disableViewer(): self
    {
        $this->isViewerEnabled = false;

        return $this;
    }

    public function setViewerPageSize(int $pageSize): self
    {
        $this->viewerPageSize = self::checkViewerPageSize($pageSize);

        return $this;
    }

    public function getViewerPageSize(): int
    {
        return $this->viewerPageSize;
    }

    /**
     * Get enabled flag.
     */
    public function isViewerEnabled(): bool
    {
        return $this->isViewerEnabled;
    }

    public function isUtf8ConvertEnabled(): bool
    {
        return $this->utf8Convert;
    }

    /**
     * Whether to capture the full field snapshot of a removed entity.
     *
     * When enabled, the audit entry for a REMOVE operation stores the complete state of the
     * entity before deletion (all audited fields with old: <value>, new: null). This allows
     * reconstructing what was deleted from the audit log alone.
     *
     * Disabled by default because iterating all field mappings via reflection has a measurable
     * cost on entities with many fields. Enable only when audit trail completeness is required.
     */
    public function isFullSnapshotOnRemoveEnabled(): bool
    {
        return $this->fullSnapshotOnRemove;
    }

    /**
     * Secret of the #[Mask(strategy: MaskStrategy::KeyedHash)] fields (null when not set).
     *
     * Changing it changes the hashes of the values recorded from then on: the entries recorded before cannot be
     * matched with the new ones any more.
     */
    public function getMaskSecret(): ?string
    {
        return $this->maskSecret;
    }

    /**
     * Number of buffered audit entries that triggers writing them with multi-row INSERT statements.
     *
     * 0 writes each audit entry with its own INSERT, as soon as it is produced. A positive value buffers the audit
     * entries of the transaction being committed and writes them with multi-row INSERT statements right before the
     * COMMIT, or as soon as this many entries are buffered; a statement holds at most the per-platform limit of rows.
     * With "auto" (the default), this returns AUTO_BATCH_SIZE even when the provider writes the entries one by one
     * because something can read their id: isBatchSizeAuto() tells the two cases apart, and the provider decides at
     * each database transaction.
     */
    public function getBatchSize(): int
    {
        return $this->batchSize;
    }

    /**
     * Whether `batch_size` is "auto" (the default): the audit entries of a transaction are buffered by batches of
     * AUTO_BATCH_SIZE unless a LifecycleEvent listener runs after the auditor's subscriber, or a storage provider is
     * registered after this one, since they could read the id of a persisted entry; they are written one by one then.
     */
    public function isBatchSizeAuto(): bool
    {
        return $this->batchSizeAuto;
    }

    /**
     * Whether entities disabled by their configuration (e.g. #[Auditable(enabled: false)]) get no audit table.
     *
     * By default, such entities still get an audit table, since auditing can be enabled for them at runtime with
     * enableAuditFor(). With this option, audit:schema:update, doctrine:schema:update and Doctrine Migrations skip
     * them, and enableAuditFor() refuses to enable them.
     */
    public function isSkipDisabledEntitiesEnabled(): bool
    {
        return $this->skipDisabledEntities;
    }

    /**
     * Whether the given entity has no audit table: "skip_disabled_entities" is on and the entity is disabled by its
     * configuration. Runtime changes made with enableAuditFor() / disableAuditFor() do not change the answer.
     */
    public function isAuditTableSkipped(string $entity): bool
    {
        if (!$this->skipDisabledEntities) {
            return false;
        }

        return isset($this->getSkippedEntities()[$entity]);
    }

    /**
     * Whether the audit entries of an entity are chained (see docs/providers/doctrine/integrity.md): its
     * "integrity" option (#[Auditable(integrity: …)] or the entity configuration) when set, the "integrity" option of
     * the provider otherwise. Entities sharing an audit table must agree: getChainedAuditTables() refuses otherwise.
     *
     * @throws InvalidArgumentException when the option of the entity is neither a boolean nor null
     */
    public function isIntegrityEnabled(string $entity): bool
    {
        $options = $this->getEntities()[$entity] ?? null;
        $integrity = \is_array($options) ? ($options['integrity'] ?? null) : null;
        if (null !== $integrity && !\is_bool($integrity)) {
            throw new InvalidArgumentException(\sprintf('Entity "%s": "integrity" must be a boolean or null, %s given.', $entity, get_debug_type($integrity)));
        }

        return $integrity ?? $this->integrity;
    }

    /**
     * Whether an audit table (a name as computeAuditTablename() returns it) is chained.
     *
     * @throws InvalidArgumentException when entities sharing the table do not agree
     */
    public function isChainedAuditTable(string $auditTable): bool
    {
        return $this->getChainedAuditTables()[mb_strtolower($auditTable)] ?? false;
    }

    /**
     * Whether each audit table of the configured entities is chained, by lowercased table name.
     *
     * @return array<string, bool>
     *
     * @throws InvalidArgumentException when entities sharing an audit table (single table inheritance) do not agree
     */
    public function getChainedAuditTables(): array
    {
        if (null !== $this->chainedAuditTables) {
            return $this->chainedAuditTables;
        }

        $entities = $this->getEntities();
        $tables = [];
        $owners = [];
        foreach ($entities as $entity => $options) {
            $auditTable = \is_array($options) ? ($options['computed_audit_table_name'] ?? null) : null;
            if (!\is_string($auditTable) || '' === $auditTable) {
                continue;
            }

            $key = mb_strtolower($auditTable);
            $chained = $this->isIntegrityEnabled((string) $entity);
            if (isset($tables[$key]) && $tables[$key] !== $chained) {
                throw new InvalidArgumentException(\sprintf('"%s" and "%s" share the audit table "%s" but not the same "integrity" option: a table is chained for all its entities or for none.', $owners[$key], $entity, $auditTable));
            }

            $tables[$key] = $chained;
            $owners[$key] = (string) $entity;
        }

        // computed once the entities are known: before that, the table names are not
        if ($this->initialized) {
            $this->chainedAuditTables = $tables;
        }

        return $tables;
    }

    /**
     * Whether an audit table is chained, entity included, so that integrity can be checked anywhere.
     */
    public function hasIntegrity(): bool
    {
        return \in_array(true, $this->getChainedAuditTables(), true);
    }

    /**
     * Signs and verifies the checkpoints, null without signing nor verify key.
     */
    public function getCheckpointSigner(): ?CheckpointSigner
    {
        return $this->checkpointSigner;
    }

    /**
     * The authorities that timestamp the checkpoints (see docs/providers/doctrine/integrity.md).
     *
     * @return list<TimestampAuthorityInterface>
     */
    public function getTimestampAuthorities(): array
    {
        return $this->timestampAuthorities;
    }

    /**
     * Verifies the timestamps of the checkpoints against the trusted certificates; null without ext-openssl, unless
     * trusted certificates are configured: they are never skipped.
     *
     * @throws \LogicException when trusted certificates are configured without ext-openssl
     */
    public function getTimestampVerifier(): ?TimestampVerifier
    {
        return [] !== $this->timestampTrustedCertificates || \extension_loaded('openssl') ? new TimestampVerifier($this->timestampTrustedCertificates, $this->timestampUntrustedCertificates) : null;
    }

    /**
     * Name of the table that holds the head of the chain of each chained audit table.
     */
    public function getChainTableName(): string
    {
        return $this->tablePrefix.'audit_chain';
    }

    /**
     * Name of the table of the integrity checkpoints.
     */
    public function getCheckpointTableName(): string
    {
        return $this->tablePrefix.'audit_checkpoint';
    }

    /**
     * Name of the table of the verification records (see DH\Auditor\Integrity\VerificationRecord).
     */
    public function getVerificationTableName(): string
    {
        return $this->tablePrefix.'audit_verification';
    }

    /**
     * What is done with the UPDATE, DELETE and INSERT statements run on the tables of the audited entities outside of a
     * flush (DQL, query builder of DBAL, SQL run on the connection): left alone ("ignore", the default), reported by a
     * warning ("warn"), or audited ("audit").
     *
     * @return self::DIRECT_QUERIES_AUDIT|self::DIRECT_QUERIES_IGNORE|self::DIRECT_QUERIES_WARN
     */
    public function getDirectQueries(): string
    {
        return $this->directQueries;
    }

    /**
     * What is done with the direct queries on the table of an entity: its "direct_queries" option
     * (#[Auditable(directQueries: …)] or the entity configuration) when set, the "direct_queries" option of the
     * provider otherwise.
     *
     * @return self::DIRECT_QUERIES_AUDIT|self::DIRECT_QUERIES_IGNORE|self::DIRECT_QUERIES_WARN
     *
     * @throws InvalidArgumentException when the option of the entity is not one of the modes nor null
     */
    public function getDirectQueriesFor(string $entity): string
    {
        $options = $this->getEntities()[$entity] ?? null;
        $mode = \is_array($options) ? ($options['direct_queries'] ?? null) : null;

        return match ($mode) {
            null => $this->directQueries,
            self::DIRECT_QUERIES_IGNORE, self::DIRECT_QUERIES_WARN, self::DIRECT_QUERIES_AUDIT => $mode,
            default => throw new InvalidArgumentException(\sprintf('Entity "%s": "direct_queries" must be "ignore", "warn", "audit" or null, %s given.', $entity, get_debug_type($mode))),
        };
    }

    /**
     * Whether a direct query may be looked at: the "direct_queries" option of the provider or of an entity is not
     * "ignore". Read once per set of entities.
     */
    public function watchesDirectQueries(): bool
    {
        if (self::DIRECT_QUERIES_IGNORE !== $this->directQueries) {
            return true;
        }

        // loads the entities first: the attributes set them again, which forgets what was read of them
        $entities = array_keys($this->getEntities());

        return $this->watchesDirectQueries ??= array_any($entities, fn (int|string $entity): bool => self::DIRECT_QUERIES_IGNORE !== $this->getDirectQueriesFor((string) $entity));
    }

    /**
     * Rows an UPDATE, DELETE or INSERT statement may change when its changes are audited ("direct_queries": "audit"): a
     * statement that changes more cannot be audited (see getDirectQueriesUnsupported()).
     */
    public function getDirectQueriesMaxRows(): int
    {
        return $this->directQueriesMaxRows;
    }

    /**
     * What is done with an UPDATE, DELETE or INSERT statement that cannot be audited ("direct_queries": "audit"):
     * refused before it runs ("throw", the default), or run without audit and reported by a warning ("log").
     *
     * @return self::DIRECT_QUERIES_UNSUPPORTED_*
     */
    public function getDirectQueriesUnsupported(): string
    {
        return $this->directQueriesUnsupported;
    }

    /**
     * Whether the large JSON columns of audit tables (diffs, extra_data) are stored compressed.
     *
     * Only effective on MariaDB, where these columns are declared with the COMPRESSED attribute
     * (transparent column compression). Ignored on other platforms: PostgreSQL already compresses
     * large JSONB values (TOAST), MySQL and SQLite have no column-level compression.
     */
    public function isCompressionEnabled(): bool
    {
        return $this->compression;
    }

    /**
     * Get the value of tablePrefix.
     */
    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Get the value of tableSuffix.
     */
    public function getTableSuffix(): string
    {
        return $this->tableSuffix;
    }

    /**
     * Properties that are not audited, for every entity.
     *
     * @return array<string>
     */
    public function getIgnoredColumns(): array
    {
        return $this->ignoredColumns;
    }

    /**
     * Sets the callable that returns, for a given entity object, the properties that are not audited
     * (see IgnoredColumnsResolverInterface), or removes it with null.
     *
     * @param null|callable(object): array<string> $resolver
     */
    public function setIgnoredColumnsResolver(?callable $resolver): self
    {
        $this->ignoredColumnsResolver = $resolver;

        return $this;
    }

    public function getIgnoredColumnsResolver(): ?callable
    {
        return $this->ignoredColumnsResolver;
    }

    /**
     * Returns the properties of $entity that the "ignored_columns_resolver" ignores ([] without resolver).
     *
     * @return list<string>
     *
     * @throws \UnexpectedValueException when the resolver does not return a list of property names
     */
    public function resolveIgnoredColumns(object $entity): array
    {
        if (null === $this->ignoredColumnsResolver) {
            return [];
        }

        $resolved = ($this->ignoredColumnsResolver)($entity);
        if (!\is_array($resolved)) {
            throw new \UnexpectedValueException(\sprintf('The ignored columns resolver must return an array of property names, %s returned for "%s".', get_debug_type($resolved), $entity::class));
        }

        $columns = [];
        foreach ($resolved as $column) {
            if (!\is_string($column)) {
                throw new \UnexpectedValueException(\sprintf('The ignored columns resolver must return an array of property names, an array holding %s returned for "%s".', get_debug_type($column), $entity::class));
            }

            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * Audit root paths of an entity (#[AuditRoot] and the "roots" entity option), such as ["property", "visit.property"].
     *
     * @return list<string>
     */
    public function getRoots(string $entity): array
    {
        $roots = $this->getEntities()[$entity]['roots'] ?? [];

        return \is_array($roots) ? array_values(array_filter($roots, \is_string(...))) : [];
    }

    /**
     * Tells whether an entity declares audit roots, or whether any entity does when $entity is null. A root resolver
     * counts for every entity.
     */
    public function hasRoots(?string $entity = null): bool
    {
        if (null !== $this->rootResolver) {
            return true;
        }

        if (null !== $entity) {
            return [] !== $this->getRoots($entity);
        }

        return array_any(array_keys($this->getEntities()), fn (int|string $class): bool => [] !== $this->getRoots((string) $class));
    }

    /**
     * Name of the table that indexes audit entries under their roots.
     */
    public function getRootIndexTableName(): string
    {
        return $this->tablePrefix.'audit_root';
    }

    /**
     * Sets the callable that returns extra audit roots of an entity, as path or role => root entity (null roots are
     * skipped), or removes it with null.
     *
     * @param null|callable(object): mixed $resolver
     */
    public function setRootResolver(?callable $resolver): self
    {
        $this->rootResolver = $resolver;

        return $this;
    }

    public function getRootResolver(): ?callable
    {
        return $this->rootResolver;
    }

    /**
     * Returns the roots the "root_resolver" gives for $entity, as path or role => root entity.
     *
     * @return array<string, object>
     *
     * @throws \UnexpectedValueException when the resolver does not return an array of objects keyed by string
     */
    public function resolveRoots(object $entity): array
    {
        if (null === $this->rootResolver) {
            return [];
        }

        $resolved = ($this->rootResolver)($entity);
        if (!\is_array($resolved)) {
            throw new \UnexpectedValueException(\sprintf('The root resolver must return an array of root entities keyed by path, %s returned for "%s".', get_debug_type($resolved), $entity::class));
        }

        $roots = [];
        foreach ($resolved as $path => $root) {
            if (null === $root) {
                continue;
            }

            if (!\is_string($path) || '' === $path || !\is_object($root)) {
                throw new \UnexpectedValueException(\sprintf('The root resolver must return an array of root entities keyed by path, an entry %s => %s returned for "%s".', get_debug_type($path), get_debug_type($root), $entity::class));
            }

            $roots[$path] = $root;
        }

        return $roots;
    }

    /**
     * Sets the callable that builds the label of an entity written in the "source" and "target" blocks of the diffs
     * (see EntityLabelResolverInterface), or removes it with null.
     *
     * @param null|callable(object): ?string $resolver
     */
    public function setEntityLabelResolver(?callable $resolver): self
    {
        $this->entityLabelResolver = $resolver;

        return $this;
    }

    public function getEntityLabelResolver(): ?callable
    {
        return $this->entityLabelResolver;
    }

    /**
     * Sets the callable applied to every query the reader creates, to restrict what can be read (for instance the
     * entries of the current tenant), or removes it with null.
     *
     * @param null|callable(Query, string): void $scope receives the query and the FQCN of the entity it reads
     */
    public function setReadScope(?callable $scope): self
    {
        $this->readScope = $scope;

        return $this;
    }

    public function getReadScope(): ?callable
    {
        return $this->readScope;
    }

    /**
     * Get the value of entities.
     */
    public function getEntities(): array
    {
        if ($this->initialized && null !== $this->entities) {
            return $this->entities;
        }

        if ($this->provider instanceof DoctrineProvider) {
            $schemaManager = new SchemaManager($this->provider);

            /** @var array<AuditingService> $auditingServices */
            $auditingServices = $this->provider->getAuditingServices();
            foreach ($auditingServices as $auditingService) {
                $entityManager = $auditingService->getEntityManager();
                $platform = $entityManager->getConnection()->getDatabasePlatform();

                // do not load attributes if they're already loaded
                if (!isset($this->attributeLoaded[$auditingService->getName()]) || !$this->attributeLoaded[$auditingService->getName()]) {
                    // setEntities() starts over: keep the runtime changes not applied yet
                    $pendingEnabled = $this->pendingEnabled;
                    $this->provider->loadAttributes($entityManager, $this->entities ?? []);
                    $this->pendingEnabled = $pendingEnabled;
                    $this->attributeLoaded[$auditingService->getName()] = true;
                }

                \assert(null !== $this->entities);

                /**
                 * In multi-EM setups (e.g. Symfony with MappingDriverChain), each EM's
                 * metadata driver only handles its own namespace. Calling getClassMetadata()
                 * for an entity that belongs to a different EM's namespace causes Doctrine
                 * to throw a MappingException ("not found in the chain configured namespaces").
                 * isTransient() returns true (without throwing) for classes not handled by
                 * the current EM's driver, so we use it as a lightweight guard.
                 * Unlike getAllMetadata()-based filtering, isTransient() works via reflection
                 * for AttributeDriver and via namespace prefix for MappingDriverChain, so it
                 * correctly handles entities that are not in the EM's scan paths but are still
                 * manageable (e.g. entities in custom fixture directories).
                 *
                 * @see https://github.com/DamienHarper/auditor/issues/281
                 */
                $metadataDriver = $entityManager->getConfiguration()->getMetadataDriverImpl();

                foreach (array_keys($this->entities) as $entity) {
                    $realClass = DoctrineHelper::getRealClassName($entity);

                    // Skip entities not mapped in this entity manager.
                    if ($metadataDriver instanceof MappingDriver && $metadataDriver->isTransient($realClass)) {
                        continue;
                    }

                    $meta = $entityManager->getClassMetadata($realClass);
                    $entityTableName = $meta->getTableName();
                    $namespaceName = $meta->getSchemaName() ?? '';

                    $computedTableName = $schemaManager->resolveTableName($entityTableName, $namespaceName);
                    $this->entities[$entity]['table_schema'] = $namespaceName;
                    $this->entities[$entity]['table_name'] = $entityTableName;
                    // $this->entities[$entity]['computed_table_name'] = $entityTableName;
                    $this->entities[$entity]['computed_table_name'] = $computedTableName;
                    $this->entities[$entity]['audit_table_schema'] = $namespaceName;
                    $this->entities[$entity]['audit_table_name'] = $schemaManager->computeAuditTablename($entityTableName, $this);
                    // $this->entities[$entity]['computed_audit_table_name'] = $schemaManager->computeAuditTablename($this->entities[$entity], $this, $platform);
                    $this->entities[$entity]['computed_audit_table_name'] = $schemaManager->computeAuditTablename(
                        $computedTableName,
                        $this
                    );
                }
            }

            // without auditing service, the attributes are not loaded yet: the runtime changes wait for them
            if ([] !== $auditingServices) {
                $this->initialized = true;
                $this->applyPendingChanges();

                return $this->entities ?? [];
            }
        }

        // the attributes are not loaded yet: the runtime changes are shown on the configured entities
        $entities = $this->entities ?? [];
        foreach ($this->pendingEnabled as $entity => $enabled) {
            if (\is_array($entities[$entity] ?? null)) {
                $entities[$entity]['enabled'] = $enabled;
            }
        }

        return $entities;
    }

    /**
     * Enables auditing for a specific entity.
     *
     * @param string $entity Entity class name
     *
     * @return $this
     */
    public function enableAuditFor(string $entity): self
    {
        if ($this->isAuditTableSkipped($entity)) {
            throw new \LogicException(\sprintf('Auditing cannot be enabled for "%s": it is disabled by its configuration and has no audit table since the "skip_disabled_entities" option is on.', $entity));
        }

        if (!$this->initialized) {
            // the attributes may declare the entity, or disable it: the change is applied once they are loaded
            $this->pendingEnabled[$entity] = true;
        } elseif (isset($this->getEntities()[$entity])) {
            $this->entities[$entity]['enabled'] = true;
        }

        return $this;
    }

    /**
     * Disables auditing for a specific entity.
     *
     * @param string $entity Entity class name
     *
     * @return $this
     */
    public function disableAuditFor(string $entity): self
    {
        if (!$this->initialized) {
            // the attributes may declare the entity: the change is applied once they are loaded
            $this->pendingEnabled[$entity] = false;
        } elseif (isset($this->getEntities()[$entity])) {
            if ($this->skipDisabledEntities) {
                // snapshot the configured state before changing it
                $this->getSkippedEntities();
            }

            $this->entities[$entity]['enabled'] = false;
        }

        return $this;
    }

    public function setStorageMapper(callable $mapper): self
    {
        $this->storageMapper = $mapper;

        return $this;
    }

    /**
     * @return null|callable|string
     */
    public function getStorageMapper(): mixed
    {
        return $this->storageMapper;
    }

    public function getProvider(): ?DoctrineProvider
    {
        return $this->provider;
    }

    public function setProvider(DoctrineProvider $provider): void
    {
        $this->provider = $provider;
        $this->initialized = false;
        $this->chainedAuditTables = null;
    }

    /**
     * @return array<string, true>
     */
    private function getSkippedEntities(): array
    {
        // loads the attributes when it can: the snapshot is then taken, before the runtime changes are applied (a
        // snapshot taken before is dropped when the attributes are loaded, by setEntities())
        $this->getEntities();

        return $this->skippedEntities ??= $this->computeSkippedEntities();
    }

    /**
     * Entities disabled by the configuration: the runtime changes made before the attributes are loaded are not
     * applied to $this->entities yet.
     *
     * @return array<string, true>
     */
    private function computeSkippedEntities(): array
    {
        $skipped = [];
        foreach ($this->entities ?? [] as $entity => $options) {
            if (\is_array($options) && \array_key_exists('enabled', $options) && false === $options['enabled']) {
                $skipped[(string) $entity] = true;
            }
        }

        return $skipped;
    }

    /**
     * Applies the runtime changes made before the attributes were loaded, once the snapshot of the skipped entities
     * is taken on the whole configuration.
     */
    private function applyPendingChanges(): void
    {
        $this->skippedEntities ??= $this->computeSkippedEntities();

        $pending = $this->pendingEnabled;
        $this->pendingEnabled = [];
        foreach ($pending as $entity => $enabled) {
            if (!isset($this->entities[$entity])) {
                continue;
            }

            if ($enabled && $this->skipDisabledEntities && isset($this->skippedEntities[$entity])) {
                // known only now that the attributes are loaded: enableAuditFor() would have thrown
                $this->provider?->getLogger()->warning('Auditing cannot be enabled for "{entity}": it is disabled by its configuration and has no audit table since the "skip_disabled_entities" option is on.', ['entity' => $entity]);

                continue;
            }

            $this->entities[$entity]['enabled'] = $enabled;
        }
    }

    private function configureOptions(OptionsResolver $resolver): void
    {
        // https://symfony.com/doc/current/components/options_resolver.html
        $resolver
            ->setDefaults([
                'table_prefix' => '',
                'table_suffix' => '_audit',
                'ignored_columns' => [],
                'entities' => [],
                'storage_services' => [],
                'auditing_services' => [],
                'viewer' => true,
                'storage_mapper' => null,
                'utf8_convert' => false,
                'full_snapshot_on_remove' => false,
                'mask_secret' => null,
                'integrity' => false,
                'integrity_signing_key' => null,
                'integrity_verify_keys' => [],
                'integrity_timestamp_authorities' => [],
                'integrity_timestamp_trusted_certificates' => [],
                'integrity_timestamp_untrusted_certificates' => [],
                'batch_size' => self::BATCH_SIZE_AUTO,
                'skip_disabled_entities' => false,
                'compression' => false,
                'direct_queries' => self::DIRECT_QUERIES_IGNORE,
                'direct_queries_max_rows' => 1_000,
                'direct_queries_unsupported' => self::DIRECT_QUERIES_UNSUPPORTED_THROW,
                'ignored_columns_resolver' => null,
                'root_resolver' => null,
                'entity_label_resolver' => null,
                'read_scope' => null,
            ])
            ->setAllowedTypes('table_prefix', 'string')
            ->setAllowedTypes('table_suffix', 'string')
            ->setAllowedTypes('ignored_columns', 'array')
            ->setAllowedTypes('entities', 'array')
            ->setAllowedTypes('storage_services', 'array')
            ->setAllowedTypes('auditing_services', 'array')
            ->setAllowedTypes('viewer', ['bool', 'array'])
            ->setAllowedTypes('storage_mapper', ['null', 'string', 'callable'])
            ->setAllowedTypes('utf8_convert', 'bool')
            ->setAllowedTypes('full_snapshot_on_remove', 'bool')
            ->setAllowedTypes('mask_secret', ['null', 'string'])
            ->setAllowedTypes('integrity', 'bool')
            ->setAllowedTypes('integrity_signing_key', ['null', 'string'])
            ->setAllowedTypes('integrity_verify_keys', 'string[]')
            ->setAllowedTypes('integrity_timestamp_authorities', TimestampAuthorityInterface::class.'[]')
            ->setAllowedTypes('integrity_timestamp_trusted_certificates', 'string[]')
            ->setAllowedTypes('integrity_timestamp_untrusted_certificates', 'string[]')
            ->setAllowedValues('mask_secret', static fn (?string $value): bool => null === $value || mb_strlen($value, '8bit') >= self::MASK_SECRET_MIN_LENGTH)
            ->setAllowedTypes('batch_size', ['int', 'string'])
            ->setAllowedValues('batch_size', static fn (int|string $value): bool => \is_int($value) ? $value >= 0 : self::BATCH_SIZE_AUTO === $value)
            ->setAllowedTypes('skip_disabled_entities', 'bool')
            ->setAllowedTypes('compression', 'bool')
            ->setAllowedValues('direct_queries', [self::DIRECT_QUERIES_IGNORE, self::DIRECT_QUERIES_WARN, self::DIRECT_QUERIES_AUDIT])
            ->setAllowedTypes('direct_queries_max_rows', 'int')
            ->setAllowedValues('direct_queries_max_rows', static fn (int $value): bool => $value >= 1)
            ->setAllowedValues('direct_queries_unsupported', [self::DIRECT_QUERIES_UNSUPPORTED_THROW, self::DIRECT_QUERIES_UNSUPPORTED_LOG])
            ->setAllowedTypes('ignored_columns_resolver', ['null', 'callable'])
            ->setAllowedTypes('root_resolver', ['null', 'callable'])
            ->setAllowedTypes('entity_label_resolver', ['null', 'callable'])
            ->setAllowedTypes('read_scope', ['null', 'callable'])
            // descriptions of the generated options table of docs/providers/doctrine/configuration.md
            ->setInfo('table_prefix', 'Prefix of the audit table names')
            ->setInfo('table_suffix', 'Suffix of the audit table names')
            ->setInfo('ignored_columns', 'Properties ignored in every entity (see [Ignored Properties](#-ignored-properties))')
            ->setInfo('entities', 'Audited entities and their options, keyed by FQCN (see [Entity Configuration](#-entity-configuration))')
            ->setInfo('storage_services', 'Services (entity managers) where audit entries can be written')
            ->setInfo('auditing_services', 'Services (entity managers) whose changes are audited')
            ->setInfo('viewer', 'Enables the audit viewer of an integration, or configures it (see [Viewer Configuration](#-viewer-configuration))')
            ->setInfo('storage_mapper', 'Callable, or class name of an invokable class without constructor arguments, choosing the storage service of an entity; required with several storage services (see [Storage Mapper](#-storage-mapper))')
            ->setInfo('utf8_convert', 'Converts string values to UTF-8 before storing them (see [UTF-8 Conversion](#-utf-8-conversion))')
            ->setInfo('full_snapshot_on_remove', 'Records every audited field of a removed entity (see [Full Snapshot on Remove](#-full-snapshot-on-remove))')
            ->setInfo('mask_secret', 'Secret of the `#[Mask(strategy: MaskStrategy::KeyedHash)]` fields, at least 32 bytes (see [Masked Values](#-masked-values))')
            ->setInfo('integrity', 'Chains the audit entries of every entity, unless its own `integrity` option says otherwise, so that a modified, deleted or inserted entry is detected (see [Integrity](integrity.md))')
            ->setInfo('integrity_signing_key', 'Base64 encoded Ed25519 secret key signing the integrity checkpoints (see [Integrity](integrity.md#-signed-checkpoints))')
            ->setInfo('integrity_verify_keys', 'Base64 encoded Ed25519 public keys accepted when verifying the checkpoints, besides the one of the signing key (see [Integrity](integrity.md#-signed-checkpoints))')
            ->setInfo('integrity_timestamp_authorities', 'Authorities (`TimestampAuthorityInterface`, such as `Rfc3161TimestampAuthority`) that timestamp each checkpoint with `audit:checkpoint` (see [Integrity](integrity.md#-timestamps))')
            ->setInfo('integrity_timestamp_trusted_certificates', 'PEM files of the root certificates of the timestamp authorities, to verify the timestamps (see [Integrity](integrity.md#-timestamps))')
            ->setInfo('integrity_timestamp_untrusted_certificates', 'PEM files of intermediate certificates the timestamps do not include (see [Integrity](integrity.md#-timestamps))')
            ->setInfo('batch_size', "Rows buffered in a transaction before they are written with multi-row `INSERT` statements (0 or more), 0 for one `INSERT` per entry, `'auto'` for 500 unless something can read the `id` of an entry (see [Batch INSERT](#-batch-insert))")
            ->setInfo('skip_disabled_entities', 'No audit table for the entities disabled by their configuration (see [Skipping Disabled Entities](#-skipping-disabled-entities))')
            ->setInfo('direct_queries', "What is done with the `UPDATE`, `DELETE` and `INSERT` statements run outside of a flush on the tables of the audited entities: `'ignore'`, `'warn'` (a warning is logged) or `'audit'` (their changes are audited) (see [Direct Queries](direct-queries.md))")
            ->setInfo('direct_queries_max_rows', "Rows a direct `UPDATE`, `DELETE` or `INSERT` statement may change with `direct_queries: 'audit'` (1 or more) (see [Direct Queries](direct-queries.md#-limits-of-the-audit))")
            ->setInfo('direct_queries_unsupported', "What is done with a direct statement that cannot be audited, with `direct_queries: 'audit'`: `'throw'` (refused before it runs) or `'log'` (run without audit, a warning is logged when it changed rows) (see [Direct Queries](direct-queries.md#-statements-that-cannot-be-audited))")
            ->setInfo('compression', 'Stores the `diffs` and `extra_data` columns compressed, MariaDB only (see [Compression](#-compression))')
            ->setInfo('ignored_columns_resolver', 'Callable returning the properties to ignore for an entity object (see [Ignoring Properties per Object](#ignoring-properties-per-object))')
            ->setInfo('root_resolver', 'Callable returning extra audit roots of an entity object (see [Histories](../../querying/history.md#-declaring-roots))')
            ->setInfo('entity_label_resolver', 'Callable building the label of an entity written in the diffs (see [Entity labels](../../querying/history.md#-entity-labels))')
            ->setInfo('read_scope', 'Callable applied to every query the reader creates, to restrict what can be read (see [Read scope](../../querying/history.md#-read-scope))')
        ;
    }

    /**
     * A page size below 1 is deprecated: 0 (which made Reader::paginate() divide by zero) falls back to the default,
     * a negative page size counts as its absolute value.
     */
    private static function checkViewerPageSize(int $pageSize): int
    {
        if ($pageSize >= 1) {
            return $pageSize;
        }

        $fixed = 0 === $pageSize || PHP_INT_MIN === $pageSize ? Reader::PAGE_SIZE : -$pageSize;
        @trigger_error(\sprintf('Since damienharper/auditor-doctrine-provider 2.1: a viewer page size below 1 is deprecated and will throw an exception in 3.0, %d given (%d used).', $pageSize, $fixed), E_USER_DEPRECATED);

        return $fixed;
    }
}
