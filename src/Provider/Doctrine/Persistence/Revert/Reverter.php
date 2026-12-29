<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\DoctrineHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\TransactionIdFilter;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\OperationKind;
use DH\Auditor\Revert\OperationSorter;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\ReverterInterface;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use DH\Auditor\Revert\RevertPlanner;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Revert\ReverterTest;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\InverseSideMapping;
use Doctrine\ORM\Mapping\JoinColumnMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\ORM\PersistentCollection;

/**
 * Reverts whole actions: the entities a transaction created are deleted, the ones it deleted are created again with
 * their identifier, the fields and the many-to-many links it changed are put back.
 *
 * The changes go through Doctrine, so that they are audited and that the listeners of the application run, on an entity
 * manager of their own (same connection, configuration and event manager): what the one of the application holds is
 * neither flushed nor refreshed. Clear it, or refresh its entities, after a revert.
 *
 * @see ReverterTest
 */
final readonly class Reverter implements ReverterInterface
{
    private const string REFUSED = 'A listener of the application refused the changes';

    public function __construct(private DoctrineProvider $provider) {}

    /**
     * Nothing is flushed, but the prePersist and preRemove events are dispatched: what they fill, and what a deletion
     * cascades to, is part of the plan.
     */
    public function plan(array|string $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse): RevertPlan
    {
        $transactionIds = self::ids($transactionIds);
        $read = $this->read($transactionIds);
        $entries = array_merge(...array_values($read));
        $entityManager = $this->entityManager($entries);

        $identifiers = new AssignedIdentifiers();

        try {
            return $this->prepare($entityManager, new RevertStore($this->provider, $entityManager), $identifiers, $read, $transactionIds, $strategy);
        } finally {
            $identifiers->restore();
        }
    }

    public function revert(array|string $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse, ?string $fingerprint = null): RevertPlan
    {
        $transactionIds = self::ids($transactionIds);
        $read = $this->read($transactionIds);
        $entries = array_merge(...array_values($read));
        $entityManager = $this->entityManager($entries);
        $identifiers = new AssignedIdentifiers();
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();

        try {
            return $entityManager->getConnection()->transactional(function () use (&$entityManager, $identifiers, $read, $entries, $transactionIds, $strategy, $fingerprint, $stack): RevertPlan {
                $store = new RevertStore($this->provider, $entityManager, true);
                self::lock($store, $entries);
                $plan = $this->prepare($entityManager, $store, $identifiers, $read, $transactionIds, $strategy);
                if ([] !== $plan->obstacles || (null !== $fingerprint && !hash_equals($plan->fingerprint(), $fingerprint))) {
                    throw new RevertException($plan);
                }

                $flush = static function () use (&$entityManager, $transactionIds, $stack): void {
                    try {
                        $stack->run(BlameContext::revert($transactionIds, $stack->current()), $entityManager->flush(...));
                    } catch (DBALException|ORMException|ORMInvalidArgumentException $exception) {
                        throw $exception;
                    } catch (\Exception $exception) {
                        throw self::rejected($transactionIds, self::REFUSED, $exception);
                    }
                };
                if (self::needsTwoFlushes($store, $plan)) {
                    // from the start: nothing was flushed, so nothing was told to the listeners, before the plan was accepted
                    $entityManager = $this->entityManager($entries);
                    $store = new RevertStore($this->provider, $entityManager, true);
                    $plan = $this->prepare($entityManager, $store, $identifiers, $read, $transactionIds, $strategy, $flush);
                    if ([] !== $plan->obstacles) {
                        throw new RevertException($plan);
                    }
                }

                if (!$plan->isEmpty()) {
                    $references = [];
                    self::eventManager($entityManager)->afterOnFlush = static function () use ($entityManager, $store, $plan, &$references): void {
                        $references = self::emptyReferences($entityManager, $store, $plan);
                    };
                    $flush();
                    foreach ($references as [$meta, $entity, $name, $value]) {
                        // for the entries of the deletions, written at the commit
                        $meta->setFieldValue($entity, $name, $value);
                    }
                }

                return $plan;
            });
        } catch (ConstraintViolationException $constraintViolationException) {
            // an unique value taken since, a row of a table that no entity maps…
            throw self::rejected($transactionIds, 'The database refused the changes', $constraintViolationException);
        } finally {
            $identifiers->restore();
            $this->provider->getDoctrineSubscriber()->forget($entityManager);
        }
    }

    public function findAgentRun(string $run): array
    {
        $transactionIds = [];
        foreach ($this->auditTables() as $class) {
            $query = RevertStore::query($this->provider, $class)->addFilter(new JsonFilter('blame', 'via.data.run', $run, '=', true));
            foreach ($query->execute() as $entry) {
                if (BlameOrigin::Agent === BlameOrigin::fromEntry($entry) && null !== $entry->transactionId) {
                    $transactionIds[$entry->transactionId] ??= $entry->getSortKey();
                }
            }
        }

        asort($transactionIds, SORT_STRING);

        return array_map(strval(...), array_keys($transactionIds));
    }

    /**
     * All the entries of the transactions, whatever the roles and the read scope of the current user: an interface that
     * lets a user revert an action checks that they can read all of it.
     *
     * @param list<string> $transactionIds
     *
     * @return list<Entry>
     */
    public function getEntries(array $transactionIds): array
    {
        return array_merge(...array_values($this->read($transactionIds)));
    }

    private static function eventManager(EntityManagerInterface $entityManager): RevertEventManager
    {
        $eventManager = $entityManager->getEventManager();
        \assert($eventManager instanceof RevertEventManager);

        return $eventManager;
    }

    /**
     * The entities that the plan changes, then deletes.
     *
     * @return list<RevertOperation> the changes
     */
    private static function emptied(RevertPlan $plan): array
    {
        $deleted = [];
        foreach ($plan->operations as $operation) {
            if (OperationKind::Delete === $operation->kind) {
                $deleted[(string) $operation->object] = true;
            }
        }

        return array_values(array_filter($plan->operations, static fn (RevertOperation $operation): bool => OperationKind::Update === $operation->kind && isset($deleted[(string) $operation->object])));
    }

    /**
     * Whether the plan changes an entity that it soft deletes: Doctrine writes one or the other.
     */
    private static function needsTwoFlushes(RevertStore $store, RevertPlan $plan): bool
    {
        return array_any(self::emptied($plan), static fn (RevertOperation $operation): bool => null !== $store->softDeleteField($operation->object->class));
    }

    /**
     * Empties the references of the entities really deleted, which refer to each other. Nothing is left of them once the
     * plan is applied, so no listener is told.
     *
     * @return list<array{ClassMetadata<object>, object, string, mixed}> the former values, by entity and field
     */
    private static function emptyReferences(EntityManagerInterface $entityManager, RevertStore $store, RevertPlan $plan): array
    {
        $references = [];
        foreach (self::emptied($plan) as $operation) {
            $entity = null === $store->softDeleteField($operation->object->class) ? $store->find($operation->object) : null;
            if (null === $entity) {
                continue;
            }

            $meta = $entityManager->getClassMetadata($operation->object->class);
            $query = $entityManager->createQueryBuilder()->update($meta->getName(), 'e');
            foreach (array_keys($operation->values) as $name) {
                $query->set('e.'.$name, 'NULL');
                $references[] = [$meta, $entity, $name, $meta->getFieldValue($entity, $name)];
                $meta->setFieldValue($entity, $name, null);
            }

            foreach ($meta->getIdentifierFieldNames() as $i => $id) {
                $query->andWhere(\sprintf('e.%s = :id%d', $id, $i))->setParameter('id'.$i, $meta->getFieldValue($entity, $id), $meta->getTypeOfField($id));
            }

            $query->getQuery()->execute();
        }

        return $references;
    }

    /**
     * The entries of the transactions, by a class of the audit table they were read from.
     *
     * @param list<string> $transactionIds
     *
     * @return array<string, list<Entry>>
     */
    private function read(array $transactionIds): array
    {
        $entries = [];
        foreach ($this->auditTables() as $class) {
            $entries[$class] = [];
            foreach ($transactionIds as $transactionId) {
                $query = RevertStore::query($this->provider, $class)->addFilter(new TransactionIdFilter($transactionId));
                array_push($entries[$class], ...$query->execute());
            }
        }

        return $entries;
    }

    /**
     * The flush does not tell which object was refused.
     *
     * @param non-empty-list<string> $transactionIds
     */
    private static function rejected(array $transactionIds, string $reason, \Exception $exception): RevertException
    {
        $message = \sprintf('%s: %s', $reason, ($exception instanceof DBALException ? $exception->getPrevious() : null)?->getMessage() ?? $exception->getMessage());

        return new RevertException(new RevertPlan($transactionIds, [], [new Obstacle(ObstacleKind::Rejected, null, $message)]), $exception);
    }

    /**
     * Locks the objects of the entries, always in the same order.
     *
     * @param list<Entry> $entries
     */
    private static function lock(RevertStore $store, array $entries): void
    {
        $objects = [];
        foreach ($entries as $entry) {
            $class = $entry->getDiffSource()['class'] ?? null;
            if (\is_string($class)) {
                $object = new Reference($class, $entry->objectId);
                $objects[(string) $object] = $object;
            }
        }

        ksort($objects, SORT_STRING);
        array_walk($objects, $store->lock(...));
    }

    /**
     * An entity of each audit table.
     *
     * @return list<string>
     */
    private function auditTables(): array
    {
        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        $classes = [];
        foreach (array_keys($configuration->getEntities()) as $class) {
            $class = (string) $class;
            if ($this->provider->hasAuditTable($class)) {
                $query = RevertStore::query($this->provider, $class);
                $classes[spl_object_id($query->getConnection()).'.'.$query->getTable()] ??= $class;
            }
        }

        return array_values($classes);
    }

    /**
     * @param list<string>|string $transactionIds
     *
     * @return non-empty-list<string>
     */
    private static function ids(array|string $transactionIds): array
    {
        $transactionIds = array_values(array_unique((array) $transactionIds));
        if ([] === $transactionIds || \in_array('', $transactionIds, true)) {
            throw new InvalidArgumentException('Give the id of the transaction to revert.');
        }

        return $transactionIds;
    }

    /**
     * A new entity manager, set as the one that manages the entities of the entries.
     *
     * @param list<Entry> $entries
     */
    private function entityManager(array $entries): EntityManagerInterface
    {
        if ([] === $entries) {
            throw new InvalidArgumentException('There is no audit entry for this transaction.');
        }

        $entityManagers = [];
        foreach ($entries as $entry) {
            $class = $entry->getDiffSource()['class'] ?? null;
            if (\is_string($class)) {
                $entityManager = $this->provider->getAuditingServiceForEntity($class)->getEntityManager();
                $entityManagers[spl_object_id($entityManager)] = $entityManager;
            }
        }

        if (1 !== \count($entityManagers)) {
            throw new InvalidArgumentException([] === $entityManagers
                ? 'The audit entries of this transaction have the format of an older version: they cannot be reverted.'
                : 'The entities of these transactions belong to several entity managers: revert them one transaction at a time.');
        }

        $entityManager = reset($entityManagers);

        return new EntityManager($entityManager->getConnection(), $entityManager->getConfiguration(), new RevertEventManager($entityManager->getEventManager()));
    }

    /**
     * Applies the plan to the unit of work, which tells its last obstacles. Nothing is written without $flush.
     *
     * @param array<string, list<Entry>> $read           by a class of their audit table
     * @param non-empty-list<string>     $transactionIds
     * @param null|\Closure(): void      $flush          writes the plan but its deletions, when it changes entities that it deletes
     */
    private function prepare(EntityManagerInterface $entityManager, RevertStore $store, AssignedIdentifiers $identifiers, array $read, array $transactionIds, ConflictStrategy $strategy, ?\Closure $flush = null): RevertPlan
    {
        $altered = $store->altered($read);
        if ([] !== $altered) {
            // nothing they tell can be trusted, not even the object
            return new RevertPlan($transactionIds, [], $altered);
        }

        $entries = array_merge(...array_values($read));
        $obstacles = $this->notAudited($entries);
        if ([] !== $obstacles) {
            return new RevertPlan($transactionIds, [], $obstacles);
        }

        $plan = new RevertPlanner($store)->plan($entries, $transactionIds, $strategy);
        // the planner read the history of the deleted objects
        $plan = $plan->with($store->altered([]));
        if ([] !== $plan->obstacles) {
            return $plan;
        }

        $deletions = array_values(array_filter($plan->operations, static fn (RevertOperation $operation): bool => OperationKind::Delete === $operation->kind));
        // the flush finds the order of the deletions, unless entities refer to each other
        $onDelete = static fn (Reference $object, string $name): string => mb_strtolower((string) self::joinColumn($entityManager->getClassMetadata($object->class), $name)?->onDelete);
        [, $emptied, $locked] = new OperationSorter($store)->deletions(
            $deletions,
            static fn (Reference $object, string $name): ?int => self::costToEmpty($entityManager->getClassMetadata($object->class), $name),
            static fn (Reference $object, string $name): bool => 'set null' === $onDelete($object, $name),
        );
        $obstacles = [];
        foreach ($locked as $cycle) {
            [$operation, $name] = $cycle[0];
            // Doctrine deletes the entities linked by "ON DELETE CASCADE" as one
            if (!array_all($cycle, static fn (array $reference): bool => 'cascade' === $onDelete($reference[0]->object, $reference[1]))) {
                $obstacles[] = new Obstacle(ObstacleKind::Referenced, $operation->object, \sprintf('%s (%s): it is deleted with an object that refers to it too, and this reference cannot be emptied.', $operation->object, $name), $name);
            }
        }

        $plan = new RevertPlan($plan->transactionIds, [...$emptied, ...$plan->operations], $obstacles, $plan->notices);
        if ([] !== $plan->obstacles) {
            return $plan;
        }

        $notices = [];
        $created = [];
        foreach ($plan->operations as $operation) {
            if (OperationKind::Create === $operation->kind) {
                $created[(string) $operation->object] = $this->instantiate($entityManager, $store, $identifiers, $operation->object);
                $this->clearDefaults($store, $entityManager->getClassMetadata($operation->object->class), $created[(string) $operation->object], $operation, $plan, $notices);
            }
        }

        foreach ($plan->operations as $operation) {
            $entity = OperationKind::Delete === $operation->kind ? $store->find($operation->object) : null;
            if (null !== $entity) {
                self::readCollections($entityManager, $entity);
            }
        }

        $find = static fn (Reference $object): object => $created[(string) $object] ?? $store->find($object) ?? throw new InvalidArgumentException(\sprintf('%s does not exist any more.', $object));
        foreach ($plan->operations as $operation) {
            if (\in_array($operation, $emptied, true) && null === $store->softDeleteField($operation->object->class)) {
                // at the last moment: see emptyReferences()
                continue;
            }

            $entity = $find($operation->object);
            $meta = $entityManager->getClassMetadata($operation->object->class);
            match ($operation->kind) {
                OperationKind::Create, OperationKind::Update, OperationKind::Restore => $this->write($store, $meta, $entity, $operation, $find, $obstacles),
                OperationKind::Link => self::collection($meta, $entity, (string) $operation->field)->add($find($operation->target ?? $operation->object)),
                OperationKind::Unlink => self::collection($meta, $entity, (string) $operation->field)->removeElement($find($operation->target ?? $operation->object)),
                OperationKind::Delete => null,
            };
        }

        $written = [];
        foreach ($plan->operations as $operation) {
            if (OperationKind::Create === $operation->kind) {
                $meta = $entityManager->getClassMetadata($operation->object->class);
                foreach (array_keys($operation->values) as $name) {
                    $written[(string) $operation->object][$name] = $meta->getFieldValue($created[(string) $operation->object], $name);
                }
            }
        }

        // all of them first: persist() cascades to the others
        foreach ($plan->operations as $operation) {
            if (OperationKind::Create === $operation->kind
                || OperationKind::Delete !== $operation->kind && $entityManager->getClassMetadata($operation->object->class)->isChangeTrackingDeferredExplicit()
            ) {
                self::call($operation->object, static fn () => $entityManager->persist($find($operation->object)), $obstacles);
            }
        }

        foreach ($plan->operations as $operation) {
            if (OperationKind::Create === $operation->kind) {
                $entity = $created[(string) $operation->object];
                $meta = $entityManager->getClassMetadata($operation->object->class);
                foreach ($written[(string) $operation->object] ?? [] as $name => $value) {
                    // a "prePersist" listener takes it for a new entity (its date of creation…)
                    if ($value !== $meta->getFieldValue($entity, $name)) {
                        $meta->setFieldValue($entity, $name, $value);
                    }
                }

                $this->checkCreated($store, $meta, $entity, $operation, $obstacles, $notices);
            }
        }

        if ([] === $obstacles && $flush instanceof \Closure) {
            self::eventManager($entityManager)->isPartialFlush = true;
            $flush();
            self::eventManager($entityManager)->isPartialFlush = false;
        }

        $this->remove($entityManager, $store, $plan, $obstacles);

        return $plan->with($obstacles, $notices);
    }

    /**
     * @param ClassMetadata<object> $meta
     */
    private static function joinColumn(ClassMetadata $meta, string $name): ?JoinColumnMapping
    {
        $mapping = $meta->getAssociationMapping($name);

        return $mapping->isToOneOwningSide() ? $mapping->joinColumns[0] ?? null : null;
    }

    /**
     * Doctrine empties a property that refuses null by leaving it without value, which the listeners may not expect.
     *
     * @param ClassMetadata<object> $meta
     *
     * @return null|int null for a property that cannot be written again
     */
    private static function costToEmpty(ClassMetadata $meta, string $name): ?int
    {
        $property = $meta->getPropertyAccessor($name)?->getUnderlyingReflector();

        return match (true) {
            !$property instanceof \ReflectionProperty, $property->isReadOnly() => null,
            default => false === $property->getType()?->allowsNull() ? 1 : 0,
        };
    }

    /**
     * The objects of the entities that are not audited any more (disabled, or whose entries are read with the ones of
     * another entity of their table): nothing would tell that they were reverted.
     *
     * @param list<Entry> $entries
     *
     * @return list<Obstacle>
     */
    private function notAudited(array $entries): array
    {
        $obstacles = [];
        foreach ($entries as $entry) {
            $class = $entry->getDiffSource()['class'] ?? null;
            if (\is_string($class) && !$this->provider->isAudited($class)) {
                $object = new Reference($class, $entry->objectId);
                $obstacles[(string) $object] = new Obstacle(ObstacleKind::Unsupported, $object, \sprintf('%s: its entity is not audited any more.', $object));
            }
        }

        return array_values($obstacles);
    }

    /**
     * A new entity that keeps the identifier it is given: a generated one is written as an assigned one.
     */
    private function instantiate(EntityManagerInterface $entityManager, RevertStore $store, AssignedIdentifiers $identifiers, Reference $object): object
    {
        $meta = $entityManager->getClassMetadata($object->class);
        foreach ([$object->class, ...$meta->parentClasses] as $class) {
            $identifiers->assign($entityManager->getClassMetadata($class));
        }

        $entity = $meta->newInstance();
        foreach ($meta->associationMappings as $name => $mapping) {
            if ($mapping->isToMany()) {
                $meta->setFieldValue($entity, $name, new ArrayCollection());
            }
        }

        $idField = $meta->getSingleIdentifierFieldName();
        if ($meta->hasField($idField)) {
            $meta->setFieldValue($entity, $idField, $store->phpValue($meta, $idField, $object->id));
        }

        return $entity;
    }

    /**
     * @param ClassMetadata<object>       $meta
     * @param \Closure(Reference): object $find
     * @param list<Obstacle>              $obstacles
     */
    private function write(RevertStore $store, ClassMetadata $meta, object $entity, RevertOperation $operation, \Closure $find, array &$obstacles): void
    {
        $values = $operation->values;
        $softDeleteField = $store->softDeleteField($operation->object->class);
        if (OperationKind::Restore === $operation->kind && null !== $softDeleteField) {
            $values[$softDeleteField] = null;
        }

        foreach ($values as $name => $value) {
            if (OperationKind::Create === $operation->kind && $meta->isIdentifier($name) && !$value instanceof Reference) {
                continue;
            }

            try {
                $meta->setFieldValue($entity, $name, $value instanceof Reference ? $find($value) : $store->phpValue($meta, $name, $value));
            } catch (\Throwable $throwable) {
                // a type or an enum changed since, a property that refuses null or cannot be written twice…
                $obstacles[] = new Obstacle(ObstacleKind::Unsupported, $operation->object, \sprintf('%s (%s): its value cannot be written: %s', $operation->object, $name, $throwable->getMessage()), $name);
            }
        }
    }

    /**
     * The entry of a creation leaves out the empty fields: without entry, a field was null, whatever the default value of
     * its class.
     *
     * @param ClassMetadata<object> $meta
     * @param list<Obstacle>        $notices
     */
    private function clearDefaults(RevertStore $store, ClassMetadata $meta, object $entity, RevertOperation $operation, RevertPlan $plan, array &$notices): void
    {
        foreach (array_keys($meta->fieldMappings) as $name) {
            if (\array_key_exists($name, $operation->values) || $store->isIgnored($entity, $name) || null === DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity)) {
                continue;
            }

            $field = $store->field($operation->object->class, $name);
            if (!$field instanceof Field || !$field->nullable) {
                continue;
            }

            // an entry mentions it, without its value
            if (array_any($plan->notices, static fn (Obstacle $notice): bool => $name === $notice->field && (string) $operation->object === (string) $notice->object)) {
                continue;
            }

            // a property that refuses null: the field was never empty
            if (false === $meta->getPropertyAccessor($name)?->getUnderlyingReflector()->getType()?->allowsNull()) {
                continue;
            }

            $meta->setFieldValue($entity, $name, null);
            $notices[] = new Obstacle(ObstacleKind::UnknownState, $operation->object, \sprintf('%s (%s): no audit entry mentions it, it comes back empty instead of with its default value.', $operation->object, $name), $name);
        }
    }

    /**
     * Once the listeners had their chance to fill them, looks for the values the entity needs and nobody knows.
     *
     * @param ClassMetadata<object> $meta
     * @param list<Obstacle>        $obstacles
     * @param list<Obstacle>        $notices
     */
    private function checkCreated(RevertStore $store, ClassMetadata $meta, object $entity, RevertOperation $operation, array &$obstacles, array &$notices): void
    {
        $object = $operation->object;
        foreach ([...array_keys($meta->fieldMappings), ...array_keys($meta->associationMappings)] as $name) {
            if (\array_key_exists($name, $operation->values) || $meta->isIdentifier($name) || $meta->versionField === $name) {
                continue;
            }

            $isField = isset($meta->fieldMappings[$name]);
            if ($isField ? ($meta->fieldMappings[$name]->notInsertable ?? false) : !$meta->associationMappings[$name]->isToOneOwningSide()) {
                if (!$isField && $meta->associationMappings[$name]->isManyToMany() && $meta->associationMappings[$name]->isOwningSide()) {
                    $notices[] = new Obstacle(ObstacleKind::MissingValue, $object, \sprintf('%s (%s): the links an entity loses when it is deleted are not audited, they are not put back.', $object, $name), $name);
                }

                continue;
            }

            $isNullable = $isField ? true === $meta->fieldMappings[$name]->nullable : $store->isNullableAssociation($meta, $name);
            if (!$isNullable && null === DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity)) {
                $obstacles[] = new Obstacle(ObstacleKind::MissingValue, $object, \sprintf('%s (%s): it needs a value, which is not in the audit entries.', $object, $name), $name);
            } elseif ($store->isIgnored($entity, $name)) {
                $notices[] = new Obstacle(ObstacleKind::MissingValue, $object, \sprintf('%s (%s): its value is not audited, it is not put back.', $object, $name), $name);
            }
        }
    }

    /**
     * Persists or removes an entity: a listener of the application may refuse it with an exception.
     *
     * @param \Closure(): void $change
     * @param list<Obstacle>   $obstacles
     */
    private static function call(Reference $object, \Closure $change, array &$obstacles): void
    {
        try {
            $change();
        } catch (DBALException|ORMException|ORMInvalidArgumentException $exception) {
            throw $exception;
        } catch (\Exception $exception) {
            $obstacles[] = new Obstacle(ObstacleKind::Rejected, $object, \sprintf('%s: %s', self::REFUSED, $exception->getMessage()));
        }
    }

    /**
     * Schedules the deletions, and looks for the entities that they would take along, or leave without the entity they
     * refer to.
     *
     * @param list<Obstacle> $obstacles
     */
    private function remove(EntityManagerInterface $entityManager, RevertStore $store, RevertPlan $plan, array &$obstacles): void
    {
        $removed = [];
        foreach ($plan->operations as $operation) {
            if (OperationKind::Delete === $operation->kind) {
                $removed[(string) $operation->object] = [$operation->object, $store->find($operation->object)];
            }
        }

        $planned = array_filter(array_column($removed, 1));
        foreach ($removed as [$object, $entity]) {
            if (null !== $entity) {
                self::forgetMoved($entityManager, $entity);
                self::call($object, static fn () => $entityManager->remove($entity), $obstacles);
            }
        }

        foreach ([...$entityManager->getUnitOfWork()->getScheduledEntityDeletions(), ...$this->orphans($entityManager, $store, $plan)] as $entity) {
            if (!\in_array($entity, $planned, true)) {
                $reference = $store->reference($entity);
                $obstacles[] = new Obstacle(ObstacleKind::Referenced, $reference, \sprintf('%s: it would be deleted too, but the action did not create it.', $reference));
            }
        }

        foreach ($removed as [$object, $entity]) {
            if (null === $entity || null !== $store->softDeleteField($object->class)) {
                continue;
            }

            foreach ($this->referrers($entityManager, $store, $object->class, $entity, \count($plan->operations)) as [$referrer, $field]) {
                $reference = $store->reference($referrer);
                $obstacles[] = new Obstacle(ObstacleKind::Referenced, $reference, \sprintf('%s (%s): it refers to %s, which would be deleted.', $reference, $field, $object), $field);
            }
        }
    }

    /**
     * The entities that the flush deletes because the plan takes them away from their owner (orphanRemoval of a to-one
     * association).
     *
     * @return iterable<object>
     */
    private function orphans(EntityManagerInterface $entityManager, RevertStore $store, RevertPlan $plan): iterable
    {
        foreach ($plan->operations as $operation) {
            $meta = $entityManager->getClassMetadata($operation->object->class);
            foreach ($operation->previous as $name => $previous) {
                $orphan = $previous instanceof Reference && \in_array($operation->kind, [OperationKind::Update, OperationKind::Restore], true) && $meta->getAssociationMapping($name)->orphanRemoval
                    ? $store->find($previous)
                    : null;
                if (null !== $orphan) {
                    yield $orphan;
                }
            }
        }
    }

    /**
     * The entities that refer to $entity once the plan is applied: a to-one association, or a link of a many-to-many
     * one, whose row would go with it.
     *
     * @return iterable<array{object, string}>
     */
    private function referrers(EntityManagerInterface $entityManager, RevertStore $store, string $class, object $entity, int $changed): iterable
    {
        $uow = $entityManager->getUnitOfWork();

        /** @var ClassMetadata<object> $meta */
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $meta) {
            if ($meta->isMappedSuperclass || $meta->isEmbeddedClass) {
                continue;
            }

            foreach ($meta->associationMappings as $name => $mapping) {
                // an inherited association is read once, with the class that declares it
                $isManyToMany = $mapping instanceof ManyToManyOwningSideMapping;
                if ((!$mapping->isToOneOwningSide() && !$isManyToMany) || null !== $mapping->inherited || !is_a($class, $mapping->targetEntity, true)) {
                    continue;
                }

                // the plan changes $changed objects at most: one more tells whether another one is left
                // not through the repository: the one of an application may be a service bound to its own entity manager
                /** @var list<object> $referrers */
                $referrers = $isManyToMany
                    ? self::linked($entityManager, $meta, $mapping, $entity, $changed + 1)
                    : $uow->getEntityPersister($meta->getName())->loadAll([$name => $entity], null, $changed + 1);
                foreach ($referrers as $referrer) {
                    $refers = $isManyToMany
                        ? self::collection($meta, $referrer, $name)->contains($entity)
                        : $entity === DoctrineHelper::getReflectionPropertyValue($meta, $name, $referrer);
                    // the row of a soft deleted entity stays, with its reference
                    $isDeleted = $uow->isScheduledForDelete($referrer) && ($isManyToMany || null === $store->softDeleteField(DoctrineHelper::getRealClassName($referrer)));
                    if ($refers && !$isDeleted) {
                        yield [$referrer, $name];
                    }
                }
            }
        }
    }

    /**
     * The entities linked to $entity by a many-to-many association. The identifier is given with its type: the text of a
     * UUID is not what a binary column holds.
     *
     * @param ClassMetadata<object> $meta
     *
     * @return list<object>
     */
    private static function linked(EntityManagerInterface $entityManager, ClassMetadata $meta, ManyToManyOwningSideMapping $mapping, object $entity, int $limit): array
    {
        $target = $entityManager->getClassMetadata($mapping->targetEntity);
        $query = $entityManager->createQueryBuilder()->select('e')->from($meta->getName(), 'e')->setMaxResults($limit);
        $condition = \sprintf('t MEMBER OF e.%s', $mapping->fieldName);
        foreach ($target->getIdentifierFieldNames() as $i => $id) {
            $condition .= \sprintf(' AND t.%s = :id%d', $id, $i);
            $query->setParameter('id'.$i, $target->getFieldValue($entity, $id), $target->getTypeOfField($id));
        }

        /** @var list<object> */
        return $query->where(\sprintf('EXISTS (SELECT 1 FROM %s t WHERE %s)', $target->getName(), $condition))->getQuery()->getResult();
    }

    /**
     * The inverse associations through which the deletion of an entity cascades, by field.
     *
     * @return array<string, InverseSideMapping>
     */
    private static function cascades(EntityManagerInterface $entityManager, object $entity): array
    {
        return array_filter(
            $entityManager->getClassMetadata(DoctrineHelper::getRealClassName($entity))->associationMappings,
            static fn (AssociationMapping $mapping): bool => $mapping instanceof InverseSideMapping && !$mapping->isManyToMany() && ($mapping->isCascadeRemove() || $mapping->orphanRemoval),
        );
    }

    /**
     * Reads the collections of an entity to delete before the plan is applied: Doctrine sets the entity as the owner of
     * what it reads, which would undo a move.
     */
    private static function readCollections(EntityManagerInterface $entityManager, object $entity): void
    {
        $meta = $entityManager->getClassMetadata(DoctrineHelper::getRealClassName($entity));
        foreach (array_keys(self::cascades($entityManager, $entity)) as $name) {
            $value = DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity);
            if ($value instanceof PersistentCollection) {
                $value->initialize();
            }
        }
    }

    /**
     * Takes the entities that the plan moved elsewhere out of the associations of an entity to delete: the deletion would
     * cascade to them.
     */
    private static function forgetMoved(EntityManagerInterface $entityManager, object $entity): void
    {
        $meta = $entityManager->getClassMetadata(DoctrineHelper::getRealClassName($entity));
        foreach (self::cascades($entityManager, $entity) as $name => $mapping) {
            $target = $entityManager->getClassMetadata($mapping->targetEntity);
            $isMoved = static fn (object $other): bool => $entity !== DoctrineHelper::getReflectionPropertyValue($target, $mapping->mappedBy, $other);
            $value = DoctrineHelper::getReflectionPropertyValue($meta, $name, $entity);
            if ($value instanceof PersistentCollection) {
                // on the collection itself, orphanRemoval would schedule their deletion
                $collection = $value->unwrap();
                foreach ($collection->filter($isMoved) as $other) {
                    $collection->removeElement($other);
                }
            } elseif (\is_object($value) && $isMoved($value)) {
                $meta->setFieldValue($entity, $name, null);
            }
        }
    }

    /**
     * @param ClassMetadata<object> $meta
     *
     * @return Collection<int, object>
     */
    private static function collection(ClassMetadata $meta, object $entity, string $field): Collection
    {
        $collection = DoctrineHelper::getReflectionPropertyValue($meta, $field, $entity);
        \assert($collection instanceof Collection);

        /** @var Collection<int, object> $collection */
        return $collection;
    }
}
