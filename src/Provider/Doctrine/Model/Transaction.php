<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Model;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Model\Transaction as BaseTransaction;
use DH\Auditor\Provider\Doctrine\Auditing\Root\RootReference;
use Doctrine\ORM\EntityManagerInterface;

final class Transaction extends BaseTransaction
{
    /**
     * Identifiers of the entities deleted in the current flush, captured before Doctrine
     * executes the DELETE statements and resets their generated identifier.
     *
     * @var \WeakMap<object, mixed>
     */
    private \WeakMap $removedIds;

    /**
     * Identifiers of the entities deleted by the flushes of a database transaction whose models have this one as $outer,
     * by position of the flush: an entity may be deleted, persisted again with another identifier, then deleted again.
     *
     * @var \WeakMap<object, array<int, mixed>>
     */
    private \WeakMap $deletions;

    /** Position of the flush in its database transaction. */
    private readonly int $position;

    private int $flushes = 0;

    /**
     * Blame context current when the entries were collected: the audits are written at commit time, when the
     * context may already have been popped.
     */
    private ?BlameContext $blameContext = null;

    /**
     * Audit roots of the entities of the transaction, collected when each flush starts.
     *
     * @var \WeakMap<object, array<string, RootReference>>
     */
    private \WeakMap $roots;

    /**
     * Whether the entries are the changes of a statement run outside of a flush (`direct_queries: 'audit'`).
     */
    private bool $direct = false;

    /**
     * @param ?string $transactionId identifier shared with another transaction model written in the same database
     *                               transaction, generated when null
     * @param ?self   $outer         model that keeps the identifiers of the entities deleted by all the flushes of that
     *                               database transaction
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?string $transactionId = null,
        private readonly ?self $outer = null,
    ) {
        $this->removedIds = new \WeakMap();
        $this->deletions = new \WeakMap();
        $this->roots = new \WeakMap();
        $this->position = $outer instanceof self ? ++$outer->flushes : 0;
    }

    #[\Override]
    public function getTransactionId(): string
    {
        return $this->transactionId ?? parent::getTransactionId();
    }

    /**
     * Marks the entries as the changes of a statement run outside of a flush: their diffs carry `"direct": true`.
     */
    public function markDirect(): void
    {
        $this->direct = true;
    }

    public function isDirect(): bool
    {
        return $this->direct;
    }

    public function getEntityManager(): EntityManagerInterface
    {
        return $this->entityManager;
    }

    public function reset(): void
    {
        parent::reset();
        $this->removedIds = new \WeakMap();
        $this->deletions = new \WeakMap();
        $this->flushes = 0;
        $this->roots = new \WeakMap();
        $this->blameContext = null;
    }

    public function setBlameContext(?BlameContext $blameContext): void
    {
        $this->blameContext = $blameContext;
    }

    public function getBlameContext(): ?BlameContext
    {
        return $this->blameContext;
    }

    public function rememberRemovedId(object $entity, mixed $id): void
    {
        $this->removedIds[$entity] = $id;
    }

    /**
     * Copies the identifiers captured by another transaction (the entries of a flush, kept apart until confirmed).
     */
    public function rememberRemovedIdsOf(self $transaction): void
    {
        foreach ($transaction->removedIds as $entity => $id) {
            $this->removedIds[$entity] = $id;
            if ($this->outer instanceof self) {
                $this->outer->deletions[$entity] = ($this->outer->deletions[$entity] ?? []) + [$this->position => $id];
            }
        }
    }

    /**
     * Returns the identifier that an entity had when this flush, or the next one that deleted it in the same database
     * transaction, deleted it; null when none did. The entries are written at the commit: Doctrine has reset a generated
     * identifier by then, and forgotten a composite one.
     */
    public function getRemovedId(object $entity): mixed
    {
        if (isset($this->removedIds[$entity])) {
            return $this->removedIds[$entity];
        }

        foreach (($this->outer ?? $this)->deletions[$entity] ?? [] as $position => $id) {
            if ($position > $this->position) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Adds audit roots of an entity: the roots found by several flushes of the transaction add up.
     *
     * @param list<RootReference> $roots
     */
    public function addRoots(object $entity, array $roots): void
    {
        $current = $this->roots[$entity] ?? [];
        foreach ($roots as $root) {
            $current[$root->key()] = $root;
        }

        $this->roots[$entity] = $current;
    }

    public function hasRoots(object $entity): bool
    {
        return isset($this->roots[$entity]);
    }

    /**
     * @return list<RootReference>
     */
    public function getRoots(object $entity): array
    {
        return array_values($this->roots[$entity] ?? []);
    }

    /**
     * @return \WeakMap<object, array<string, RootReference>>
     */
    public function getAllRoots(): \WeakMap
    {
        return $this->roots;
    }
}
