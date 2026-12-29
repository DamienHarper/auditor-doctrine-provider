<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\DiscriminatorColumnMapping;

/**
 * Turns the rows read by the auditor of the direct queries into copies of the entities, which the code of the flush
 * describes: never managed by the entity manager, filled with the columns of the row (converted by the types of the
 * mapping), the owning to-one associations as references of the entity manager, the to-many associations empty.
 *
 * @internal
 */
final readonly class RowHydrator
{
    /** @var ClassMetadata<object> the entity mapping the table (the root of a single table inheritance) */
    private ClassMetadata $root;

    private AbstractPlatform $platform;

    /**
     * @param ClassMetadata<object> $meta an entity stored in the table
     */
    public function __construct(private EntityManagerInterface $entityManager, ClassMetadata $meta)
    {
        $this->root = $meta->rootEntityName === $meta->name ? $meta : $entityManager->getClassMetadata($meta->rootEntityName);
        $this->platform = $entityManager->getConnection()->getDatabasePlatform();
    }

    /**
     * The identifier column, as the SQL of a statement names it.
     */
    public function identifierColumn(): string
    {
        return $this->entityManager->getConfiguration()->getQuoteStrategy()->getColumnName($this->root->getSingleIdentifierFieldName(), $this->root, $this->platform);
    }

    /**
     * The identifier of a row (keys of the row in lowercase), as read from the database.
     *
     * @param array<string, mixed> $row
     */
    public function key(array $row): string
    {
        $value = $row[mb_strtolower($this->root->getSingleIdentifierColumnName())] ?? null;

        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * The entity of a row: the class its discriminator names in a single table inheritance, null when it names none.
     *
     * @param array<string, mixed> $row
     *
     * @return null|ClassMetadata<object>
     */
    public function classOf(array $row): ?ClassMetadata
    {
        if (!$this->root->discriminatorColumn instanceof DiscriminatorColumnMapping || [] === $this->root->discriminatorMap) {
            return $this->root;
        }

        $value = $row[mb_strtolower($this->root->discriminatorColumn->name)] ?? null;
        $class = \is_scalar($value) ? ($this->root->discriminatorMap[(string) $value] ?? null) : null;

        return null === $class ? null : $this->entityManager->getClassMetadata($class);
    }

    /**
     * The identifier of the entity of a row, as a PHP value.
     *
     * @param ClassMetadata<object> $meta
     * @param array<string, mixed>  $row
     */
    public function identifier(ClassMetadata $meta, array $row): mixed
    {
        return $this->fieldValue($meta, $meta->getSingleIdentifierFieldName(), $row);
    }

    /**
     * A copy of the entity of a row.
     *
     * @param ClassMetadata<object> $meta
     * @param array<string, mixed>  $row
     */
    public function hydrate(ClassMetadata $meta, array $row): object
    {
        $entity = $meta->newInstance();
        foreach (array_keys($meta->fieldMappings) as $field) {
            if (\array_key_exists(mb_strtolower($meta->getColumnName($field)), $row)) {
                $meta->setFieldValue($entity, $field, $this->fieldValue($meta, $field, $row));
            }
        }

        foreach ($meta->associationMappings as $field => $mapping) {
            $meta->setFieldValue($entity, $field, $mapping->isToOneOwningSide() ? $this->reference($meta, $field, $row) : ($mapping->isToMany() ? new ArrayCollection() : null));
        }

        return $entity;
    }

    /**
     * Fields and owning to-one associations whose columns differ between two rows, with their PHP values: a changeset
     * of the unit of work.
     *
     * @param ClassMetadata<object> $meta
     * @param array<string, mixed>  $old
     * @param array<string, mixed>  $new
     *
     * @return array<string, array{mixed, mixed}>
     */
    public function changeset(ClassMetadata $meta, array $old, array $new): array
    {
        $changeset = [];
        foreach (array_keys($meta->fieldMappings) as $field) {
            $column = mb_strtolower($meta->getColumnName($field));
            if (\array_key_exists($column, $old) && \array_key_exists($column, $new) && $old[$column] !== $new[$column]) {
                $changeset[$field] = [$this->fieldValue($meta, $field, $old), $this->fieldValue($meta, $field, $new)];
            }
        }

        foreach ($meta->associationMappings as $field => $mapping) {
            if (!$mapping->isToOneOwningSide()) {
                continue;
            }

            foreach ($mapping->joinColumns as $joinColumn) {
                $column = mb_strtolower($joinColumn->name);
                if (($old[$column] ?? null) !== ($new[$column] ?? null)) {
                    $changeset[$field] = [$this->reference($meta, $field, $old), $this->reference($meta, $field, $new)];

                    break;
                }
            }
        }

        return $changeset;
    }

    /**
     * The changeset of the unit of work for a row inserted: every field and owning to-one association, from null to
     * its value; the identifier left out when the database generates it (IDENTITY), as for a flush.
     *
     * @param ClassMetadata<object> $meta
     * @param array<string, mixed>  $row
     *
     * @return array<string, array{null, mixed}>
     */
    public function insertion(ClassMetadata $meta, array $row): array
    {
        $changeset = [];
        foreach (array_keys($meta->fieldMappings) as $field) {
            if ($meta->isIdGeneratorIdentity() && $meta->isIdentifier($field)) {
                continue;
            }

            if (\array_key_exists(mb_strtolower($meta->getColumnName($field)), $row)) {
                $changeset[$field] = [null, $this->fieldValue($meta, $field, $row)];
            }
        }

        foreach ($meta->associationMappings as $field => $mapping) {
            if ($mapping->isToOneOwningSide()) {
                $changeset[$field] = [null, $this->reference($meta, $field, $row)];
            }
        }

        return $changeset;
    }

    /**
     * @param ClassMetadata<object> $meta
     * @param array<string, mixed>  $row
     */
    private function fieldValue(ClassMetadata $meta, string $field, array $row): mixed
    {
        $mapping = $meta->fieldMappings[$field];
        $value = $row[mb_strtolower($mapping->columnName)] ?? null;
        if (null === $value) {
            return null;
        }

        $value = DoctrineHelper::getType($this->entityManager->getConnection(), $mapping->type)->convertToPHPValue($value, $this->platform);
        $enumType = $mapping->enumType;
        if (null !== $enumType && (\is_int($value) || \is_string($value))) {
            return $enumType::from($value);
        }

        return $value;
    }

    /**
     * The target of an owning to-one association, as a reference of the entity manager (null when the row has none,
     * or when the join column does not reference the identifier of the target).
     *
     * @param ClassMetadata<object> $meta
     * @param array<string, mixed>  $row
     */
    private function reference(ClassMetadata $meta, string $field, array $row): ?object
    {
        $mapping = $meta->associationMappings[$field];
        if (!$mapping->isToOneOwningSide() || 1 !== \count($mapping->joinColumns)) {
            return null;
        }

        $joinColumn = $mapping->joinColumns[0];
        $value = $row[mb_strtolower($joinColumn->name)] ?? null;
        if (null === $value) {
            return null;
        }

        $target = $this->entityManager->getClassMetadata($mapping->targetEntity);
        if ($target->isIdentifierComposite || $target->getSingleIdentifierColumnName() !== $joinColumn->referencedColumnName) {
            return null;
        }

        return $this->entityManager->getReference($target->getName(), [
            $target->getSingleIdentifierFieldName() => $this->fieldValue($target, $target->getSingleIdentifierFieldName(), [mb_strtolower($target->getSingleIdentifierColumnName()) => $value]),
        ]);
    }
}
