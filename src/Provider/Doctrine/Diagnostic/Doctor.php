<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Diagnostic;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Auditor;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Provider\Doctrine\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Doctrine\Auditing\Attribute\ObsoleteAttributeFinder;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\Auditing\Event\DoctrineSubscriber;
use DH\Auditor\Provider\Doctrine\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Diagnostic\DoctorTest;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Entity;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Looks for what prevents changes from being audited, without writing anything to the database.
 *
 * @internal
 *
 * @see DoctorTest
 */
final class Doctor
{
    /**
     * Entities named in one finding.
     */
    private const int MAX_NAMES = 10;

    /**
     * Mapped classes of the auditing entity managers, by class name.
     *
     * @var null|array<string, ClassMetadata<object>>
     */
    private ?array $mappedClasses = null;

    private bool $areEntitiesLoaded = false;

    public function __construct(private readonly Auditor $auditor) {}

    /**
     * @return list<Check>
     */
    public function examine(): array
    {
        if (!$this->auditor->hasProvider(DoctrineProvider::class)) {
            return [
                $this->checkAuditor(null),
                new Check('Doctrine provider', [new Finding(
                    Severity::Error,
                    'The Doctrine provider is not registered: no entity is audited.',
                    'Symfony: configure "dh_auditor.providers.doctrine" for this environment. Standalone: call Auditor::registerProvider().',
                )]),
            ];
        }

        $provider = $this->provider();
        $checks = [$this->checkAuditor($provider), $this->checkServices($provider)];
        foreach ($this->entityManagers($provider) as $name => $entityManager) {
            $checks[] = $this->checkEntityManager($provider, $name, $entityManager);
        }

        if ([] === $provider->getAuditingServices() || [] === $provider->getStorageServices()) {
            return $checks;
        }

        try {
            $configuration = $this->configuration($provider);
            // an unknown "direct_queries" mode only shows at the first statement run outside of a flush
            \array_map($configuration->getDirectQueriesFor(...), array_keys($configuration->getEntities()));
            $this->mappedClasses();
        } catch (\Throwable $throwable) {
            // every flush fails the same way (every direct query for a "direct_queries" mode)
            $checks[] = new Check('Audited entities', [new Finding(
                Severity::Error,
                \sprintf('The audited entities cannot be loaded: %s', $throwable->getMessage()),
                'Check the class names of the "entities" option (each must exist and be mapped), the auditing attributes and the database connection.',
            )]);

            return $checks;
        }

        $this->areEntitiesLoaded = true;
        $checks[] = $this->checkEntities($provider);
        $checks[] = $this->checkAttributes($provider);
        $checks[] = $this->checkFields($provider);
        $checks[] = $this->checkTables($provider);

        return $checks;
    }

    /**
     * Whether examine() could load the audited entities: resolveEntity() and report() need them.
     */
    public function areEntitiesLoaded(): bool
    {
        return $this->areEntitiesLoaded;
    }

    /**
     * The mapped or configured classes $name stands for: the class of that name, or the ones with that short name.
     *
     * @return list<string>
     */
    public function resolveEntity(string $name): array
    {
        $name = mb_ltrim($name, '\\');
        $classes = array_unique([...array_keys($this->mappedClasses()), ...\array_map(\strval(...), array_keys($this->configuration($this->provider())->getEntities()))]);
        if (\in_array($name, $classes, true)) {
            return [$name];
        }

        return array_values(array_filter($classes, static fn (string $class): bool => 0 === strcasecmp($class, $name) || str_ends_with(mb_strtolower($class), '\\'.mb_strtolower($name))));
    }

    /**
     * @param string $entity a class returned by resolveEntity()
     */
    public function report(string $entity): EntityReport
    {
        $provider = $this->provider();
        $reason = $provider->getNotAuditedReason($entity);
        $auditTable = $provider->hasAuditTable($entity) ? ($this->configuration($provider)->getEntities()[$entity]['computed_audit_table_name'] ?? null) : null;

        $lastEntry = null;
        if (null !== $auditTable) {
            try {
                $connection = $provider->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
                $lastEntry = $connection->createQueryBuilder()->select('created_at')->from($auditTable)->orderBy('id', 'DESC')->setMaxResults(1)->fetchOne();
            } catch (\Exception) {
                // no storage mapper, or no table: reported by examine()
            }
        }

        $fields = [];
        if (isset($this->mappedClasses()[$entity])) {
            $metadata = $this->mappedClasses()[$entity];
            foreach ([...array_keys($metadata->fieldMappings), ...array_keys($metadata->associationMappings)] as $field) {
                $fieldReason = $provider->getNotAuditedReason($entity, $field);
                // the changes of a collection are "associate" and "dissociate" entries, "audited_columns" does not apply
                $fields[$field] = NotAuditedReason::FieldNotListed === $fieldReason && $metadata->hasAssociation($field) && $metadata->isCollectionValuedAssociation($field) ? null : $fieldReason;
            }
        }

        return new EntityReport($entity, $reason, $auditTable, \is_scalar($lastEntry) && false !== $lastEntry ? (string) $lastEntry : null, $fields);
    }

