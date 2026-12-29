<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Revert;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Auditing\Root\ObjectIdentifier;
use DH\Auditor\Provider\Doctrine\Auditing\Transaction\AuditTrait;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Transaction\NeedsConversionToAuditableType;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\FieldKind;
use DH\Auditor\Revert\ObjectState;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertStoreInterface;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Gedmo\Blameable\BlameableListener;
use Gedmo\IpTraceable\IpTraceableListener;
use Gedmo\Mapping\MappedEventSubscriber;
use Gedmo\SoftDeleteable\SoftDeleteableListener;
use Gedmo\Timestampable\TimestampableListener;

/**
 * The entities of one entity manager, as the audit entries write them.
 *
 * @internal
 */
final class RevertStore implements RevertStoreInterface
{
    use AuditTrait;

    /** Rows read at once, below the parameters that every database takes. */
    private const int CHUNK_SIZE = 500;

    private readonly ObjectIdentifier $identifier;

    /** @var array<string, true> objects whose row is locked */
    private array $locked = [];

    /** @var array<string, list<Entry>> entries read by history(), by class */
    private array $history = [];

    /**
     * @param EntityManagerInterface $entityManager without filter: the soft deleted entities are read too
     * @param bool                   $lock          whether to lock the rows read, in the transaction of the revert
     */
    public function __construct(
        private readonly DoctrineProvider $provider,
        private readonly EntityManagerInterface $entityManager,
        private readonly bool $lock = false,
    ) {
        $this->identifier = new ObjectIdentifier($provider);
    }

    public function load(Reference $object): ?ObjectState
    {
        $entity = $this->find($object);
        if (null === $entity) {
            return null;
        }

        $meta = $this->metadata($object->class);
        \assert($meta instanceof ClassMetadata);
        $values = [];
        $unreadable = [];
        // the "ignored_columns_resolver" decides for each entity
        foreach ([...array_keys($meta->fieldMappings), ...array_keys($meta->associationMappings)] as $name) {
            if ($name !== $this->softDeleteField($object->class) && $this->isIgnored($entity, $name)) {
                $unreadable[$name] = true;
            }
        }

        foreach (array_keys($meta->fieldMappings) as $name) {
            $field = $this->field($object->class, $name);
            if ($field instanceof Field && FieldKind::Unreadable !== $field->kind) {
                $type = $this->getType($this->entityManager->getConnection(), $meta, $name);
                \assert($type instanceof Type);
                $property = DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity);
                $value = $this->value($this->entityManager->getConnection(), $type, $property);
                if (!str_starts_with($type::class, 'Doctrine\DBAL\Types\\') && $value !== $this->value($this->entityManager->getConnection(), $type, $property)) {
                    // a type that never writes a value twice in the same way (encryption with a nonce)
                    $unreadable[$name] = true;

                    continue;
                }

                $values[$name] = $this->readValue($object->class, $name, $value);
            }
        }

