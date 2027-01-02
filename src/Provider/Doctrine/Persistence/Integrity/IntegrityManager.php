<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\ChainVerifier;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Integrity\IntegrityManagerTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;

/**
 * Verifies the chained audit tables and writes their checkpoints (seals, prunes, redactions).
 *
 * A checkpoint is written with the chain head of its table locked, in a database transaction of the storage
 * connection: the entry it is about cannot change meanwhile, and two checkpoints of a table are never written at the
 * same time. CheckpointCreatedEvent is dispatched once that transaction is committed.
 *
 * @see IntegrityManagerTest
 */
final readonly class IntegrityManager
{
    /**
     * Entries read per query by verify().
     */
    public const int PAGE_SIZE = 1_000;

    /**
     * Verifications of a table at most, while its chain head or its adoption changes under a verification that fails.
     */
    public const int VERIFY_ATTEMPTS = 3;

    /**
     * Verification records read by the first query, latest first, to find the last one that can be read.
     */
    public const int LAST_RECORDS_READ = 10;

    /**
     * Verification records read by each next query, when the first ones cannot be read (or, for the start of the
     * chain, tell runs that could not read the table).
     */
    public const int MORE_RECORDS_READ = 500;

    private const string STATUS_SAVEPOINT = 'auditor_integrity_status';

    private Configuration $configuration;

    public function __construct(private DoctrineProvider $provider)
    {
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan
        $this->configuration = $configuration;
    }

    /**
     * The chained audit tables, with their storage connection and their entities, by table name; restricted to the
     * tables of the given entities (FQCN) when there are some. A name that two storages both have is listed once, with
     * the connection of the first: the methods that read the table refuse it (see assertDistinctTableNames()).
     *
     * @param list<string> $entities
     *
     * @return array<string, array{Connection, list<string>}>
     *
     * @throws InvalidArgumentException when one of the given entities has no chained audit table
     */
    public function getChainedTables(array $entities = []): array
    {
        [$tables] = $this->collectChainedTables();
        if ([] === $entities) {
            ksort($tables, SORT_STRING);

            return $tables;
        }

        $selected = [];
        foreach ($entities as $entity) {
            $found = array_filter($tables, static fn (array $table): bool => \in_array($entity, $table[1], true));
            if ([] === $found) {
                throw new InvalidArgumentException(\sprintf('Entity "%s" has no chained audit table: it is not audited, or its "integrity" option is off.', $entity));
            }

            $selected += $found;
        }

        ksort($selected, SORT_STRING);

        return $selected;
    }

    /**
     * Verifies the chain of an audit table and its checkpoints: from its start, or from its last seal; and against
     * the copy of the checkpoints kept outside the database when one is given (of every table, see
     * NdjsonCheckpointLog).
     *
     * The head is read first: entries written during the verification continue the chain after it. An adoption of the
     * old entries (see AuditAdopter) rewrites hashes: a verification that finds a broken link, an unchained entry or a
     * head mismatch while the head or the adoption changed under it is run again, from the start (VERIFY_ATTEMPTS at
     * most).
     *
     * @param null|list<Checkpoint> $anchored
     */
    public function verify(string $auditTable, bool $fromLastSeal = false, ?array $anchored = null): IntegrityReport
    {
        $connection = $this->connection($auditTable);
        for ($attempt = 1;; ++$attempt) {
            $chain = $this->chainRow($connection, $auditTable);
            $report = $this->verifyChain($connection, $auditTable, $chain, $fromLastSeal, $anchored);
            if ($attempt >= self::VERIFY_ATTEMPTS || !self::mayBeAnAdoptionRace($report) || $this->chainRow($connection, $auditTable) === $chain) {
                return $report;
            }
        }
    }

    /**
     * Timestamps the checkpoints of an audit table that a configured authority has not timestamped yet, and stores
     * each timestamp as soon as it is obtained. The authorities are called outside any transaction: nothing waits on
     * them. Only the checkpoints that verify are timestamped (see ChainVerifier::timestampable()): the others are
     * reported. Returns the checkpoints timestamped and the failures (an authority that fails does not stop the
     * others, the next run tries again).
     *
     * @return array{list<Checkpoint>, list<TimestampException>}
     */
    public function timestamp(string $auditTable): array
    {
        $connection = $this->connection($auditTable);
        $authorities = $this->configuration->getTimestampAuthorities();
        if ([] === $authorities) {
            return [[], []];
        }

        [$checkpoints, $refused] = new ChainVerifier($this->configuration->getCheckpointSigner())->timestampable($auditTable, $this->getCheckpoints($auditTable));
        $timestamped = [];
        $failures = \array_map(static fn (string $message): TimestampException => new TimestampException($message), $refused);
        foreach ($authorities as $authority) {
            try {
                foreach ($checkpoints as $checkpoint) {
                    if (!$checkpoint->isTimestampedBy($authority->getName())) {
                        $timestamped[] = $this->addTimestamp($connection, $checkpoint, $authority);
                    }
                }
            } catch (TimestampException $timestampException) {
                // the authority is likely down (or cannot be built): the next run tries again, the others go on
                $failures[] = $timestampException;
            }
        }

        return [$timestamped, $failures];
    }

    /**
     * Refuses to seal without signing key: anyone could write an unsigned seal.
     *
     * @throws \LogicException
     */
    public function assertCanSeal(): void
    {
        $signer = $this->configuration->getCheckpointSigner();
        if (!$signer instanceof CheckpointSigner || !$signer->canSign()) {
            throw new \LogicException('Sealing an audit table needs the "integrity_signing_key" option: an unsigned seal proves nothing.');
        }
    }

    /**
     * Seals the last entry of an audit table: a signed checkpoint of its id and hash. Returns null when the last
     * checkpoint of the table already seals it.
     *
     * @throws \LogicException             without signing key (anyone could write an unsigned seal), or while an
     *                                     adoption is in progress
     * @throws CheckpointDispatchException when a listener of CheckpointCreatedEvent fails: the checkpoint is stored
     */
    public function seal(string $auditTable): ?Checkpoint
    {
        $this->assertCanSeal();

        return $this->write($auditTable, function (Connection $connection, string $head, ?Checkpoint $last) use ($auditTable): ?Checkpoint {
            $entry = $connection->createQueryBuilder()
                ->select('id', 'hash')
                ->from($auditTable)
                ->where('hash IS NOT NULL')
                ->orderBy('id', 'DESC')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative()
            ;
            $entryId = false === $entry ? null : (int) $entry['id']; // @phpstan-ignore cast.int
            $entryHash = false === $entry ? $head : mb_trim((string) $entry['hash']); // @phpstan-ignore cast.string

            if ($last instanceof Checkpoint && CheckpointKind::Seal === $last->kind && $last->entryId === $entryId && $last->entryHash === $entryHash) {
                return null;
            }

            return new Checkpoint($auditTable, CheckpointKind::Seal, $entryId, $entryHash, $last?->hash(), $this->now());
        });
    }

    /**
     * Records that an entry was redacted (e.g. personal data erased): a checkpoint of its hash as written and of the
     * hash of its content now, so that the verification tells this change from a tampering. The chain is not rewritten.
     *
     * @throws InvalidArgumentException    when the entry does not exist or is not chained
     * @throws \LogicException             while an adoption is in progress
     * @throws CheckpointDispatchException when a listener of CheckpointCreatedEvent fails: the checkpoint is stored
     */
    public function recordRedaction(string $auditTable, int $entryId): Checkpoint
    {
        $checkpoint = $this->write($auditTable, function (Connection $connection, string $head, ?Checkpoint $last) use ($auditTable, $entryId): Checkpoint {
            // every column: the legacy ones, which Entry::fromArray() reads, are hashed when they hold a value
            $entry = $connection->createQueryBuilder()
                ->select('*')
                ->from($auditTable)
                ->where('id = :id')
                ->setParameter('id', $entryId, ParameterType::INTEGER)
                ->executeQuery()
                ->fetchAssociative()
            ;
            $hash = \is_string($entry['hash'] ?? null) ? mb_trim($entry['hash']) : '';
            $previous = \is_string($entry['previous_hash'] ?? null) ? mb_trim($entry['previous_hash']) : '';
            if (false === $entry || !EntryHasher::isHash($hash) || !EntryHasher::isHash($previous)) {
                throw new InvalidArgumentException(\sprintf('Entry #%d of "%s" does not exist or is not chained.', $entryId, $auditTable));
            }

            return new Checkpoint($auditTable, CheckpointKind::Redaction, $entryId, $hash, $last?->hash(), $this->now(), [
                'redacted_hash' => EntryHasher::hash($entry, $previous),
            ]);
        });
        \assert($checkpoint instanceof Checkpoint);

        return $checkpoint;
    }

    /**
     * Deletes the start of the chain of an audit table up to the first entry not matched by $condition (an SQL
     * condition, its parameters in $parameters), so that the chain stays whole, and records it with a prune
     * checkpoint. Returns the number of deleted entries and the statements, parameters inlined.
     *
     * @internal used by RetentionPruner
     *
     * @param array<string, int|string> $parameters
     *
     * @return array{int, list<string>}
     *
     * @throws \LogicException             while an adoption is in progress
     * @throws CheckpointDispatchException when a listener of CheckpointCreatedEvent fails: the checkpoint is stored, the
     *                                     entries deleted (the statements run are in the exception)
     */
    public function prunePrefix(string $auditTable, string $condition, array $parameters, bool $dryRun = false): array
    {
        $connection = $this->connection($auditTable);

        // every entry of the prefix matches the condition: the whole table when none is kept
        /** @return array{?int, string, array<string, int>} the first entry kept, the WHERE clause of the prefix and its parameters */
        $prefix = static function (Connection $connection) use ($auditTable, $condition, $parameters): array {
            $firstKept = $connection->fetchOne(\sprintf('SELECT MIN(id) FROM %s WHERE CASE WHEN %s THEN 0 ELSE 1 END = 1', $auditTable, $condition), $parameters);
            $firstKept = is_numeric($firstKept) ? (int) $firstKept : null;

            return null === $firstKept ? [null, '', []] : [$firstKept, ' WHERE id < :first_kept', ['first_kept' => $firstKept]];
        };

        /** @param array<string, int> $boundParameters */
        $readLastDeleted = static fn (Connection $connection, string $bound, array $boundParameters): array|false => $connection->fetchAssociative(
            $connection->getDatabasePlatform()->modifyLimitQuery(\sprintf('SELECT id, hash FROM %s%s ORDER BY id DESC', $auditTable, $bound), 1),
            $boundParameters,
        );

        if ($dryRun) {
            // the statement the real run would execute now, or its refusal
            if ($this->hasAdoptionInProgress($auditTable)) {
                throw self::adoptionInProgress($auditTable);
            }

            [, $bound, $boundParameters] = $prefix($connection);

            return [0, false === $readLastDeleted($connection, $bound, $boundParameters) ? [] : [$this->inline($connection, \sprintf('DELETE FROM %s%s', $auditTable, $bound), $boundParameters)]];
        }

        $result = [0, []];
        $build = function (Connection $connection, string $head, ?Checkpoint $last) use ($auditTable, $condition, $parameters, $prefix, $readLastDeleted, &$result): ?Checkpoint {
            [$firstKept, $bound, $boundParameters] = $prefix($connection);
            $lastDeleted = $readLastDeleted($connection, $bound, $boundParameters);
            if (false === $lastDeleted) {
                return null;
            }

            $sql = \sprintf('DELETE FROM %s%s', $auditTable, $bound);
            $deleted = (int) $connection->executeStatement($sql, $boundParameters);
            $result = [$deleted, [$this->inline($connection, $sql, $boundParameters)]];

            // entries written before the table was chained start no chain: deleting them alone needs no checkpoint
            $lastHash = \is_string($lastDeleted['hash'] ?? null) ? mb_trim($lastDeleted['hash']) : '';
            if (!EntryHasher::isHash($lastHash)) {
                return null;
            }

            return new Checkpoint($auditTable, CheckpointKind::Prune, $firstKept, $lastHash, $last?->hash(), $this->now(), [
                'deleted' => $deleted,
                'condition' => $this->inline($connection, $condition, $parameters),
            ]);
        };

        try {
            $this->write($auditTable, $build);
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            // committed: the entries are deleted
            throw $checkpointDispatchException->withStatements($result[1]);
        }

        return $result;
    }

    /**
     * Chains the entries written before the audit table was chained (see AuditAdopter).
     *
     * @return array{int, int} the number of old entries chained and of entries linked again after them (to chain and
     *                         to link again, with $dryRun)
     *
     * @throws \LogicException when the table cannot be adopted (it has checkpoints, its chain is broken…)
     */
    public function adopt(string $auditTable, int $batchSize = AuditAdopter::BATCH_SIZE, bool $dryRun = false): array
    {
        return new AuditAdopter($this->provider, $this->configuration)->adopt($this->connection($auditTable), $auditTable, $batchSize, $dryRun);
    }

    /**
     * Whether an adoption of the old entries of an audit table is in progress (see AuditAdopter): no checkpoint can be
     * written until it is finished or abandoned.
     */
    public function hasAdoptionInProgress(string $auditTable): bool
    {
        $adoption = $this->connection($auditTable)->fetchOne(\sprintf('SELECT adoption FROM %s WHERE audit_table = ?', $this->configuration->getChainTableName()), [$auditTable]);

        return null !== $adoption && false !== $adoption;
    }

    /**
     * Abandons the adoption in progress of an audit table (see AuditAdopter): the old entries it chained are unchained
     * again, by batches of $batchSize. Returns the number of entries unchained, null when no adoption is in progress.
     */
    public function abandonAdoption(string $auditTable, int $batchSize = AuditAdopter::BATCH_SIZE): ?int
    {
        return new AuditAdopter($this->provider, $this->configuration)->abandon($this->connection($auditTable), $auditTable, $batchSize);
    }

    /**
     * Every checkpoint of an audit table, in the order they were written.
     *
     * @return list<Checkpoint>
     */
    public function getCheckpoints(string $auditTable): array
    {
        $rows = $this->connection($auditTable)->createQueryBuilder()
            ->select('*')
            ->from($this->configuration->getCheckpointTableName())
            ->where('audit_table = :audit_table')
            ->setParameter('audit_table', $auditTable)
            ->orderBy('id', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        return \array_map(static fn (array $row): Checkpoint => Checkpoint::fromRow(array_change_key_case($row)), $rows);
    }

    /**
     * Stores the record of a verification of an audit table (see VerificationRecord), signed when the signing key is
     * configured, and returns it with its id. A verification from a seal keeps the start of the chain of the last
     * record, when that record found the table intact and its signature verifies (or without key to check it): after a
     * failed verification, or one during an adoption, nothing is sealed until a verification of the whole table passes.
     *
     * @param bool                $anchored   whether the checkpoints were compared with an anchored copy
     * @param ?\DateTimeImmutable $verifiedAt when the verification started (by default, the start of the report)
     *
     * @throws InvalidArgumentException when the table is not chained
     * @throws \LogicException          with verify keys but not the signing key: the readers that hold a key read the
     *                                  signed records only
     */
    public function recordVerification(IntegrityReport $report, bool $anchored = false, ?\DateTimeImmutable $verifiedAt = null): VerificationRecord
    {
        $connection = $this->connection($report->auditTable);
        $signer = $this->configuration->getCheckpointSigner();
        if ($signer instanceof CheckpointSigner && $signer->canVerify() && !$signer->canSign()) {
            throw new \LogicException('Recording a verification requires the integrity signing key when verify keys are configured: the readers that hold a key read the signed records only. Run the verification where the signing key is, or without recording it.');
        }

        // a verification from the last seal does not reach the start of the chain: the last record tells it, when trusted
        $previous = $report->fromSeal && null === $report->firstEntryId ? $this->lastVerification($connection, $report->auditTable, trusted: true) : null;
        $record = VerificationRecord::fromReport($report, $verifiedAt, $anchored, $previous);
        if ($signer instanceof CheckpointSigner && $signer->canSign()) {
            $record = $signer->sign($record);
        }

        $connection->insert($this->configuration->getVerificationTableName(), $record->toRow(), ['valid' => ParameterType::BOOLEAN, 'from_last_seal' => ParameterType::BOOLEAN, 'violation_count' => ParameterType::INTEGER]);
        $id = $connection->lastInsertId();

        return $record->withId(is_numeric($id) ? (int) $id : 0);
    }

    /**
     * The verification record that tells the state of an audit table, null when none was stored: the latest by the
     * date its verification started, or, when that one is a verification from the last seal that passed, the last
     * failure before it that no verification of the whole table cleared; of runs started in the same second, a failure wins (VerificationRecord::prevailsOver()). With a key (the signing key, or verify keys), only the signed records are read: a record
     * written without it, by someone who can write the database, is ignored. A record that cannot be read is skipped:
     * the one before it is read.
     *
     * @throws InvalidArgumentException when the table is not chained
     */
    public function getLastVerification(string $auditTable): ?VerificationRecord
    {
        return $this->lastVerification($this->connection($auditTable), $auditTable);
    }

    /**
     * What can be told of the integrity of an audit table without verifying it (see IntegrityStatus), for $entity:
     * its last verification record and the status of its signature, its last seal (whose signature must verify when
     * there are verify keys), the entries written since (up to IntegrityStatus::UNSEALED_COUNT_LIMIT + 1) and the
     * adoption in progress. Four queries (plus a savepoint on PostgreSQL in a transaction, a query by MORE_RECORDS_READ
     * records that cannot be read, and one after a verification from the last seal that passed, which reads the
     * failures and the verifications of the whole table before it: VerificationRecord::prevailsOver()).
     *
     * @throws InvalidArgumentException when the table is not chained
     * @throws DBALException            when a query fails (the verification table not created yet)
     */
    public function getIntegrityStatus(string $auditTable, string $entity): IntegrityStatus
    {
        return $this->integrityStatus($this->connection($auditTable), $auditTable, $entity);
    }

    /**
     * The integrity status of $entity, null when its audit table is not chained (see getIntegrityStatus()): the chained
     * tables are collected once.
     *
     * @throws InvalidArgumentException when two storages have a chained table of its name
     * @throws DBALException            when a query fails (the verification table not created yet)
     */
    public function getIntegrityStatusOf(string $entity): ?IntegrityStatus
    {
        [$tables, $clashes] = $this->collectChainedTables();
        foreach ($tables as $auditTable => [$connection, $entities]) {
            if (\in_array($entity, $entities, true)) {
                self::assertNoClash($clashes, [mb_strtolower($auditTable)]);

                return $this->integrityStatus($connection, $auditTable, $entity);
            }
        }

        return null;
    }

    /**
     * The integrity status of each of $entities whose audit table is chained, by entity (see getIntegrityStatus()):
     * the chained tables are collected once. A table whose status cannot be read (a failed query, tables of the same
     * name in two storages) is left out, so that it does not hide the others.
     *
     * @param list<string> $entities
     *
     * @return array<string, IntegrityStatus>
     */
    public function getIntegrityStatuses(array $entities): array
    {
        [$tables, $clashes] = $this->collectChainedTables();
        $statuses = [];
        foreach ($tables as $auditTable => [$connection, $tableEntities]) {
            $status = null;
            foreach (array_values(array_intersect($tableEntities, $entities)) as $entity) {
                try {
                    if (!$status instanceof IntegrityStatus) {
                        self::assertNoClash($clashes, [mb_strtolower($auditTable)]);
                        $status = $this->integrityStatus($connection, $auditTable, $entity);
                    }
                } catch (DBALException|InvalidArgumentException) {
                    continue 2;
                }

                // the entities of a table share its status (single table inheritance)
                $statuses[$entity] = $status->entity === $entity ? $status : new IntegrityStatus($entity, $status->auditTable, $status->lastVerification, $status->verificationSignature, $status->lastSeal, $status->unsealedEntries, $status->adoptionInProgress, $status->lastRunAt);
            }
        }

        return $statuses;
    }

    /**
     * Refuses a chained audit table that two storages both have (names compared without case), or any such table
     * without $auditTable: the integrity commands, the checkpoints and their anchored copy name a chained table by its
     * name alone. Called by the schema update and by each method that reads a table.
     *
     * @throws InvalidArgumentException
     */
    public function assertDistinctTableNames(?string $auditTable = null): void
    {
        [, $clashes] = $this->collectChainedTables();
        self::assertNoClash($clashes, null === $auditTable ? array_keys($clashes) : [mb_strtolower($auditTable)]);
    }

    /**
     * @throws InvalidArgumentException when the last seal cannot be read
     */
    private function integrityStatus(Connection $connection, string $auditTable, string $entity): IntegrityStatus
    {
        if (!$connection->isTransactionActive() || !$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return $this->readIntegrityStatus($connection, $auditTable, $entity);
        }

        // a failed query aborts the transaction on PostgreSQL: read in a savepoint, so that a failure leaves it usable
        // (not a nested transaction, whose level would stay raised if the savepoint failed in an aborted transaction)
        $connection->createSavepoint(self::STATUS_SAVEPOINT);

        try {
            $status = $this->readIntegrityStatus($connection, $auditTable, $entity);
        } catch (\Throwable $throwable) {
            try {
                $connection->rollbackSavepoint(self::STATUS_SAVEPOINT);
            } catch (DBALException) {
                // the connection is gone: the failure of the read tells it
            }

            throw $throwable;
        }

        $connection->releaseSavepoint(self::STATUS_SAVEPOINT);

        return $status;
    }

    private function readIntegrityStatus(Connection $connection, string $auditTable, string $entity): IntegrityStatus
    {
        $signer = $this->configuration->getCheckpointSigner();
        $verifier = $signer instanceof CheckpointSigner && $signer->canVerify() ? $signer : null;

        $record = $this->lastVerification($connection, $auditTable, lastRunAt: $lastRunAt);
        $signature = match (true) {
            !$record instanceof VerificationRecord => null,
            null === $record->signature, '' === $record->signature => SignatureStatus::Unsigned,
            $verifier instanceof CheckpointSigner => $verifier->verify($record),
            default => null,
        };

        $seal = $connection->createQueryBuilder()
            ->select('*')
            ->from($this->configuration->getCheckpointTableName())
            ->where('audit_table = :audit_table')
            ->andWhere('kind = :kind')
            ->andWhere('entry_id IS NOT NULL')
            ->setParameter('audit_table', $auditTable)
            ->setParameter('kind', CheckpointKind::Seal->value)
            ->orderBy('id', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative()
        ;

        try {
            $seal = false === $seal ? null : Checkpoint::fromRow(array_change_key_case($seal));
        } catch (InvalidArgumentException) {
            // a seal that cannot be read is no seal (the table keeps its state): audit:verify reports it
            $seal = null;
        }

        if ($seal instanceof Checkpoint && $verifier instanceof CheckpointSigner && SignatureStatus::Valid !== $verifier->verify($seal)) {
            // a seal that does not verify is no seal: audit:verify reports it
            $seal = null;
        }

        $unsealed = $connection->createQueryBuilder()
            ->select('id')
            ->from($auditTable)
            ->where('id > :after')
            ->setParameter('after', $seal->entryId ?? 0, ParameterType::INTEGER)
            ->setMaxResults(IntegrityStatus::UNSEALED_COUNT_LIMIT + 1)
        ;
        $count = $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM (%s) unsealed', $unsealed->getSQL()), $unsealed->getParameters(), $unsealed->getParameterTypes());
        $chain = $this->chainRow($connection, $auditTable);

        return new IntegrityStatus(
            $entity,
            $auditTable,
            $record,
            $signature,
            $seal,
            is_numeric($count) ? (int) $count : 0,
            false !== $chain && null !== $chain['adoption'],
            $lastRunAt,
        );
    }

    /**
     * The chained audit tables by name, and the names that two storages both have (lowercased, with a entity of
     * each).
     *
     * @return array{array<string, array{Connection, list<string>}>, array<string, array{string, string, string}>}
     */
    private function collectChainedTables(): array
    {
        $schemaManager = new SchemaManager($this->provider);
        $tables = [];
        $firsts = [];
        $clashes = [];
        foreach ($schemaManager->collectAuditableEntities() as $classes) {
            \assert(\is_array($classes));
            foreach (array_keys($classes) as $entity) {
                $entity = (string) $entity;
                $auditTable = $schemaManager->resolveAuditTableName($entity, $this->configuration);
                if (null === $auditTable || !$this->configuration->isChainedAuditTable($auditTable)) {
                    continue;
                }

                $connection = $this->provider->getStorageServiceForEntity($entity)->getEntityManager()->getConnection();
                // the checkpoints and their anchored copy compare the names without case
                $key = mb_strtolower($auditTable);
                if (isset($firsts[$key]) && $firsts[$key][0] !== $connection) {
                    $clashes[$key] ??= [$firsts[$key][1], $entity, $auditTable];
                }

                $firsts[$key] ??= [$connection, $entity];

                $tables[$auditTable] ??= [$connection, []];
                $tables[$auditTable][1][] = $entity;
            }
        }

        return [$tables, $clashes];
    }

    /**
     * @param array<string, array{string, string, string}> $clashes
     * @param list<string>                                 $keys    lowercased names
     *
     * @throws InvalidArgumentException
     */
    private static function assertNoClash(array $clashes, array $keys): void
    {
        foreach ($keys as $key) {
            if (isset($clashes[$key])) {
                throw new InvalidArgumentException(\sprintf('"%s" and "%s" have a chained audit table of the same name, "%s", in two storages: the integrity commands, the checkpoints and their anchored copy name a chained table by its name alone. Rename the table of one of them before turning integrity on.', $clashes[$key][0], $clashes[$key][1], $clashes[$key][2]));
            }
        }
    }

    /**
     * Whether the report has a violation that an adoption chaining, linking or unchaining entries during the
     * verification can cause.
     */
    private static function mayBeAnAdoptionRace(IntegrityReport $report): bool
    {
        return array_any($report->getViolations(), static fn (Violation $violation): bool => \in_array($violation->kind, [ViolationKind::BrokenLink, ViolationKind::HeadMismatch, ViolationKind::UnchainedEntry], true));
    }

    /**
     * The last record of the table, latest by the start of its verification, a record that cannot be read skipped
     * (read by LAST_RECORDS_READ, then by MORE_RECORDS_READ).
     *
     * @param bool $trusted null unless its signature verifies, when there are verify keys (its start is signed again by
     *                      the next record: a forged one would be kept); never an older one, which a newer failure hides,
     *                      except past the runs that could not read the table (unverifiable only); read on the primary,
     *                      which a replica may lag behind
     */
    private function lastVerification(Connection $connection, string $auditTable, bool $trusted = false, ?\DateTimeImmutable &$lastRunAt = null): ?VerificationRecord
    {
        if ($trusted && $connection instanceof PrimaryReadReplicaConnection) {
            $connection->ensureConnectedToPrimary();
        }

        $query = $connection->createQueryBuilder()
            ->select('*')
            ->from($this->configuration->getVerificationTableName())
            ->where('audit_table = :audit_table')
            ->setParameter('audit_table', $auditTable)
            // a record dated in the future (by a host whose clock is ahead) would hide every later run until that date
            ->andWhere('verified_at <= :latest')
            ->setParameter('latest', self::latestVerificationDate())
            ->orderBy('verified_at', 'DESC')
            ->addOrderBy('id', 'DESC')
        ;
        if ($this->configuration->getCheckpointSigner()?->canVerify()) {
            // with a key, only the signed records: one written without it, by someone who can write the database, would
            // be trusted otherwise
            $query->andWhere('signature IS NOT NULL')->andWhere("signature <> ''")->andWhere('key_id IS NOT NULL');
        }

        $signer = $this->configuration->getCheckpointSigner();
        $limit = self::LAST_RECORDS_READ;
        $after = null;
        $last = null;
        $confirmation = null;
        while (true) {
            $page = clone $query;
            if (null !== $after) {
                // after the last row read, by keyset: the rows written meanwhile do not move the pages
                $page->andWhere('verified_at < :after_verified_at OR (verified_at = :after_verified_at AND id < :after_id)')
                    ->setParameter('after_verified_at', $after[0])
                    ->setParameter('after_id', $after[1], ParameterType::INTEGER)
                ;
            }

            $rows = $page->setMaxResults($limit)->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $row = array_change_key_case($row);
                $after = [$row['verified_at'] ?? null, $row['id'] ?? null];

                try {
                    $record = VerificationRecord::fromRow($row);
                } catch (InvalidArgumentException) {
                    // written by hand: the one before it tells the last verification
                    continue;
                }

                // the start of the latest run recorded, whatever the record that tells the state (one whose signature does
                // not verify is that record too, untrusted)
                $lastRunAt ??= $record->verifiedAt;

                if ($last instanceof VerificationRecord) {
                    // back to the verification that tells whether the last one, which passed, cleared nothing (one from
                    // the last seal, then the verification of the whole table that confirms it; or one of the whole
                    // table started in the same second as a failure): a confirmation whose signature does not verify
                    // tells nothing, a failure takes its place whatever its signature (it only withholds the verified
                    // state)
                    $judge = $confirmation ?? $last;
                    $prevails = $judge->prevailsOver($record);
                    if (null === $prevails || ($prevails && $judge->fromLastSeal && $signer?->canVerify() && SignatureStatus::Valid !== $signer->verify($record))) {
                        continue;
                    }

                    if (!$prevails) {
                        return $record;
                    }

                    if ($judge->fromLastSeal) {
                        // unless a run started in the same second as the confirmation found the table broken
                        $confirmation = $record;

                        continue;
                    }

                    return $last;
                }

                if ($trusted && $signer?->canVerify() && SignatureStatus::Valid !== $signer->verify($record)) {
                    return null;
                }

                // a run that could not read the table tells nothing of its chain: the one before it does
                if ($trusted && [ViolationKind::Unverifiable->value] === array_keys($record->violations)) {
                    continue;
                }

                if (!$record->valid) {
                    return $record;
                }

                $last = $record;
                // the next pages: the failures and the verifications of the whole table only
                $query->andWhere('valid = :no OR from_last_seal = :no')->setParameter('no', false, Types::BOOLEAN);
            }

            if (\count($rows) < $limit) {
                // no record before it that tells otherwise
                return $last;
            }

            $limit = self::MORE_RECORDS_READ;
        }
    }

    /**
     * @return array<string, mixed>|false
     */
    private function chainRow(Connection $connection, string $auditTable): array|false
    {
        return $connection->fetchAssociative(\sprintf('SELECT hash, adoption FROM %s WHERE audit_table = ?', $this->configuration->getChainTableName()), [$auditTable]);
    }

    /**
     * @param array<string, mixed>|false $chain
     * @param null|list<Checkpoint>      $anchored
     */
    private function verifyChain(Connection $connection, string $auditTable, array|false $chain, bool $fromLastSeal, ?array $anchored): IntegrityReport
    {
        $head = false === $chain ? null : $chain['hash'];
        $adoption = false !== $chain && is_numeric($chain['adoption']) ? (int) $chain['adoption'] : null;
        $checkpoints = $this->getCheckpoints($auditTable);

        $from = null;
        if ($fromLastSeal) {
            foreach (array_reverse($checkpoints) as $checkpoint) {
                if (CheckpointKind::Seal === $checkpoint->kind && null !== $checkpoint->entryId) {
                    $from = $checkpoint;

                    break;
                }
            }
        }

        $report = new ChainVerifier($this->configuration->getCheckpointSigner(), $this->configuration->getTimestampVerifier())->verify(
            $auditTable,
            $this->entries($connection, $auditTable, $from instanceof Checkpoint ? (int) $from->entryId : 0),
            $checkpoints,
            \is_string($head) ? $head : null,
            $from,
            $anchored,
            $adoption,
        );
        if (null !== $adoption) {
            $report->add(new Violation(ViolationKind::AdoptionInProgress, 'An adoption of the old entries is in progress (audit:integrity:adopt): until it is finished, those not chained yet are counted as written before integrity was enabled, and the entries chained since are verified as a chain of their own.'));
        }

        return $report;
    }

    /**
     * The refusal of a checkpoint (or of its dry run) while an adoption of the old entries of the table is in progress.
     */
    private static function adoptionInProgress(string $auditTable): \LogicException
    {
        return new \LogicException(\sprintf('An adoption of the old entries of "%s" is in progress: run audit:integrity:adopt again to finish it, then write its checkpoints.', $auditTable));
    }

    /**
     * Runs $build with the chain head of the table locked, signs and stores the checkpoint it returns, and dispatches
     * CheckpointCreatedEvent once committed.
     *
     * @param callable(Connection, string, ?Checkpoint): ?Checkpoint $build receives the head and the last checkpoint
     *
     * @throws InvalidArgumentException    when $build refuses
     * @throws \LogicException             while an adoption of the old entries of the table is in progress
     * @throws CheckpointDispatchException when a listener fails: the checkpoint is stored
     */
    private function write(string $auditTable, callable $build): ?Checkpoint
    {
        $connection = $this->connection($auditTable);
        $checkpoint = $connection->transactional(function (Connection $connection) use ($auditTable, $build): ?Checkpoint {
            $chainHeads = $this->provider->newChainHeads();
            $chainHeads->lock($connection, [$auditTable]);
            $row = $connection->fetchAssociative(\sprintf('SELECT hash, adoption FROM %s WHERE audit_table = ?', $this->configuration->getChainTableName()), [$auditTable]);
            \assert(\is_array($row) && \is_string($row['hash']));
            $head = $row['hash'];
            // the hashes an adoption is rewriting: a checkpoint would name hashes about to change
            if (null !== $row['adoption']) {
                throw self::adoptionInProgress($auditTable);
            }

            $checkpoints = $this->getCheckpoints($auditTable);
            $last = [] === $checkpoints ? null : $checkpoints[array_key_last($checkpoints)];
            $checkpoint = $build($connection, mb_trim($head), $last);
            if (!$checkpoint instanceof Checkpoint) {
                return null;
            }

            $signer = $this->configuration->getCheckpointSigner();
            if ($signer instanceof CheckpointSigner && $signer->canSign()) {
                $checkpoint = $signer->sign($checkpoint);
            }

            $connection->insert($this->configuration->getCheckpointTableName(), $checkpoint->toRow());
            $id = $connection->lastInsertId();

            return $checkpoint->withId(is_numeric($id) ? (int) $id : 0);
        });

        if ($checkpoint instanceof Checkpoint) {
            try {
                $this->provider->getAuditor()->getEventDispatcher()->dispatch(new CheckpointCreatedEvent($checkpoint));
            } catch (\Throwable $throwable) {
                throw new CheckpointDispatchException($checkpoint, $throwable);
            }
        }

        return $checkpoint;
    }

    /**
     * Stores a timestamp of $authority with the checkpoint, whatever another process adds meanwhile: the column is
     * replaced only if it still holds what was read (compared as stored, not as this version would write it).
     *
     * @throws TimestampException
     */
    private function addTimestamp(Connection $connection, Checkpoint $checkpoint, TimestampAuthorityInterface $authority): Checkpoint
    {
        $timestamp = $authority->timestamp($checkpoint->hash());
        $table = $this->configuration->getCheckpointTableName();

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $row = $connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE id = ?', $table), [$checkpoint->id], [ParameterType::INTEGER]);
            if (false === $row) {
                throw new TimestampException(\sprintf('Checkpoint #%s disappeared while it was timestamped.', $checkpoint->id ?? '?'));
            }

            $row = array_change_key_case($row);
            $stored = Checkpoint::fromRow($row);
            if ($stored->hash() !== $checkpoint->hash()) {
                // the token covers the checkpoint as it was read: it would not prove the one stored now
                throw new TimestampException(\sprintf('Checkpoint #%s was changed while it was timestamped: run audit:verify.', $checkpoint->id ?? '?'));
            }

            if ($stored->isTimestampedBy($authority->getName())) {
                // another process timestamped it with this authority meanwhile
                return $stored;
            }

            $current = $row['timestamps'] ?? null;
            $updated = $stored->withTimestamp($timestamp);
            $changed = \is_string($current)
                ? $connection->executeStatement(\sprintf('UPDATE %s SET timestamps = ? WHERE id = ? AND timestamps = ?', $table), [$updated->timestampsColumn(), $checkpoint->id, $current], [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING])
                : $connection->executeStatement(\sprintf('UPDATE %s SET timestamps = ? WHERE id = ? AND timestamps IS NULL', $table), [$updated->timestampsColumn(), $checkpoint->id], [ParameterType::STRING, ParameterType::INTEGER]);
            if (1 === (int) $changed) {
                return $updated;
            }

            // another process changed the column between the read and the update: read it again
        }

        throw new TimestampException(\sprintf('Checkpoint #%s could not be updated with its timestamp.', $checkpoint->id ?? '?'));
    }

    /**
     * Entries of an audit table after $afterId, in id order, by pages.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function entries(Connection $connection, string $auditTable, int $afterId): \Generator
    {
        do {
            // every column: the legacy ones, which Entry::fromArray() reads, are hashed when they hold a value
            $rows = $connection->createQueryBuilder()
                ->select('*')
                ->from($auditTable)
                ->where('id > :after')
                ->setParameter('after', $afterId, ParameterType::INTEGER)
                ->orderBy('id', 'ASC')
                ->setMaxResults(self::PAGE_SIZE)
                ->executeQuery()
                ->fetchAllAssociative()
            ;

            foreach ($rows as $row) {
                $row = array_change_key_case($row);
                $afterId = (int) $row['id']; // @phpstan-ignore cast.int

                yield $row;
            }
        } while (self::PAGE_SIZE === \count($rows));
    }

    /**
     * The latest date of a verification record that is read: now, give or take the clock skew between the hosts.
     */
    private static function latestVerificationDate(): string
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(\sprintf('+%d seconds', ChainVerifier::CLOCK_SKEW))->format('Y-m-d H:i:s');
    }

    private function connection(string $auditTable): Connection
    {
        [$tables, $clashes] = $this->collectChainedTables();
        if (!isset($tables[$auditTable])) {
            throw new InvalidArgumentException(\sprintf('"%s" is not a chained audit table.', $auditTable));
        }

        self::assertNoClash($clashes, [mb_strtolower($auditTable)]);

        return $tables[$auditTable][0];
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function inline(Connection $connection, string $sql, array $parameters): string
    {
        foreach ($parameters as $name => $value) {
            $literal = \is_int($value) ? (string) $value : $connection->quote($value);
            $sql = (string) preg_replace('/:'.preg_quote($name, '/').'\b/', $literal, $sql);
        }

        return $sql;
    }
}