    private function checkAuditor(?DoctrineProvider $provider): Check
    {
        $findings = [];
        if (!$this->auditor->getConfiguration()->enabled) {
            $findings[] = new Finding(Severity::Error, 'Auditing is disabled: nothing is audited.', 'Set the "enabled" option of auditor to true for this environment ("dh_auditor.enabled" in Symfony).');
        }

        if ($provider instanceof DoctrineProvider && !$this->auditor->isAuditingEnabled($provider)) {
            $findings[] = new Finding(Severity::Error, 'Auditing is disabled for the Doctrine provider: nothing is audited.', 'Remove the call to Auditor::disableAuditing(), or call Auditor::enableAuditing().');
        }

        if ($provider instanceof DoctrineProvider && !$this->auditor->isStorageEnabled($provider)) {
            $findings[] = new Finding(Severity::Warning, 'Storage is disabled for the Doctrine provider: the audit tables get no entry.', 'Expected only when another provider stores the entries. Otherwise, remove the call to Auditor::disableStorage().');
        }

        $isSubscribed = array_any(
            $this->auditor->getEventDispatcher()->getListeners(LifecycleEvent::class),
            static fn (mixed $listener): bool => $listener instanceof AuditEventSubscriber || (\is_array($listener) && ($listener[0] ?? null) instanceof AuditEventSubscriber),
        );
        if (!$isSubscribed) {
            $findings[] = new Finding(Severity::Error, 'No AuditEventSubscriber listens to LifecycleEvent on the event dispatcher of the auditor: the entries are dispatched and never stored.', 'Give the Auditor the dispatcher the subscriber is attached to, or let it attach the subscriber (third argument of its constructor).');
        }

        return new Check('Auditor', $findings);
    }

    private function checkServices(DoctrineProvider $provider): Check
    {
        $findings = [];
        if ([] === $provider->getAuditingServices()) {
            $findings[] = new Finding(Severity::Error, 'No auditing service is registered: no entity manager is audited.', 'Symfony: name an entity manager in "auditing_services". Standalone: call DoctrineProvider::registerAuditingService().');
        }

        if ([] === $provider->getStorageServices()) {
            $findings[] = new Finding(Severity::Error, 'No storage service is registered: the entries cannot be stored.', 'Symfony: name an entity manager in "storage_services". Standalone: call DoctrineProvider::registerStorageService().');
        }

        if ($provider->isStorageMapperRequired() && null === $this->configuration($provider)->getStorageMapper()) {
            $findings[] = new Finding(Severity::Error, 'Several storage services are registered without a storage mapper: the entries cannot be stored.', 'Set the "storage_mapper" option.');
        }

        return new Check('Auditing and storage services', $findings);
    }