        foreach ($meta->associationMappings as $name => $mapping) {
            if ($mapping->isToOneOwningSide()) {
                $target = DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity);
                $values[$name] = \is_object($target) ? $this->reference($target) : null;
            }
        }

        $softDeleteField = $this->softDeleteField($object->class);

        return new ObjectState($values, null !== $softDeleteField && null !== ($values[$softDeleteField] ?? null), $unreadable);
    }

    public function field(string $class, string $field): ?Field
    {
        $meta = $this->metadata($class);
        if (!$meta instanceof ClassMetadata) {
            return null;
        }

        $config = $this->entityConfig($class);
        $isMasked = isset($config['masks'][$field]);
        $isUnreadable = $field !== $this->softDeleteField($class)
            && (isset($config['ignored_columns'][$field]) || null !== $config['audited_columns'] && !isset($config['audited_columns'][$field]));
        if ($meta->hasField($field) && !isset($meta->embeddedClasses[$field])) {
            $mapping = $meta->getFieldMapping($field);
            $connection = $this->entityManager->getConnection();
            $type = $this->getType($connection, $meta, $field);
            \assert($type instanceof Type);
            $typeName = DoctrineHelper::getTypeName($connection, $type);
            $isDecimal = \in_array($typeName, [Types::DECIMAL, Types::NUMBER], true) && null === $mapping->columnDefinition;

            return new Field(match (true) {
                $isMasked => FieldKind::Masked,
                $this->isAutomatic($meta, $field) => FieldKind::Automatic,
                // nothing converts an auditable value back; a binary value may be written as the name of its resource
                // nor is a field that is not audited any more read from its former entries
                $isUnreadable, $type instanceof NeedsConversionToAuditableType,
                \in_array($typeName, [Types::BLOB, Types::BINARY], true) => FieldKind::Unreadable,
                // the diff of a labelled document mixes the label and the document
                \in_array($type, DoctrineHelper::jsonTypes($connection), true) => isset($config['diff_label_resolvers'][$field]) ? FieldKind::Unreadable : FieldKind::Json,
                default => FieldKind::Value,
            }, true === $mapping->nullable, \in_array($typeName, [Types::DECIMAL, Types::NUMBER, Types::FLOAT, Types::SMALLFLOAT], true), $isDecimal ? $mapping->scale ?? 0 : null);
        }

        if ($meta->hasAssociation($field) && $meta->getAssociationMapping($field)->isToOneOwningSide()) {
            return new Field(match (true) {
                $isMasked => FieldKind::Masked,
                $this->isAutomatic($meta, $field) => FieldKind::Automatic,
                $isUnreadable => FieldKind::Unreadable,
                default => FieldKind::Association,
            }, $this->isNullableAssociation($meta, $field));
        }

        return null;
    }

    public function readValue(string $class, string $field, mixed $value): mixed
    {
        $meta = $this->metadata($class);
        if (true === $meta?->hasAssociation($field)) {
            return Reference::fromSummary($value);
        }

        // PostgreSQL gives an instant back with the offset of its session
        if (\is_string($value) && true === $meta?->hasField($field) && 1 === preg_match('/\d[+-]\d{2}:?\d{2}$/D', $value) && \in_array($meta->getTypeOfField($field), ['datetimetz', Types::DATETIMETZ_IMMUTABLE], true)) {
            $instant = $this->instant($class, $field, $value);
            $platform = $this->entityManager->getConnection()->getDatabasePlatform();

            return $instant instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($instant)->setTimezone(new \DateTimeZone('UTC'))->format($platform->getDateTimeTzFormatString()) : $value;
        }

        return $value;
    }

    public function instant(string $class, string $field, mixed $value): ?\DateTimeInterface
    {
        $meta = $this->metadata($class);
        if (!$meta instanceof ClassMetadata || !$meta->hasField($field) || !\is_string($value)) {
            return null;
        }

        try {
            $value = $this->phpValue($meta, $field, $value);
        } catch (\Throwable) {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value : null;
    }

    public function countLinks(Reference $object, string $field, Reference $target): ?int
    {
        $meta = $this->metadata($object->class);
        if (!$meta instanceof ClassMetadata || !$meta->hasAssociation($field) || !$meta->getAssociationMapping($field) instanceof ManyToManyOwningSideMapping) {
            return null;
        }

        $entity = $this->find($object);
        $targetEntity = $this->find($target);
        if (null === $entity || null === $targetEntity) {
            return 0;
        }

        $collection = DoctrineHelper::getReflectionPropertyValue($meta, $field, $entity);

        return $collection instanceof Collection && $collection->contains($targetEntity) ? 1 : 0;
    }

    public function isAudited(string $class): bool
    {
        return $this->provider->isAudited($class);
    }

    public function history(Reference $object): array
    {
        $entries = self::query($this->provider, $object->class)
            ->addFilter(new SimpleFilter(Query::OBJECT_ID, $object->id))
            ->execute()
        ;
        $this->history[$object->class] = [...$this->history[$object->class] ?? [], ...$entries];

        return $entries;
    }

    /**
     * The entries that no longer give their hash, in the chained audit tables, among the ones given and those that
     * history() read: what they hold would be written in the data of the application.
     *
     * @param array<string, list<Entry>> $entries by a class of the audit table they were read from: the one that an
     *                                            altered entry names proves nothing
     *
     * @return list<Obstacle>
     */
    public function altered(array $entries): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $tables = [];
        $objects = [];
        foreach ([$entries, $this->history] as $read) {
            foreach ($read as $class => $classEntries) {
                $query = self::query($this->provider, $class);
                if (!$configuration->isChainedAuditTable($query->getTable())) {
                    continue;
                }

                $table = spl_object_id($query->getConnection()).'.'.$query->getTable();
                $tables[$table] ??= $query;
                foreach ($classEntries as $entry) {
                    $objects[$table][(int) $entry->id] ??= new Reference($class, $entry->objectId);
                }
            }
        }

        $obstacles = [];
        foreach ($tables as $table => $query) {
            foreach (array_chunk(array_keys($objects[$table] ?? []), self::CHUNK_SIZE) as $ids) {
                $rows = $query->getConnection()->createQueryBuilder()
                    ->select('*')
                    ->from($query->getTable())
                    ->where('id IN (:ids)')
                    ->setParameter('ids', $ids, ArrayParameterType::INTEGER)
                    ->orderBy('id', 'ASC')
                    ->executeQuery()
                    ->fetchAllAssociative()
                ;
                $chainStart = null;
                foreach ($rows as $row) {
                    $row = array_change_key_case($row);
                    $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
                    if (null === $row['hash']) {
                        $chainStart ??= self::chainStart($query);
                    }

                    // written after a chained entry, one without hash lost it
                    if (EntryHasher::isAltered($row) || null === $row['hash'] && $id > $chainStart) {
                        $object = $objects[$table][$id];
                        $obstacles[] = new Obstacle(ObstacleKind::Altered, $object, \sprintf('%s: its audit entry %d ("%s") was modified, or redacted, since it was written.', $object, $id, $query->getTable()));
                    }
                }
            }
        }

        return $obstacles;
    }

    /**
     * The entries of the audit table of an entity, oldest first, whatever the roles and the read scope: what a revert
     * leaves out must be told.
     */
    public static function query(DoctrineProvider $provider, string $class): Query
    {
        return new Query(
            new Reader($provider)->getEntityAuditTableName($class),
            $provider->getStorageServiceForEntity($class)->getEntityManager()->getConnection(),
            $provider->getAuditor()->getConfiguration()->timezone,
        )->addOrderBy(Query::ID, 'ASC');
    }

    /**
     * The entity, soft deleted ones included.
     */
    public function find(Reference $object): ?object
    {
        $meta = $this->metadata($object->class);
        if (!$meta instanceof ClassMetadata || $meta->isIdentifierComposite) {
            return null;
        }

        $class = $meta->getName();
        $idField = $meta->getSingleIdentifierFieldName();
        $id = $this->identifierValue($meta, $object);
        $managed = $this->entityManager->getUnitOfWork()->tryGetById([$idField => $id], $meta->rootEntityName);
        if (\is_object($managed) && !$this->entityManager->getUnitOfWork()->isUninitializedObject($managed)) {
            return $managed;
        }

        $this->lock($object);

        $entity = $this->entityManager->find($class, [$idField => $id]);
        if (null !== $entity) {
            // known through an association of another entity: find() gives it back without its values
            try {
                $this->entityManager->initializeObject($entity);
            } catch (EntityNotFoundException) {
                return null;
            }
        }

        return $entity;
    }

    /**
     * Locks the row of an object, in the transaction of a revert, with a statement of its own: some platforms refuse to
     * lock the joins of a class table inheritance.
     *
     * The objects of an action are all locked before anything is read. With the isolation level of MySQL (REPEATABLE
     * READ), the first plain SELECT of a transaction sets what the next ones see: they would miss what another
     * transaction commits while a lock is waited for.
     */
    public function lock(Reference $object): void
    {
        $meta = $this->metadata($object->class);
        if (!$this->lock || isset($this->locked[(string) $object]) || !$meta instanceof ClassMetadata || $meta->isIdentifierComposite) {
            return;
        }

        $this->locked[(string) $object] = true;
        $this->entityManager->getUnitOfWork()->getEntityPersister($meta->getName())
            ->lock([$meta->getSingleIdentifierFieldName() => $this->identifierValue($meta, $object)], LockMode::PESSIMISTIC_WRITE)
        ;
    }

    public function reference(object $entity): Reference
    {
        return new Reference(
            $this->entityManager->getClassMetadata(DoctrineHelper::getRealClassName($entity))->getName(),
            (string) $this->identifier->identify($this->entityManager, $entity),
        );
    }

    /**
     * The PHP value of a field, from the one of an audit entry.
     *
     * @param ClassMetadata<object> $meta
     */
    public function phpValue(ClassMetadata $meta, string $field, mixed $value): mixed
    {
        $connection = $this->entityManager->getConnection();
        $type = $this->getType($connection, $meta, $field);
        // null goes through the type too: a "simple_array" gives an empty array
        if (!$type instanceof Type || \in_array($type, DoctrineHelper::jsonTypes($connection), true)) {
            return $value;
        }

        if (\is_string($value) && \in_array(DoctrineHelper::getTypeName($connection, $type), ['uuid_binary', 'uuid_binary_ordered_time'], true)) {
            // the entries hold the text, from which these types (ramsey/uuid-doctrine) only build their bytes
            $value = $type->convertToDatabaseValue($value, $connection->getDatabasePlatform());
        }

        // a backed enum is built from its value by the property accessor of Doctrine
        return $type->convertToPHPValue($value, $connection->getDatabasePlatform());
    }

    /**
     * Whether the audit entries of an entity leave a field out: ignored, or not in "audited_columns".
     */
    public function isIgnored(object $entity, string $field): bool
    {
        [$ignored, $audited] = $this->columnFilter(DoctrineHelper::getRealClassName($entity), $entity);

        return isset($ignored[$field]) || (null !== $audited && !isset($audited[$field]));
    }

    /**
     * The field that holds the date of the soft deletion (Gedmo), null when the entities of the class are deleted.
     */
    public function softDeleteField(string $class): ?string
    {
        $configuration = $this->gedmoConfiguration(SoftDeleteableListener::class, $class);
        $field = $configuration['fieldName'] ?? null;

        return true === ($configuration['softDeleteable'] ?? false) && \is_string($field) ? $field : null;
    }

    /**
     * @param ClassMetadata<object> $meta
     */
    public function isNullableAssociation(ClassMetadata $meta, string $field): bool
    {
        $mapping = $meta->getAssociationMapping($field);

        return !$mapping->isToOneOwningSide() || array_all($mapping->joinColumns, static fn (object $column): bool => false !== $column->nullable);
    }

    /**
     * Id of the first chained entry of an audit table.
     */
    private static function chainStart(Query $query): int
    {
        $id = $query->getConnection()->createQueryBuilder()->select('MIN(id)')->from($query->getTable())->where('hash IS NOT NULL')->executeQuery()->fetchOne();

        return is_numeric($id) ? (int) $id : PHP_INT_MAX;
    }

    /**
     * @param ClassMetadata<object> $meta
     */
    private function identifierValue(ClassMetadata $meta, Reference $object): mixed
    {
        $idField = $meta->getSingleIdentifierFieldName();

        return $meta->hasField($idField) ? $this->phpValue($meta, $idField, $object->id) : $object->id;
    }

    /**
     * What the listener of a Gedmo extension knows of a class; empty when the listener is not registered.
     *
     * @return array<array-key, mixed>
     */
    private function gedmoConfiguration(string $listenerClass, string $class): array
    {
        foreach ($this->entityManager->getEventManager()->getAllListeners() as $listeners) {
            foreach ($listeners as $listener) {
                if ($listener instanceof $listenerClass && $listener instanceof MappedEventSubscriber) {
                    return $listener->getConfiguration($this->entityManager, $class);
                }
            }
        }

        return [];
    }

    /**
     * Whether Doctrine (#[ORM\Version]) or Gedmo (Timestampable) writes a field at each change.
     *
     * @param ClassMetadata<object> $meta
     */
    private function isAutomatic(ClassMetadata $meta, string $field): bool
    {
        if ($meta->versionField === $field) {
            return true;
        }

        foreach ([TimestampableListener::class, BlameableListener::class, IpTraceableListener::class] as $listenerClass) {
            $fields = $this->gedmoConfiguration($listenerClass, $meta->getName())['update'] ?? [];
            if (\is_array($fields) && \in_array($field, $fields, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return null|ClassMetadata<object>
     */
    private function metadata(string $class): ?ClassMetadata
    {
        return class_exists($class) && !$this->entityManager->getMetadataFactory()->isTransient($class)
            ? $this->entityManager->getClassMetadata($class)
            : null;
    }
}
