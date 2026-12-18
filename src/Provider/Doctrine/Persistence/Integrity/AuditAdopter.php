<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Integrity;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Integrity\IntegrityManagerTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Chains the entries an audit table holds from before it was chained (`audit:integrity:adopt`), so that the whole
 * table is one chain: the verification no longer reports them as written before the activation.
 *
 * It freezes those entries as they are when it runs: a change made to them before proves nothing. It is refused once
 * the table has a checkpoint, whose hashes would change.
 *
 * 1. The old entries are chained from the genesis in id order, by batches, one transaction each, without locking the
 *    chain head: the application keeps writing. An interrupted run goes on where it stopped.
 * 2. With the head locked, in one transaction, the entries chained since the activation are linked again after the
 *    last old entry (each checked first: a broken chain is refused, not laundered), and the head is moved.
 *
 * @see IntegrityManagerTest
 */
final readonly class AuditAdopter
{
    public const int BATCH_SIZE = 1_000;

    public function __construct(private DoctrineProvider $provider, private Configuration $configuration) {}

    /**
     * @return array{int, int} the number of old entries chained and of entries linked again (to chain and to link
     *                         again, with $dryRun)
     *
     * @throws \LogicException when the table cannot be adopted: it has checkpoints, or its chain is broken
     */
    public function adopt(Connection $connection, string $auditTable, int $batchSize = self::BATCH_SIZE, bool $dryRun = false): array
    {
        if ($batchSize < 1) {
            throw new \LogicException('The batch size must be at least 1.');
        }

        $checkpoints = $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE audit_table = ?', $this->configuration->getCheckpointTableName()), [$auditTable]);
        if (is_numeric($checkpoints) && (int) $checkpoints > 0) {
            throw new \LogicException(\sprintf('"%s" has checkpoints: adopting its old entries would change the hashes they name. Adopt a table right after chaining it, before its first checkpoint.', $auditTable));
        }

        $lastOld = self::int($connection->fetchOne(\sprintf('SELECT MAX(id) FROM %s WHERE hash IS NULL', $auditTable)));
        $old = 0;
        $previous = EntryHasher::GENESIS;
        if (null !== $lastOld) {
            $firstOld = (int) self::int($connection->fetchOne(\sprintf('SELECT MIN(id) FROM %s WHERE hash IS NULL', $auditTable)));
            $chainedBetween = self::int($connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hash IS NOT NULL AND id > ? AND id < ?', $auditTable), [$firstOld, $lastOld], [ParameterType::INTEGER, ParameterType::INTEGER]));
            if ($chainedBetween > 0) {
                throw new \LogicException(\sprintf('Entries of "%s" written after its chain started are not chained (up to #%d): run audit:verify.', $auditTable, $lastOld));
            }

            $old = (int) self::int($connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hash IS NULL', $auditTable)));

            // checked before anything is written: the entries after the old ones must be a chain from the genesis
            // that ends with the head (or there are none, and the head is at the genesis)
            $start = $this->chainStart($connection, $auditTable, $lastOld);
            $toLink = null === $start ? 0 : $this->walk($connection, $auditTable, $start, $batchSize, $this->head($connection, $auditTable));
            if (null === $start && EntryHasher::GENESIS !== $this->head($connection, $auditTable)) {
                throw new \LogicException(\sprintf('Entries of "%s" written after its chain started are not chained (up to #%d): run audit:verify.', $auditTable, $lastOld));
            }

            if ($dryRun) {
                return [$old, $toLink];
            }

            // the entries chained by an interrupted run, before the first old entry left
            $previous = $this->hashBefore($connection, $auditTable, $firstOld) ?? EntryHasher::GENESIS;
            $after = $firstOld - 1;
            do {
                $count = 0;
                $connection->transactional(function (Connection $connection) use ($auditTable, $lastOld, $batchSize, &$after, &$previous, &$count): void {
                    $statement = $connection->prepare(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ? AND hash IS NULL', $auditTable));
                    foreach ($this->rows($connection, $auditTable, $after, $lastOld, $batchSize) as $row) {
                        $hash = EntryHasher::hash($row, $previous);
                        $statement->bindValue(1, $hash);
                        $statement->bindValue(2, $previous);
                        $statement->bindValue(3, $row['id'], ParameterType::INTEGER);
                        if (1 !== $statement->executeStatement()) {
                            throw new \LogicException(\sprintf('Entry #%s of "%s" was chained by another process: run the command again.', self::int($row['id']) ?? '?', $auditTable));
                        }

                        $previous = $hash;
                        $after = (int) self::int($row['id']);
                        ++$count;
                    }
                });
            } while ($count === $batchSize);
        }

        $linked = $dryRun ? $this->countToLink($connection, $auditTable, $batchSize) : $connection->transactional(fn (Connection $connection): int => $this->link($connection, $auditTable, $lastOld, $previous, $batchSize));

        return [$old, $linked];
    }

    /**
     * Links the entries chained since the activation after the last old entry, with the head locked.
     *
     * @throws \LogicException when their chain is broken, or the head does not end it
     */
    private function link(Connection $connection, string $auditTable, ?int $lastOld, string $previous, int $batchSize): int
    {
        $chainHeads = $this->provider->newChainHeads();
        $chainHeads->lock($connection, [$auditTable]);
        $head = $this->head($connection, $auditTable);

        $start = $this->chainStart($connection, $auditTable, $lastOld);
        if (null === $start) {
            // no entry since the activation: the chain ends with the last old entry
            if (null === $lastOld) {
                return 0;
            }

            if (EntryHasher::GENESIS !== $head) {
                throw new \LogicException(\sprintf('The chain head of "%s" names entries that are missing: run audit:verify.', $auditTable));
            }

            $chainHeads->move($connection, $auditTable, $previous);
            $chainHeads->save();

            return 0;
        }

        $previous = null === $lastOld ? ($this->hashBefore($connection, $auditTable, $start) ?? EntryHasher::GENESIS) : $previous;
        $statement = $connection->prepare(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $auditTable));
        $linked = $this->walk($connection, $auditTable, $start, $batchSize, $head, static function (array $row) use ($statement, &$previous): void {
            $linkedHash = EntryHasher::hash($row, $previous);
            $statement->bindValue(1, $linkedHash);
            $statement->bindValue(2, $previous);
            $statement->bindValue(3, $row['id'], ParameterType::INTEGER);
            $statement->executeStatement();
            $previous = $linkedHash;
        });

        $chainHeads->move($connection, $auditTable, $previous);
        $chainHeads->save();

        return $linked;
    }

    /**
     * Walks the chain that starts at $start, checking each entry (a chain from the genesis, ending with $head), and
     * calls $each with each entry once checked. Returns the number of entries.
     *
     * @param null|callable(array<string, mixed>): void $each
     *
     * @throws \LogicException when the chain is broken
     */
    private function walk(Connection $connection, string $auditTable, int $start, int $batchSize, string $head, ?callable $each = null): int
    {
        $expected = EntryHasher::GENESIS;
        $count = 0;
        $after = $start - 1;
        do {
            $rows = $this->rows($connection, $auditTable, $after, null, $batchSize);
            foreach ($rows as $row) {
                $hash = \is_string($row['hash'] ?? null) ? mb_trim($row['hash']) : '';
                $previous = \is_string($row['previous_hash'] ?? null) ? mb_trim($row['previous_hash']) : '';
                if ($previous !== $expected || !EntryHasher::isHash($hash) || EntryHasher::hash($row, $previous) !== $hash) {
                    throw new \LogicException(\sprintf('The chain of "%s" is broken at entry #%s: run audit:verify, adopting would hide it.', $auditTable, self::int($row['id']) ?? '?'));
                }

                if (null !== $each) {
                    $each($row);
                }

                $expected = $hash;
                $after = (int) self::int($row['id']);
                ++$count;
            }
        } while (\count($rows) === $batchSize);

        if ($head !== $expected) {
            throw new \LogicException(\sprintf('The chain of "%s" does not end with the hash of its head: run audit:verify, adopting would hide it.', $auditTable));
        }

        return $count;
    }

    /**
     * The hash of the chain head of the table, the genesis when it has none yet.
     */
    private function head(Connection $connection, string $auditTable): string
    {
        $head = $connection->fetchOne(\sprintf('SELECT hash FROM %s WHERE audit_table = ?', $this->configuration->getChainTableName()), [$auditTable]);

        return \is_string($head) ? mb_trim($head) : EntryHasher::GENESIS;
    }

    /**
     * The first entry of the chain started at the activation: the first entry after the old ones, or, once they are
     * all chained, the last one that follows the genesis (null when it is the first entry of the table: one chain).
     */
    private function chainStart(Connection $connection, string $auditTable, ?int $lastOld): ?int
    {
        if (null !== $lastOld) {
            return self::int($connection->fetchOne(\sprintf('SELECT MIN(id) FROM %s WHERE id > ?', $auditTable), [$lastOld], [ParameterType::INTEGER]));
        }

        $start = self::int($connection->fetchOne(\sprintf('SELECT MAX(id) FROM %s WHERE previous_hash = ?', $auditTable), [EntryHasher::GENESIS]));
        $first = self::int($connection->fetchOne(\sprintf('SELECT MIN(id) FROM %s', $auditTable)));

        return null === $start || $start === $first ? null : $start;
    }

    private function countToLink(Connection $connection, string $auditTable, int $batchSize): int
    {
        $start = $this->chainStart($connection, $auditTable, null);

        return null === $start ? 0 : $this->walk($connection, $auditTable, $start, $batchSize, $this->head($connection, $auditTable));
    }

    /**
     * The hash of the entry before $id, null when there is none (or it is not chained).
     */
    private function hashBefore(Connection $connection, string $auditTable, int $id): ?string
    {
        $hash = $connection->fetchOne($connection->getDatabasePlatform()->modifyLimitQuery(\sprintf('SELECT hash FROM %s WHERE id < ? ORDER BY id DESC', $auditTable), 1), [$id], [ParameterType::INTEGER]);

        return \is_string($hash) && EntryHasher::isHash(mb_trim($hash)) ? mb_trim($hash) : null;
    }

    /**
     * Up to $limit entries after $afterId (up to $lastId), in id order.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Connection $connection, string $auditTable, int $afterId, ?int $lastId, int $limit): array
    {
        // every column: the legacy ones, which Entry::fromArray() reads, are hashed when they hold a value
        $query = $connection->createQueryBuilder()
            ->select('*')
            ->from($auditTable)
            ->where('id > :after')
            ->setParameter('after', $afterId, ParameterType::INTEGER)
            ->orderBy('id', 'ASC')
            ->setMaxResults($limit)
        ;
        if (null !== $lastId) {
            $query->andWhere('id <= :last')->setParameter('last', $lastId, ParameterType::INTEGER);
        }

        return array_map(array_change_key_case(...), $query->executeQuery()->fetchAllAssociative());
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