    private function checkEntityManager(DoctrineProvider $provider, string $name, EntityManagerInterface $entityManager): Check
    {
        $findings = [];
        $subscriber = $provider->getDoctrineSubscriber();
        if (!$subscriber->getWrappedDriver($entityManager->getConnection()->getDriver()) instanceof AuditorDriver) {
            $findings[] = new Finding(Severity::Error, 'The DBAL connection has no AuditorMiddleware: its changes are detected and never written.', 'Add the middleware to the DBAL configuration before the connection is created. The Symfony bundle does it for the DoctrineBundle connections of "auditing_services".');
        }

        $duplicates = 0;
        $detected = true;
        foreach ([Events::onFlush, Events::postFlush] as $event) {
            $subscribers = $this->subscribersOf($entityManager, $event);
            $duplicates = max($duplicates, \count($subscribers) - (int) \in_array($subscriber, $subscribers, true));
            if (!\in_array($subscriber, $subscribers, true)) {
                $detected = false;
                $findings[] = new Finding(Severity::Error, \sprintf('The auditor does not listen to the "%s" event of the entity manager: its changes are not detected.', $event), 'Register the entity manager with DoctrineProvider::registerAuditingService() (after disableListenerAttachment(), attach the listeners yourself), and check that nothing replaces its event manager.');
            }
        }

        // listeners declared by hand before 2.4; without the other events nothing is audited, which is told above
        if ($detected && !\in_array($subscriber, $this->subscribersOf($entityManager, Events::preFlush), true)) {
            $findings[] = new Finding(Severity::Warning, 'The auditor does not listen to the "preFlush" event of the entity manager: a flush that fails before its transaction begins leaves its audit entries to the next commit.', 'Declare DoctrineProvider::getDoctrineSubscriber() on "preFlush" too, along with "onFlush" and "postFlush".');
        }

        if (0 < $duplicates) {
            $findings[] = new Finding(Severity::Warning, 'Another DoctrineSubscriber listens to the entity manager: changes may be audited twice, or by another configuration.', 'Remove the service or the listener that declares it by hand: the provider and the Symfony bundle register their own.');
        }

        return new Check(\sprintf('Entity manager "%s"', $name), $findings);
    }

    /**
     * @return array<object>
     */
    private function subscribersOf(EntityManagerInterface $entityManager, string $event): array
    {
        $eventManager = $entityManager->getEventManager();

        // the event manager of doctrine-bridge fails on an event without listener
        return array_filter($eventManager->hasListeners($event) ? $eventManager->getListeners($event) : [], static fn (object $listener): bool => $listener instanceof DoctrineSubscriber);
    }

    private function checkEntities(DoctrineProvider $provider): Check
    {
        $entities = $this->configuration($provider)->getEntities();
        if ([] === $entities) {
            return new Check('Audited entities', [new Finding(Severity::Error, 'No entity is audited.', 'Add #[Auditable] to the entities, or list them in the "entities" option.')]);
        }

        $findings = [];
        $audited = [];
        foreach ($entities as $entity => $options) {
            $entity = (string) $entity;
            if (!isset($options['computed_audit_table_name'])) {
                $findings[] = new Finding(Severity::Error, \sprintf('"%s" is configured but no auditing entity manager maps it: its changes are not audited.', $entity), 'Fix the class name, or add its entity manager to the auditing services.', $entity);
            } elseif ($options['enabled'] ?? true) {
                $audited[$entity] = true;
            } else {
                $findings[] = new Finding(Severity::Info, \sprintf('"%s" is configured but disabled.', $entity), null, $entity);
            }
        }

        $others = [];
        foreach ($this->mappedClasses() as $class => $metadata) {
            if (isset($entities[$class]) || $metadata->isMappedSuperclass || $metadata->isEmbeddedClass || $metadata->getReflectionClass()->isAbstract()) {
                continue;
            }

            $parent = array_find($metadata->parentClasses, static fn (string $parent): bool => isset($audited[$parent]));
            if (null !== $parent) {
                $findings[] = new Finding(Severity::Warning, \sprintf('"%s" is not audited although its parent "%s" is.', $class, $parent), 'Neither #[Auditable] nor the "entities" option applies to subclasses: declare each class.', $class);
            } else {
                $others[] = $class;
            }
        }

        if ([] !== $others) {
            $findings[] = new Finding(Severity::Info, \sprintf('%d mapped %s not audited: %s.', \count($others), 1 === \count($others) ? 'entity is' : 'entities are', $this->names($others)));
        }

        return new Check(\sprintf('Audited entities (%d)', \count($audited)), $findings);
    }

