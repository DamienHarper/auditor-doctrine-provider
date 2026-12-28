<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Revert;

use DH\Auditor\Provider\Doctrine\Auditing\Root\ObjectIdentifier;
use DH\Auditor\Provider\Doctrine\Auditing\Transaction\AuditTrait;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Transaction\NeedsConversionToAuditableType;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\FieldKind;
use DH\Auditor\Revert\ObjectState;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertStoreInterface;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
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

    private readonly ObjectIdentifier $identifier;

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
        foreach (array_keys($meta->fieldMappings) as $name) {
            $field = $this->field($object->class, $name);
            if ($field instanceof Field && FieldKind::Unreadable !== $field->kind) {
                $type = $this->getType($this->entityManager->getConnection(), $meta, $name);
                \assert($type instanceof Type);
                $values[$name] = $this->value($this->entityManager->getConnection(), $type, DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity));
            }
        }

        foreach ($meta->associationMappings as $name => $mapping) {
            if ($mapping->isToOneOwningSide()) {
                $target = DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity);
                $values[$name] = \is_object($target) ? $this->reference($target) : null;
            }
        }

        $softDeleteField = $this->softDeleteField($object->class);

        return new ObjectState($values, null !== $softDeleteField && null !== ($values[$softDeleteField] ?? null));
    }

    public function field(string $class, string $field): ?Field
    {
        $meta = $this->metadata($class);
        if (!$meta instanceof ClassMetadata) {
            return null;
        }

        $isMasked = isset($this->entityConfig($class)['masks'][$field]);
        if ($meta->hasField($field) && !isset($meta->embeddedClasses[$field])) {
            $mapping = $meta->getFieldMapping($field);
            $connection = $this->entityManager->getConnection();
            $type = $this->getType($connection, $meta, $field);
            \assert($type instanceof Type);

            return new Field(match (true) {
                $isMasked => FieldKind::Masked,
                $this->isAutomatic($meta, $field) => FieldKind::Automatic,
                // nothing converts an auditable value back; a binary value may be written as the name of its resource
                $type instanceof NeedsConversionToAuditableType,
                \in_array(DoctrineHelper::getTypeName($connection, $type), [Types::BLOB, Types::BINARY], true) => FieldKind::Unreadable,
                \in_array($type, DoctrineHelper::jsonTypes($connection), true) => FieldKind::Json,
                default => FieldKind::Value,
            }, true === $mapping->nullable);
        }

        if ($meta->hasAssociation($field) && $meta->getAssociationMapping($field)->isToOneOwningSide()) {
            return new Field($isMasked ? FieldKind::Masked : FieldKind::Association, $this->isNullableAssociation($meta, $field));
        }

        return null;
    }

    public function readValue(string $class, string $field, mixed $value): mixed
    {
        return $this->metadata($class)?->hasAssociation($field) ? Reference::fromSummary($value) : $value;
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

    public function isLinked(Reference $object, string $field, Reference $target): ?bool
    {
        $meta = $this->metadata($object->class);
        if (!$meta instanceof ClassMetadata || !$meta->hasAssociation($field) || !$meta->getAssociationMapping($field) instanceof ManyToManyOwningSideMapping) {
            return null;
        }

        $entity = $this->find($object);
        $targetEntity = $this->find($target);
        if (null === $entity || null === $targetEntity) {
            return false;
        }

        $collection = DoctrineHelper::getReflectionPropertyValue($meta, $field, $entity);

        return $collection instanceof Collection && $collection->contains($targetEntity);
    }

    public function isAudited(string $class): bool
    {
        return $this->provider->hasAuditTable($class);
    }

    public function history(Reference $object): array
    {
        return self::query($this->provider, $object->class)
            ->addFilter(new SimpleFilter(Query::OBJECT_ID, $object->id))
            ->execute()
        ;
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
        $id = $meta->hasField($idField) ? $this->phpValue($meta, $idField, $object->id) : $object->id;
        $managed = $this->entityManager->getUnitOfWork()->tryGetById([$idField => $id], $meta->rootEntityName);
        if (\is_object($managed) && !$this->entityManager->getUnitOfWork()->isUninitializedObject($managed)) {
            return $managed;
        }

        if ($this->lock) {
            // locked before it is read, with a statement of its own (some platforms refuse to lock the joins of a
            // class table inheritance)
            $this->entityManager->getUnitOfWork()->getEntityPersister($class)->lock([$idField => $id], LockMode::PESSIMISTIC_WRITE);
        }

        return $this->entityManager->find($class, [$idField => $id]);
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
        if (null === $value || !$type instanceof Type || \in_array($type, DoctrineHelper::jsonTypes($connection), true)) {
            return $value;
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
        $timestamps = $this->gedmoConfiguration(TimestampableListener::class, $meta->getName())['update'] ?? [];

        return $meta->versionField === $field || \is_array($timestamps) && \in_array($field, $timestamps, true);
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