    /**
     * The auditing attributes are read once, then kept in the metadata cache of the entity manager.
     */
    private function checkAttributes(DoctrineProvider $provider): Check
    {
        $findings = [];
        $entities = $this->configuration($provider)->getEntities();
        foreach ($this->entityManagers($provider) as $name => $entityManager) {
            $cache = $entityManager->getConfiguration()->getMetadataCache();
            $cached = $cache instanceof CacheItemPoolInterface ? $cache->getItem(DoctrineProvider::ATTRIBUTES_CACHE_KEY)->get() : null;
            if (!\is_array($cached)) {
                continue;
            }

            try {
                $current = new AttributeLoader($entityManager)->load();
            } catch (\Throwable $throwable) {
                $findings[] = new Finding(Severity::Error, \sprintf('The auditing attributes cannot be read: %s', $throwable->getMessage()), 'The cached ones are still used: fix the attribute before clearing the cache.');

                continue;
            }

            $stale = array_keys(array_filter($current + $cached, static fn (string $class): bool => ($current[$class] ?? null) !== ($cached[$class] ?? null), ARRAY_FILTER_USE_KEY));
            if ([] !== $stale) {
                $findings[] = new Finding(Severity::Error, \sprintf('The auditing attributes changed since the metadata cache of the entity manager "%s" was filled, and the former ones apply: %s.', $name, $this->names($stale)), 'Clear the metadata cache ("cache:clear" in Symfony, for this environment).', 1 === \count($stale) ? $stale[0] : null);
            }
        }

        foreach ($this->mappedClasses() as $class => $metadata) {
            $reflection = $metadata->getReflectionClass();
            if (isset($entities[$class]) || [] === $reflection->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                continue;
            }

            if ($metadata->isMappedSuperclass) {
                $children = array_filter($this->mappedClasses(), static fn (ClassMetadata $child): bool => !$child->isMappedSuperclass && is_subclass_of($child->getName(), $class) && !isset($entities[$child->getName()]));
                if ([] !== $children) {
                    $findings[] = new Finding(Severity::Warning, \sprintf('The #[Auditable] attribute of the mapped superclass "%s" is not inherited, and these entities are not audited: %s.', $class, $this->names(array_keys($children))), 'Add #[Auditable] to each entity.', $class);
                }
            } elseif (!$metadata->isEmbeddedClass && [] === $reflection->getAttributes(Entity::class)) {
                $findings[] = new Finding(Severity::Error, \sprintf('The #[Auditable] attribute of "%s" is not read: the class is not mapped with the #[ORM\Entity] attribute.', $class), 'List the class in the "entities" option.', $class);
            }
        }

        foreach (new ObsoleteAttributeFinder($provider)->find() as $entity => $attributes) {
            $findings[] = new Finding(
                Severity::Error,
                \sprintf('"%s" still has attributes of a previous version, which PHP ignores: %s.', $entity, implode(', ', $attributes)),
                'Import DH\Auditor\Attribute\Auditable, Ignore and Security instead: until then the entity is not audited, its ignored fields are, or everybody can read its entries.',
                $entity,
            );
        }

        return new Check('Auditing attributes', $findings);
    }

    private function checkFields(DoctrineProvider $provider): Check
    {
        $findings = [];
        $configuration = $this->configuration($provider);
        foreach ($configuration->getEntities() as $entity => $options) {
            $entity = (string) $entity;
            if (!isset($this->mappedClasses()[$entity]) || !($options['enabled'] ?? true)) {
                continue;
            }

            $metadata = $this->mappedClasses()[$entity];
            $auditedColumns = $options['audited_columns'] ?? null;
            if (\is_array($auditedColumns)) {
                $unknown = array_filter($auditedColumns, static fn (string $field): bool => !$metadata->hasField($field) && !$metadata->hasAssociation($field));
                if ([] !== $unknown) {
                    $findings[] = new Finding(Severity::Warning, \sprintf('The "audited_columns" of "%s" name unknown properties: %s.', $entity, $this->names($unknown)), 'Use the names of the PHP properties, not the names of the columns.', $entity);
                }
            }

            $ignored = $options['ignored_columns'] ?? [];
            $ignored = [...$configuration->getIgnoredColumns(), ...(\is_array($ignored) ? $ignored : [])];
            $fields = array_filter(
                [...array_keys($metadata->fieldMappings), ...array_keys($metadata->associationMappings)],
                static fn (string $field): bool => !$metadata->isIdentifier($field)
                    && !($metadata->hasAssociation($field) && $metadata->isAssociationInverseSide($field)),
            );
            $audited = array_filter($fields, static fn (string $field): bool => !\in_array($field, $ignored, true) && (!\is_array($auditedColumns) || \in_array($field, $auditedColumns, true)));
            if ([] !== $fields && [] === $audited) {
                $findings[] = new Finding(Severity::Warning, \sprintf('No field of "%s" is audited: its updates write no entry.', $entity), 'Review "ignored_columns", "audited_columns" and the #[Ignore] attributes.', $entity);
            }
        }

        return new Check('Audited fields', $findings);
    }

    private function checkTables(DoctrineProvider $provider): Check
    {
        $schemaManager = new SchemaManager($provider);
        $configuration = $this->configuration($provider);

        try {
            /** @var array<int, Schema> $schemas */
            $schemas = [];
            $missing = [];
            $legacy = [];
            foreach ($configuration->getEntities() as $entity => $options) {
                $entity = (string) $entity;
                if (!isset($options['computed_audit_table_name']) || !$provider->hasAuditTable($entity)) {
                    continue;
                }

                $connection = $provider->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
                $schema = $schemas[spl_object_id($connection)] ??= $connection->createSchemaManager()->introspectSchema();
                $tables = [
                    (string) $schemaManager->resolveAuditTableName($entity, $configuration),
                    ...($configuration->hasRoots($entity) ? [$configuration->getRootIndexTableName()] : []),
                    ...($configuration->isIntegrityEnabled($entity) ? [$configuration->getChainTableName(), $configuration->getCheckpointTableName()] : []),
                ];
                foreach ($tables as $index => $table) {
                    if (!$schema->hasTable($table)) {
                        // nothing is written to the table of a disabled entity: it is only one of the pending statements
                        $missing += ($options['enabled'] ?? true) ? [$table => true] : [];
                    } elseif (0 === $index && $schemaManager->isLegacyAuditTable($schema->getTable($table))) {
                        $legacy[$table] = true;
                    }
                }
            }

            if ([] !== $legacy) {
                // audit:schema:update refuses to run until they are migrated: its statements are not computed
                return new Check('Audit tables', [
                    new Finding(Severity::Error, \sprintf('%d audit table(s) are still on the legacy v1 schema: %s.', \count($legacy), $this->names(array_keys($legacy))), 'Run audit:schema:migrate --force --convert-all.'),
                    ...$this->missingTables($missing),
                ]);
            }

            if ([] !== $missing) {
                return new Check('Audit tables', $this->missingTables($missing));
            }

            $statements = array_sum(\array_map(\count(...), $schemaManager->getUpdateAuditSchemaSql()));
        } catch (\Throwable $throwable) {
            return new Check('Audit tables', [new Finding(Severity::Error, \sprintf('The audit tables cannot be checked: %s', $throwable->getMessage()), 'Check the connection of the storage services and the "storage_mapper".')]);
        }

        return new Check('Audit tables', 0 === $statements ? [] : [
            new Finding(Severity::Warning, \sprintf('The audit tables are not up to date: %d SQL statement(s) pending.', $statements), 'Run audit:schema:update --dump-sql to see them, then --force, or generate a Doctrine migration.'),
        ]);
    }

    /**
     * @param array<string, true> $missing
     *
     * @return list<Finding>
     */
    private function missingTables(array $missing): array
    {
        return [] === $missing ? [] : [
            new Finding(Severity::Error, \sprintf('%d audit table(s) are missing, the flushes that write to them fail: %s.', \count($missing), $this->names(array_keys($missing))), 'Run audit:schema:update --force, or generate a Doctrine migration.'),
        ];
    }

    /**
     * @param array<string> $names
     */
    private function names(array $names): string
    {
        $names = array_values($names);
        $others = \count($names) - self::MAX_NAMES;

        return implode(', ', \array_slice($names, 0, self::MAX_NAMES)).(0 < $others ? \sprintf(' and %d more', $others) : '');
    }

    /**
     * @return array<string, ClassMetadata<object>>
     */
    private function mappedClasses(): array
    {
        if (null === $this->mappedClasses) {
            $this->mappedClasses = [];
            foreach ($this->entityManagers($this->provider()) as $entityManager) {
                foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
                    $this->mappedClasses[$metadata->getName()] ??= $metadata;
                }
            }

            ksort($this->mappedClasses);
        }

        return $this->mappedClasses;
    }

    /**
     * @return array<string, EntityManagerInterface>
     */
    private function entityManagers(DoctrineProvider $provider): array
    {
        $entityManagers = [];
        foreach ($provider->getAuditingServices() as $service) {
            \assert($service instanceof AuditingService);   // helps PHPStan
            // auditor-bundle names a service after its own service ID, which ends with the one of the entity manager
            $entityManagers[str_replace('dh_auditor.provider.doctrine.auditing_services.', '', $service->getName())] = $service->getEntityManager();
        }

        return $entityManagers;
    }

    private function provider(): DoctrineProvider
    {
        $provider = $this->auditor->getProvider(DoctrineProvider::class);
        \assert($provider instanceof DoctrineProvider);   // helps PHPStan

        return $provider;
    }

    private function configuration(DoctrineProvider $provider): Configuration
    {
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan

        return $configuration;
    }
}
