<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Doctrine\Auditing\Snapshot\Snapshotter;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Retention\RetentionPruner;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Fixtures\Provider\StorageNoAuditProvider;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\HookedStatement;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\FakeTimestampAuthority;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

/**
 * Chained audit tables of the Doctrine provider, end to end: entries written by flushes, verified, sealed, pruned and
 * redacted.
 *
 * @internal
 */
#[Small]
final class IntegrityManagerTest extends TestCase
{
    use SchemaSetupTrait;

    private static ?KeyPair $keyPair = null;

    /**
     * @var array<string, mixed>
     */
    private array $options = ['integrity' => true];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $entityOptions = [];

    #[DataProvider('provideFlushedEntriesFormIntactChainsCases')]
    public function testFlushedEntriesFormIntactChains(int|string $batchSize): void
    {
        $this->rebuild(['batch_size' => $batchSize]);
        $this->writeBlog();

        foreach ([Author::class, Post::class, Comment::class, Tag::class] as $entity) {
            $report = $this->verify($entity);
            $this->assertTrue($report->isValid(), $entity.': '.json_encode($report->toArray()));
            $this->assertGreaterThan(0, $report->entries);
            $this->assertSame($this->head($entity), $report->lastHash);
        }
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function provideFlushedEntriesFormIntactChainsCases(): iterable
    {
        yield 'one INSERT per entry' => [0];

        yield 'multi-row INSERT' => [2];

        yield 'auto' => ['auto'];
    }

    public function testEveryChainedEntryIsLinkedToTheOneBeforeIt(): void
    {
        $this->writeBlog();

        $previous = EntryHasher::GENESIS;
        foreach ($this->rows(Author::class) as $row) {
            $this->assertSame($previous, $row['previous_hash']);
            $this->assertSame(EntryHasher::hash($row, $previous), $row['hash']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', mb_substr((string) $row['created_at'], 0, 19));
            $previous = $row['hash'];
        }

        $this->assertNotSame(EntryHasher::GENESIS, $previous);
    }

    public function testChainedEntriesAreStoredToTheSecond(): void
    {
        $this->writeBlog();

        foreach ($this->rows(Post::class) as $row) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.0+)?$/', (string) $row['created_at']);
        }
    }

    public function testAModifiedEntryIsFound(): void
    {
        $this->writeBlog();
        $row = $this->rows(Author::class)[1];
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET blame_id = ? WHERE id = ?', $this->auditTable(Author::class)), ['42', $row['id']]);

        $this->assertFindings([[ViolationKind::ModifiedEntry, (int) $row['id']]], $this->verify(Author::class));
    }

    public function testADeletedEntryIsFound(): void
    {
        $this->writeBlog();
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id = ?', $this->auditTable(Author::class)), [$rows[1]['id']]);

        $this->assertFindings([[ViolationKind::BrokenLink, (int) $rows[2]['id']]], $this->verify(Author::class));
    }

    public function testDeletedLastEntriesAreFoundByTheHead(): void
    {
        $this->writeBlog();
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id = ?', $this->auditTable(Author::class)), [$rows[array_key_last($rows)]['id']]);

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], $this->verify(Author::class));
    }

    public function testEntriesWrittenBeforeTheTableWasChainedAreANotice(): void
    {
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->entriesBeforeActivation);
        $this->assertSame([ViolationKind::EntriesBeforeActivation], \array_map(static fn (Violation $notice): ViolationKind => $notice->kind, $report->getNotices()));
    }

    public function testAnEntryDispatchedOutsideOfACommitIsChained(): void
    {
        $this->dispatchEntry(Author::class, '1', 'P1D');
        $this->dispatchEntry(Author::class, '2', 'PT1H');
        $this->assertFalse($this->connection()->isTransactionActive());

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->entries);
    }

    public function testTheDateOfAnEntryDispatchedByHandIsStoredToTheSecond(): void
    {
        $this->dispatchEntry(Author::class, '1', 'PT1M', 'Y-m-d H:i:s.700000');

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $this->rows(Author::class)[0]['created_at']);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnEntryDispatchedInsideATransactionIsChained(): void
    {
        $this->connection()->transactional(function (): void {
            $this->dispatchEntry(Author::class, '1', 'P1D');
            $this->dispatchEntry(Author::class, '2', 'PT1H');
        });

        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testTablesOfEntitiesNotChainedHaveNoHashColumns(): void
    {
        $this->entityOptions = [Tag::class => ['integrity' => false]];
        $this->rebuild();
        $this->writeBlog();

        $columns = $this->columns(Tag::class);
        $this->assertNotContains('hash', $columns);
        $this->assertContains('hash', $this->columns(Post::class));
        $this->assertSame([], $this->connection()->fetchFirstColumn(\sprintf('SELECT audit_table FROM %s WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$this->auditTable(Tag::class)]));
        $this->assertArrayNotHasKey($this->auditTable(Tag::class), new IntegrityManager($this->provider)->getChainedTables());
    }

    public function testAnEntityCanBeChainedAlone(): void
    {
        $this->options = [];
        $this->entityOptions = [Post::class => ['integrity' => true]];
        $this->rebuild();
        $this->writeBlog();

        $this->assertSame([$this->auditTable(Post::class)], array_keys(new IntegrityManager($this->provider)->getChainedTables()));
        $this->assertNotContains('hash', $this->columns(Author::class));
        $this->assertTrue($this->verify(Post::class)->isValid());
    }

    public function testTheSchemaOfChainedTablesIsStable(): void
    {
        $this->assertSame([], array_merge(...array_values(new SchemaManager($this->provider)->getUpdateAuditSchemaSql())));

        $entityManager = $this->entityManager();
        $sqls = new SchemaTool($entityManager)->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());
        $this->assertSame([], array_values(array_filter($sqls, static fn (string $sql): bool => str_contains($sql, 'audit'))));
    }

    public function testTurningTheIntegrityOfAChainedTableOffIsRefused(): void
    {
        $this->writeBlog();
        $this->options = [];
        $this->rebuild(keepSchema: true);

        try {
            new SchemaManager($this->provider)->getUpdateAuditSchemaSql();
            $this->fail('The schema update should have been refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('is chained, but its "integrity" option is off', $exception->getMessage());
            $this->assertStringContainsString('its rows of "audit_verification"', $exception->getMessage());
        }

        $this->assertContains('hash', $this->columns(Author::class));
    }

    public function testTheDoctrineSchemaToolsDoNotDropTheChainOfATableTurnedOff(): void
    {
        $this->writeBlog();
        $this->options = [];
        $this->rebuild(keepSchema: true);
        $entityManager = $this->entityManager();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is chained, but its "integrity" option is off');

        new SchemaTool($entityManager)->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());
    }

    public function testEntitiesSharingAnAuditTableMustAgree(): void
    {
        $this->entityOptions = [Car::class => ['integrity' => false]];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('share the audit table');

        $this->rebuild();
    }

    public function testAnEntryThatCannotBeWrittenLeavesTheChainAsItWas(): void
    {
        $this->rebuild(['batch_size' => 0]);
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The INSERT is refused by an SQLite trigger.');
        }

        // another storage provider stores the entry: the failure of this one is ignored
        $this->provider->getAuditor()->registerProvider(new StorageNoAuditProvider());
        $this->connection()->executeStatement(\sprintf(
            "CREATE TRIGGER refuse_john BEFORE INSERT ON %s WHEN NEW.diffs LIKE '%%John%%' BEGIN SELECT RAISE(ABORT, 'refused'); END",
            $this->auditTable(Author::class),
        ));

        $em = $this->entityManager();
        $em->persist(new Author()->setFullname('John')->setEmail('john@example.com'));
        $em->persist(new Author()->setFullname('Chuck')->setEmail('chuck@example.com'));
        $em->flush();

        $this->assertCount(1, $this->rows(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnInvalidConfigurationAtTheCommitDoesNotStopTheAuditing(): void
    {
        $em = $this->entityManager();
        $connection = $this->connection();
        $this->entityOptions = [Car::class => ['integrity' => false]];
        $this->configureEntities();

        $connection->beginTransaction();
        $em->persist(new Author()->setFullname('John')->setEmail('john@example.com'));
        $em->flush();

        try {
            $connection->commit();
            $this->fail('The commit should have been refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('share the audit table', $exception->getMessage());
        }

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        $em->clear();
        $this->entityOptions = [];
        $this->configureEntities();
        $em->persist(new Author()->setFullname('Chuck')->setEmail('chuck@example.com'));
        $em->flush();

        $this->assertSame(['Chuck'], \array_map(
            static fn (array $row): string => json_decode((string) $row['diffs'], true)['changes']['fullname']['new'],
            $this->rows(Author::class),
        ));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnInvalidIntegrityOptionIsRefused(): void
    {
        $this->entityOptions = [Post::class => ['integrity' => 'yes']];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"integrity" must be a boolean or null');

        $this->rebuild();
    }

    public function testSealingSignsTheLastEntry(): void
    {
        $this->writeBlog();
        $events = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use (&$events): void {
            $events[] = $event->checkpoint;
        });
        $manager = new IntegrityManager($this->provider);

        $checkpoint = $manager->seal($this->auditTable(Author::class));

        $rows = $this->rows(Author::class);
        $this->assertInstanceOf(Checkpoint::class, $checkpoint);
        $this->assertSame(CheckpointKind::Seal, $checkpoint->kind);
        $this->assertSame((int) $rows[array_key_last($rows)]['id'], $checkpoint->entryId);
        $this->assertSame($rows[array_key_last($rows)]['hash'], $checkpoint->entryHash);
        $this->assertNull($checkpoint->previousHash);
        $this->assertSame(KeyPair::keyId(self::keyPair()->publicKey), $checkpoint->keyId);
        $this->assertNotNull($checkpoint->id);
        $this->assertSame([$checkpoint], $events);
        $this->assertNull($manager->seal($this->auditTable(Author::class)), 'Nothing new to seal.');
        $stored = $manager->getCheckpoints($this->auditTable(Author::class));
        $this->assertCount(1, $stored);
        $this->assertSame([$checkpoint->id, $checkpoint->payload(), $checkpoint->signature, 'ed25519'], [$stored[0]->id, $stored[0]->payload(), $stored[0]->signature, $stored[0]->algorithm]);

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->checkpoints);
    }

    public function testAListenerThatFailsLeavesTheCheckpointStored(): void
    {
        $this->dispatchEntry(Author::class, '1', 'P1D');
        $failure = new \RuntimeException('Unreachable storage.');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function () use ($failure): never {
            throw $failure;
        });
        $manager = new IntegrityManager($this->provider);

        try {
            $manager->seal($this->auditTable(Author::class));
            $this->fail('The failure of the listener is reported.');
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            $this->assertSame($failure, $checkpointDispatchException->getPrevious());
            $stored = $manager->getCheckpoints($this->auditTable(Author::class));
            $this->assertCount(1, $stored);
            $this->assertSame($stored[0]->id, $checkpointDispatchException->checkpoint->id);
            $this->assertSame($stored[0]->payload(), $checkpointDispatchException->checkpoint->payload());
        }
    }

    public function testSealsAreChained(): void
    {
        $manager = new IntegrityManager($this->provider);
        $this->dispatchEntry(Author::class, '1', 'P1D');
        $first = $manager->seal($this->auditTable(Author::class));
        $this->dispatchEntry(Author::class, '2', 'PT1H');
        $second = $manager->seal($this->auditTable(Author::class));

        $this->assertInstanceOf(Checkpoint::class, $first);
        $this->assertInstanceOf(Checkpoint::class, $second);
        $this->assertSame($first->hash(), $second->previousHash);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnEmptyTableIsSealedAtTheStartOfItsChain(): void
    {
        $checkpoint = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));

        $this->assertInstanceOf(Checkpoint::class, $checkpoint);
        $this->assertNull($checkpoint->entryId);
        $this->assertSame(EntryHasher::GENESIS, $checkpoint->entryHash);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testSealingNeedsASigningKey(): void
    {
        $this->options = ['integrity' => true, 'integrity_signing_key' => null];
        $this->rebuild();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('integrity_signing_key');

        new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
    }

    public function testVerifyingFromTheLastSealReadsOnlyTheEntriesAfterIt(): void
    {
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $manager->seal($this->auditTable(Author::class));
        $sealed = $this->rows(Author::class);
        $this->dispatchEntry(Author::class, '9', 'PT1M');

        // an entry modified before the seal is not read again
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET blame_id = ? WHERE id = ?', $this->auditTable(Author::class)), ['42', $sealed[0]['id']]);

        $report = $manager->verify($this->auditTable(Author::class), true);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->entries);
        $this->assertFalse($manager->verify($this->auditTable(Author::class))->isValid());
    }

    public function testAModifiedSealedEntryIsFound(): void
    {
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);

        // the whole chain rewritten after the entry was modified, head included: only the seal tells
        $this->rewriteChain(Author::class, static fn (array $row): array => ['blame_id' => '42'] + $row);

        $this->assertFindings([[ViolationKind::CheckpointMismatch, $seal->entryId]], $this->verify(Author::class));
    }

    public function testACheckpointOfAnotherAlgorithmIsStoredWhole(): void
    {
        $this->writeBlog();
        $seal = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        // the size of a post-quantum signature (ML-DSA-65, base64 encoded)
        $signature = base64_encode(random_bytes(3_309));
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET algorithm = ?, signature = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), ['ml-dsa-65', $signature, $seal->id]);

        $stored = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertSame(['ml-dsa-65', $signature], [$stored[0]->algorithm, $stored[0]->signature]);
        $findings = \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getViolations());
        $this->assertSame([ViolationKind::UnsupportedAlgorithm], $findings);
    }

    public function testCheckpointsAreTimestampedOncePerAuthority(): void
    {
        $first = new FakeTimestampAuthority('first');
        $second = new FakeTimestampAuthority('second');
        $this->rebuild(['integrity_timestamp_authorities' => [$first, $second], 'integrity_signing_key' => self::keyPair()->secretKey], keepSchema: true);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $seal = $manager->seal($table);
        $this->assertInstanceOf(Checkpoint::class, $seal);

        [$timestamped, $failures] = $manager->timestamp($table);

        $this->assertSame([], $failures);
        $this->assertCount(2, $timestamped);
        $this->assertSame([$seal->hash()], $first->hashes);
        $this->assertSame([$seal->hash()], $second->hashes);
        $stored = $manager->getCheckpoints($table)[0];
        $this->assertSame(['first', 'second'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $stored->timestamps));
        $this->assertSame($seal->payload(), $stored->payload(), 'the signed payload is unchanged');

        // nothing left to timestamp
        $this->assertSame([[], []], $manager->timestamp($table));

        // verified: the fake timestamps are of a kind the verifier does not know
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertContains(ViolationKind::UnverifiedTimestamps, \array_map(static fn (Violation $notice): ViolationKind => $notice->kind, $report->getNotices()));
    }

    public function testAnAuthorityThatFailsDoesNotStopTheOthers(): void
    {
        $down = new FakeTimestampAuthority('down', fails: true);
        $up = new FakeTimestampAuthority('up');
        $this->rebuild(['integrity_timestamp_authorities' => [$down, $up], 'integrity_signing_key' => self::keyPair()->secretKey], keepSchema: true);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $manager->seal($table);

        [$timestamped, $failures] = $manager->timestamp($table);

        $this->assertCount(1, $timestamped);
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('down cannot be reached', $failures[0]->getMessage());

        // the authority is back: the next run timestamps what it missed
        $down->fails = false;
        [$timestamped, $failures] = $manager->timestamp($table);
        $this->assertCount(1, $timestamped);
        $this->assertSame([], $failures);
        $this->assertSame(['up', 'down'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($table)[0]->timestamps));
    }

    public function testATimestampAddedMeanwhileIsKept(): void
    {
        $authority = new FakeTimestampAuthority('mine');
        $this->rebuild(['integrity_timestamp_authorities' => [$authority], 'integrity_signing_key' => self::keyPair()->secretKey], keepSchema: true);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $seal = $manager->seal($table);
        $this->assertInstanceOf(Checkpoint::class, $seal);

        // another process adds its own timestamp after this one read the checkpoint
        $other = $seal->withTimestamp(new Timestamp('fake', 'theirs', 'dG9rZW4='));
        $this->writeTimestamps($seal, $other->timestampsColumn());
        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame(['theirs', 'mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($table)[0]->timestamps));
    }

    public function testOnlyTheCheckpointsThatVerifyAreTimestamped(): void
    {
        [$manager, $first, $authority] = $this->timestampedSeal();
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $second = $manager->seal($first->auditTable);
        $this->assertInstanceOf(Checkpoint::class, $second);
        // the first checkpoint modified, its signature no longer matches
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET signature = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), [base64_encode(random_bytes(64)), $first->id]);

        [$timestamped, $failures] = $manager->timestamp($first->auditTable);

        $this->assertSame([$second->id], \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $timestamped));
        $this->assertSame([$second->hash()], $authority->hashes);
        $this->assertSame([\sprintf('Checkpoint #%d is not timestamped: its signature does not verify. Run audit:verify.', $first->id)], \array_map(static fn (TimestampException $failure): string => $failure->getMessage(), $failures));
    }

    public function testWithoutAuthorityNoCheckpointIsReported(): void
    {
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET signature = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), [base64_encode(random_bytes(64)), $seal->id]);

        $this->assertSame([[], []], $manager->timestamp($seal->auditTable));
    }

    public function testACheckpointChangedWhileItIsTimestampedIsNotTimestamped(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET created_at = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), ['2001-01-01 00:00:00', $seal->id]);

        try {
            $this->addTimestamp($manager, $seal, $authority);
            $this->fail('A checkpoint changed since it was read is not timestamped.');
        } catch (TimestampException $timestampException) {
            $this->assertSame(\sprintf('Checkpoint #%d was changed while it was timestamped: run audit:verify.', $seal->id), $timestampException->getMessage());
        }

        $this->assertSame([], $manager->getCheckpoints($seal->auditTable)[0]->timestamps);
    }

    public function testAnAuthorityThatCannotBeBuiltDoesNotStopTheOthers(): void
    {
        $broken = new class implements TimestampAuthorityInterface {
            public function getName(): string
            {
                throw new TimestampException('The timestamp authority "broken" could not be built: no client.');
            }

            public function timestamp(string $hash): Timestamp
            {
                throw new \LogicException('Not called.');
            }
        };
        $up = new FakeTimestampAuthority('up');
        $this->rebuild(['integrity_timestamp_authorities' => [$broken, $up], 'integrity_signing_key' => self::keyPair()->secretKey], keepSchema: true);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);

        [$timestamped, $failures] = $manager->timestamp($seal->auditTable);

        $this->assertCount(1, $timestamped);
        $this->assertSame([$seal->hash()], $up->hashes);
        $this->assertSame(['The timestamp authority "broken" could not be built: no client.'], \array_map(static fn (TimestampException $failure): string => $failure->getMessage(), $failures));
    }

    public function testAnAuthorityThatFailsIsCalledOncePerRun(): void
    {
        $down = new FakeTimestampAuthority('down', fails: true);
        $this->rebuild(['integrity_timestamp_authorities' => [$down], 'integrity_signing_key' => self::keyPair()->secretKey], keepSchema: true);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $manager->seal($table);
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $manager->seal($table);

        [$timestamped, $failures] = $manager->timestamp($table);

        $this->assertSame([], $timestamped);
        $this->assertCount(1, $failures, 'an authority that is down is not called again for the next checkpoints');
    }

    public function testATimestampOfTheSameAuthorityAddedMeanwhileIsNotAddedTwice(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        // another run of the same authority timestamps the checkpoint first
        $this->writeTimestamps($seal, $seal->withTimestamp(new Timestamp('fake', 'mine', 'dG9rZW4='))->timestampsColumn());

        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame(['mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($seal->auditTable)[0]->timestamps));
    }

    public function testTimestampsWrittenInAnotherFormatAreKept(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        // the column as another version (or a tool) wrote it: readable, but not as this version writes it
        $this->writeTimestamps($seal, '[ { "type": "fake", "authority": "theirs", "token": "dG9rZW4=" } ]');

        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame(['theirs', 'mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($seal->auditTable)[0]->timestamps));
    }

    /**
     * @param ?list<string> $before
     */
    #[DataProvider('provideATimestampAddedByAnotherProcessBetweenTheReadAndTheUpdateIsKeptCases')]
    public function testATimestampAddedByAnotherProcessBetweenTheReadAndTheUpdateIsKept(?array $before): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        $read = $seal;
        foreach ($before ?? [] as $name) {
            $read = $read->withTimestamp(new Timestamp('fake', $name, 'dG9rZW4='));
        }

        $this->writeTimestamps($seal, null === $before ? null : $read->timestampsColumn());
        // another process timestamps the checkpoint once this one has read it
        $authority->whenNamed = fn () => $this->writeTimestamps($seal, $read->withTimestamp(new Timestamp('fake', 'theirs', 'dG9rZW4='))->timestampsColumn());

        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame([...$before ?? [], 'theirs', 'mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($seal->auditTable)[0]->timestamps));
    }

    /**
     * @return iterable<string, array{?list<string>}>
     */
    public static function provideATimestampAddedByAnotherProcessBetweenTheReadAndTheUpdateIsKeptCases(): iterable
    {
        yield 'no timestamp yet' => [null];

        yield 'a timestamp already' => [['first']];
    }

    public function testACheckpointDeletedWhileItIsTimestampedFails(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id = ?', $this->configuration()->getCheckpointTableName()), [$seal->id]);

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('disappeared');

        $this->addTimestamp($manager, $seal, $authority);
    }

    public function testATimestampIsGivenUpAfterAFewAttempts(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        [$manager, $seal, $authority] = $this->timestampedSeal();
        // every update is lost, as if another process changed the column each time
        $this->connection()->executeStatement(\sprintf('CREATE TRIGGER lost_update BEFORE UPDATE OF timestamps ON %s BEGIN SELECT RAISE(IGNORE); END', $this->configuration()->getCheckpointTableName()));

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('could not be updated');

        $this->addTimestamp($manager, $seal, $authority);
    }

    public function testTheTimestampsAreVerified(): void
    {
        [, $seal] = $this->timestampedSeal();
        // an RFC 3161 timestamp whose token is not one
        $this->writeTimestamps($seal, $seal->withTimestamp(new Timestamp(Timestamp::RFC3161, 'forged', base64_encode('not a token')))->timestampsColumn());

        $this->assertSame([ViolationKind::InvalidTimestamp], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getViolations()));
    }

    public function testTheAnchoredCopyFindsDeletedCheckpoints(): void
    {
        $path = sys_get_temp_dir().'/dh_auditor_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        touch($path);
        $log = new NdjsonCheckpointLog($path);
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use ($log): void {
            $log->publish($event->checkpoint);
        });

        try {
            $this->writeBlog();
            $manager = new IntegrityManager($this->provider);
            $table = $this->auditTable(Author::class);
            $manager->seal($table);
            $this->dispatchEntry(Author::class, '1', 'PT1S');
            $last = $manager->seal($table);
            $this->assertInstanceOf(Checkpoint::class, $last);

            $report = $manager->verify($table, anchored: $log->read());
            $this->assertTrue($report->isValid());
            $this->assertSame(2, $report->anchoredCheckpoints);

            // the last seal deleted, and its entry rewritten: the database alone cannot tell
            $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id = ?', $this->configuration()->getCheckpointTableName()), [$last->id]);
            $this->assertTrue($manager->verify($table)->isValid());
            $this->assertSame([[ViolationKind::AnchorMismatch, null]], \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->entryId], $manager->verify($table, anchored: $log->read())->getViolations()));
        } finally {
            @unlink($path);
        }
    }

    public function testAdoptionChainsTheOldEntriesBeforeTheChain(): void
    {
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $chained = $this->verify(Author::class)->entries;
        $this->assertSame(3, $this->verify(Author::class)->entriesBeforeActivation);

        $this->assertSame([3, $chained], $manager->adopt($table, 2, dryRun: true));
        $this->assertSame(3, $this->verify(Author::class)->entriesBeforeActivation, 'a dry run changes nothing');

        $this->assertSame([3, $chained], $manager->adopt($table, 2));

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame([], $report->getNotices());
        $this->assertSame(0, $report->entriesBeforeActivation);
        $this->assertSame(3 + $chained, $report->entries);
        $this->assertSame($this->head(Author::class), $report->lastHash);

        // one chain from the first entry of the table
        $previous = EntryHasher::GENESIS;
        foreach ($this->rows(Author::class) as $row) {
            $this->assertSame($previous, $row['previous_hash']);
            $previous = $row['hash'];
        }

        // nothing left, and the chain goes on
        $this->assertSame([0, 0], $manager->adopt($table));
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAdoptionOfOldEntriesAlone(): void
    {
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $manager = new IntegrityManager($this->provider);

        $this->assertSame([2, 0], $manager->adopt($this->auditTable(Author::class)));

        $rows = $this->rows(Author::class);
        $this->assertSame($rows[1]['hash'], $this->head(Author::class));
        $this->writeBlog();
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(0, $report->entriesBeforeActivation);
    }

    #[DataProvider('provideAnInterruptedAdoptionGoesOnCases')]
    public function testAnInterruptedAdoptionGoesOn(int $chainedBefore): void
    {
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $chained = $this->verify(Author::class)->entries;

        // the first batches of an interrupted run, which recorded the adoption first
        $oldRows = \array_slice($this->rows(Author::class), 0, 3);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$oldRows[2]['id'], $this->auditTable(Author::class)]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($this->rows(Author::class), 0, $chainedBefore) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $this->auditTable(Author::class)), [$hash, $previous, $row['id']]);
            $previous = $hash;
        }

        // meanwhile, the old entries chained so far and the entries chained since the activation are verified
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame([3 - $chainedBefore, $chainedBefore + $chained], [$report->entriesBeforeActivation, $report->entries]);
        $this->assertContains(ViolationKind::AdoptionInProgress, \array_map(static fn (Violation $notice): ViolationKind => $notice->kind, $report->getNotices()));

        $this->assertSame([3 - $chainedBefore, $chained], new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class)));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame(3 + $chained, $report->entries);
    }

    public function testAVerificationDuringWhichAnAdoptionRunsIsRunAgain(): void
    {
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $manager = new IntegrityManager($this->provider);
        $pdo = $this->nativeConnection();
        $walks = 0;

        // another process adopts the old entries once the head is read: the entries read no longer end with it
        HookedStatement::attach($pdo, '/^SELECT \* FROM '.$table.' WHERE id > /i', static function () use (&$walks, $manager, $pdo, $table): void {
            if (1 === ++$walks) {
                HookedStatement::detach($pdo);

                try {
                    $manager->adopt($table);
                } finally {
                    HookedStatement::attach($pdo, '/^SELECT \* FROM '.$table.' WHERE id > /i', static function () use (&$walks): void {
                        ++$walks;
                    });
                }
            }
        });

        try {
            $report = $manager->verify($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(0, $report->entriesBeforeActivation);
        $this->assertSame(\count($this->rows(Author::class)), $report->entries);
        $this->assertSame(2, $walks, 'Verified again once.');
    }

    /**
     * @param array<string, ?string> $change
     */
    #[DataProvider('provideAVerificationIsRunAgainOnlyForTheViolationsOfARaceCases')]
    public function testAVerificationIsRunAgainOnlyForTheViolationsOfARace(array $change, bool $again): void
    {
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $rows = $this->rows(Author::class);
        $head = $this->head(Author::class);
        $pdo = $this->nativeConnection();
        $connection = $this->connection();
        $jsonCast = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? '::jsonb' : '';
        $walks = 0;
        if (isset($change['previous_hash']) && 'link' === $change['previous_hash']) {
            // linked after another entry, with the hash that this link gives
            $change = ['previous_hash' => $rows[0]['previous_hash'], 'hash' => EntryHasher::hash($rows[1], (string) $rows[0]['previous_hash'])];
        }

        // the second entry changed while the head moves to the first one (a head that the entries read hold), then put back
        HookedStatement::attach($pdo, '/^SELECT \* FROM '.$table.' WHERE id > /i', static function () use (&$walks, $change, $rows, $head, $table, $chain, $connection, $jsonCast): void {
            $values = 1 === ++$walks ? $change : array_intersect_key($rows[1], $change);
            $connection->executeStatement(
                \sprintf('UPDATE %s SET %s WHERE id = ?', $table, implode(', ', \array_map(static fn (string $column): string => $column.' = ?'.('diffs' === $column ? $jsonCast : ''), array_keys($values)))),
                [...array_values($values), $rows[1]['id']],
            );
            $connection->executeStatement(\sprintf('UPDATE %s SET hash = ? WHERE audit_table = ?', $chain), [1 === $walks ? $rows[0]['hash'] : $head, $table]);
        });

        try {
            $report = new IntegrityManager($this->provider)->verify($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertSame($again ? 2 : 1, $walks);
        $this->assertSame($again, $report->isValid(), (string) json_encode($report->toArray()));
    }

    /**
     * @return iterable<string, array{array<string, ?string>, bool}>
     */
    public static function provideAVerificationIsRunAgainOnlyForTheViolationsOfARaceCases(): iterable
    {
        yield 'a broken link' => [['previous_hash' => 'link'], true];

        yield 'an unchained entry' => [['hash' => null, 'previous_hash' => null], true];

        yield 'a modified entry' => [['diffs' => '{}'], false];
    }

    public function testAVerificationIsRunAgainAFewTimesAtMost(): void
    {
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $manager = new IntegrityManager($this->provider);
        $pdo = $this->nativeConnection();
        $walks = 0;
        $connection = $this->connection();

        // a head that another process keeps moving: the verification fails each time
        $connection->executeStatement(\sprintf('UPDATE %s SET hash = ? WHERE audit_table = ?', $chain), [hash('sha256', 'forged'), $table]);
        HookedStatement::attach($pdo, '/^SELECT \* FROM '.$table.' WHERE id > /i', static function () use (&$walks, $table, $chain, $connection): void {
            ++$walks;
            $connection->executeStatement(\sprintf('UPDATE %s SET hash = ? WHERE audit_table = ?', $chain), [hash('sha256', (string) $walks), $table]);
        });

        try {
            $report = $manager->verify($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], $report);
        $this->assertSame(IntegrityManager::VERIFY_ATTEMPTS, $walks);

        // a violation under a head that does not move is reported at once, as one that a race cannot cause
        $walks = 0;
        HookedStatement::attach($pdo, '/^SELECT \* FROM '.$table.' WHERE id > /i', static function () use (&$walks): void {
            ++$walks;
        });

        try {
            $this->assertFindings([[ViolationKind::HeadMismatch, null]], $manager->verify($table));
            $this->assertSame(1, $walks);
        } finally {
            HookedStatement::detach($pdo);
        }
    }

    #[DataProvider('provideAnInterruptedAdoptionGoesOnCases')]
    public function testAnInterruptedAdoptionDoesNotGoOnAfterOldEntriesChangedMeanwhile(int $chainedBefore): void
    {
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$rows[2]['id'], $table]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($rows, 0, $chainedBefore) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $table), [$hash, $previous, $row['id']]);
            $previous = $hash;
        }

        // the first old entry changed since it was chained
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET blame_id = ? WHERE id = ?', $table), ['666', $rows[0]['id']]);
        $hashes = array_column($this->rows(Author::class), 'hash', 'id');
        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($table, 1, $dryRun);
                $this->fail('The run must not go on after old entries changed meanwhile.');
            } catch (\LogicException $logicException) {
                $this->assertSame(\sprintf('The old entries of "%s" chained by the interrupted adoption were changed (at entry #%d): run audit:verify, then audit:integrity:adopt --abandon.', $table, $rows[0]['id']), $logicException->getMessage());
            }
        }

        $this->assertSame((int) $rows[2]['id'], $this->adoption(Author::class));
        $this->assertSame($hashes, array_column($this->rows(Author::class), 'hash', 'id'), 'nothing is written');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideAnInterruptedAdoptionGoesOnCases(): iterable
    {
        yield 'during the old entries' => [1];

        yield 'before linking the chain again' => [3];
    }

    public function testAdoptionIsRefusedOnceATableHasACheckpoint(): void
    {
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $manager->seal($this->auditTable(Author::class));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has checkpoints');

        $manager->adopt($this->auditTable(Author::class));
    }

    public function testAdoptionRefusesABrokenChain(): void
    {
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET blame_id = ? WHERE id = ?', $this->auditTable(Author::class)), ['666', $rows[2]['id']]);

        try {
            new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
            $this->fail('A broken chain must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('is broken at entry #'.$rows[2]['id'], $logicException->getMessage());
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
    }

    public function testAdoptionRefusesEntriesUnchainedAfterTheChainStarted(): void
    {
        $this->writeBlog();
        $this->insertUnchainedEntry(Author::class);

        try {
            new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
            $this->fail('An entry written around the chain must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('are not chained', $logicException->getMessage());
        }

        $rows = $this->rows(Author::class);
        $this->assertNull($rows[array_key_last($rows)]['hash'], 'nothing is written');

        // and with entries chained after it
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $this->expectException(\LogicException::class);

        new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
    }

    public function testAdoptionRefusesOldEntriesOnBothSidesOfTheChain(): void
    {
        // integrity turned off for a while: unchained entries before and after chained ones, then the chain goes on
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->writeBlog();
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->dispatchEntry(Author::class, '1', 'PT1S');

        try {
            new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
            $this->fail('Entries written around the chain must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('are not chained', $logicException->getMessage());
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
    }

    public function testAdoptionRefusesAChainThatDoesNotEndWithItsHead(): void
    {
        // the last entry of the chain deleted: the entries left are a chain, which the head does not end
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE id = ?', $this->auditTable(Author::class)), [$rows[array_key_last($rows)]['id']]);

        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class), dryRun: $dryRun);
                $this->fail('A chain that does not end with its head must be refused.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('does not end with the hash of its head', $logicException->getMessage());
            }
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
    }

    public function testAdoptionStopsWhenAnotherProcessChainsTheSameEntries(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        [$first, $second] = $this->rows(Author::class);
        $table = $this->auditTable(Author::class);
        // once the first entry is chained, another run chains the second one
        $this->connection()->executeStatement(\sprintf(
            "CREATE TRIGGER other_adoption AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN UPDATE %s SET hash = '%s', previous_hash = NEW.hash WHERE id = %d; END",
            $table,
            $first['id'],
            $table,
            str_repeat('f', 64),
            $second['id'],
        ));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('was chained by another process');

        new IntegrityManager($this->provider)->adopt($table);
    }

    public function testAdoptionRefusesAHeadMovedWhileTheOldEntriesWereChained(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        // no entry chained since the activation, but the head moves meanwhile (an entry written, then deleted)
        $this->insertUnchainedEntry(Author::class);
        [$old] = $this->rows(Author::class);
        $table = $this->auditTable(Author::class);
        $this->connection()->executeStatement(\sprintf(
            "CREATE TRIGGER moved_head AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN UPDATE %s SET hash = '%s' WHERE audit_table = '%s'; END",
            $table,
            $old['id'],
            $this->configuration()->getChainTableName(),
            str_repeat('f', 64),
            $table,
        ));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('names entries that are missing');

        new IntegrityManager($this->provider)->adopt($table);
    }

    public function testAnAdoptionInterruptedAfterTheOldEntriesMovesTheHead(): void
    {
        // every old entry chained by the interrupted run, nothing written since the activation: the head is still at
        // the genesis
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('INSERT INTO %s (audit_table, hash, adoption, updated_at) VALUES (?, ?, ?, ?)', $this->configuration()->getChainTableName()), [$table, EntryHasher::GENESIS, $rows[1]['id'], '2026-12-18 00:00:00']);
        $previous = EntryHasher::GENESIS;
        foreach ($rows as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $table), [$hash, $previous, $row['id']]);
            $previous = $hash;
        }

        $this->assertSame([0, 0], new IntegrityManager($this->provider)->adopt($table));
        $this->assertSame($previous, $this->head(Author::class));
        $this->assertNull($this->adoption(Author::class));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame([], $report->getNotices());
        $this->assertSame(2, $report->entries);
    }

    public function testCheckpointsAreRefusedWhileAnAdoptionIsInProgress(): void
    {
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$rows[0]['id'], $table]);
        $manager = new IntegrityManager($this->provider);

        $findings = \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getNotices());
        $this->assertContains(ViolationKind::AdoptionInProgress, $findings);

        foreach ([
            'seal' => static fn (): ?Checkpoint => $manager->seal($table),
            'redaction' => static fn (): Checkpoint => $manager->recordRedaction($table, (int) $rows[1]['id']),
        ] as $kind => $write) {
            try {
                $write();
                $this->fail(\sprintf('A %s must be refused while an adoption is in progress.', $kind));
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('An adoption of the old entries of "'.$table.'" is in progress', $logicException->getMessage());
            }
        }

        $this->assertSame([], $manager->getCheckpoints($table));

        // the adoption goes on, then the checkpoints are written
        $this->assertSame([1, \count($rows) - 1], $manager->adopt($table));
        $this->assertNotContains(ViolationKind::AdoptionInProgress, \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getNotices()));
        $this->assertInstanceOf(Checkpoint::class, $manager->seal($table));
    }

    public function testAnAdoptionIsRecordedBeforeTheOldEntriesAreChained(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The interruption is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        // the run stops once the first old entry is chained
        $this->connection()->executeStatement(\sprintf("CREATE TRIGGER interrupted AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN SELECT RAISE(ABORT, 'interrupted'); END", $table, $rows[1]['id']));

        try {
            new IntegrityManager($this->provider)->adopt($table, 1);
            $this->fail('The run must be interrupted.');
        } catch (Exception $exception) {
            $this->assertStringContainsString('interrupted', $exception->getMessage());
        }

        $this->assertSame((int) $rows[1]['id'], $this->adoption(Author::class));
        $this->assertNotNull($this->rows(Author::class)[0]['hash']);
        $this->assertSame(EntryHasher::GENESIS, $this->rows(Author::class)[0]['previous_hash']);

        $this->connection()->executeStatement('DROP TRIGGER interrupted');
        $this->assertSame([1, \count($rows) - 2], new IntegrityManager($this->provider)->adopt($table, 1));
        $this->assertTrue($this->verify(Author::class)->isValid());
        $this->assertNull($this->adoption(Author::class));
    }

    public function testTheChecksBeforeTheAdoptionStopAtTheHeadTheyRead(): void
    {
        // entries written after the head was read: the dry run checks the chain up to that head
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ? WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$rows[\count($rows) - 2]['hash'], $table]);

        $this->assertSame([1, \count($rows) - 2], new IntegrityManager($this->provider)->adopt($table, 1, dryRun: true));

        // under the lock, the head must end the chain
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not end with the hash of its head');

        new IntegrityManager($this->provider)->adopt($table, 1);
    }

    #[DataProvider('provideAMissingHeadIsRefusedBeforeTheAdoptionCases')]
    public function testAMissingHeadIsRefusedBeforeTheAdoption(bool $deleted): void
    {
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        if ($deleted) {
            $this->connection()->executeStatement(\sprintf('DELETE FROM %s WHERE audit_table = ?', $chain), [$table]);
        } else {
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ? WHERE audit_table = ?', $chain), [EntryHasher::GENESIS, $table]);
        }

        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($table, dryRun: $dryRun);
                $this->fail('A missing head must be refused.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('The chain head of "'.$table.'" is missing although entries are chained', $logicException->getMessage());
            }
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
        $this->assertNull($this->adoption(Author::class));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAMissingHeadIsRefusedBeforeTheAdoptionCases(): iterable
    {
        yield 'deleted' => [true];

        yield 'at the genesis' => [false];
    }

    public function testAnOldEntryThatCannotBeHashedIsRefusedBeforeTheAdoption(): void
    {
        if ($this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform || $this->connection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->markTestSkipped('A JSON column holds valid JSON only.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET extra_data = ? WHERE id = ?', $table), ['not json', $rows[1]['id']]);

        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($table, 1, $dryRun);
                $this->fail('An entry that cannot be hashed must be refused.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('Entry #'.$rows[1]['id'].' of "'.$table.'" cannot be hashed (The "extra_data" column', $logicException->getMessage());
            }
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
        $this->assertNull($this->adoption(Author::class));
    }

    public function testAnAdoptionFinishedWhileTheHeadWasLockedIsNotAbandoned(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $manager = new IntegrityManager($this->provider);
        $chain = $this->configuration()->getChainTableName();
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $chain), [$this->rows(Author::class)[0]['id'], $table]);
        // the head locked once the other run finished
        $this->connection()->executeStatement(\sprintf('CREATE TRIGGER finished AFTER UPDATE OF hash ON %s BEGIN UPDATE %s SET adoption = NULL; END', $chain, $chain));

        $this->assertNull($manager->abandonAdoption($table));
    }

    public function testAnAdoptionStartedByAnotherProcessIsNotRecordedAgain(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $before = $this->rows(Author::class);
        // the other process records its adoption while this one waits for the head
        $this->connection()->executeStatement(\sprintf('CREATE TRIGGER started AFTER UPDATE OF hash ON %s WHEN NEW.adoption IS NULL BEGIN UPDATE %s SET adoption = 1; END', $chain, $chain));

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->fail('An adoption started by another process must not be recorded again.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('An adoption of the old entries of "%s" was started by another process meanwhile: run the command again once it is finished.', $table), $logicException->getMessage());
        }

        $this->assertSame($before, $this->rows(Author::class), 'Nothing is chained.');
    }

    public function testAnAdoptionFinishedByAnotherProcessIsNotRecordedAgain(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        // the other process chains the old entries, links the others and clears its adoption while this one waits for
        // the head; the last old entry tells it (the first one left, read after it, may be none by then)
        $this->connection()->executeStatement(\sprintf("CREATE TRIGGER finished AFTER UPDATE OF hash ON %s WHEN NEW.adoption IS NULL BEGIN UPDATE %s SET hash = 'adopted' WHERE hash IS NULL AND id = (SELECT MAX(id) FROM %s WHERE hash IS NULL); END", $chain, $table, $table));

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->fail('An adoption finished by another process must not be recorded again.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('The old entries of "%s" were adopted by another process meanwhile: run audit:verify to check its chain.', $table), $logicException->getMessage());
        }

        $this->assertFalse(new IntegrityManager($this->provider)->hasAdoptionInProgress($table), 'Nothing is recorded.');
    }

    public function testAnAdoptionAbandonedByAnotherProcessStops(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $manager = new IntegrityManager($this->provider);
        $before = $this->rows(Author::class);
        $message = \sprintf('The adoption of the old entries of "%s" was abandoned or finished by another process: run audit:verify.', $table);

        // abandoned during the second batch: it is rolled back
        $this->connection()->executeStatement(\sprintf('CREATE TRIGGER abandoned AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN UPDATE %s SET adoption = NULL; END', $table, $before[1]['id'], $chain));

        try {
            $manager->adopt($table, 1);
            $this->fail('An adoption abandoned by another process must stop.');
        } catch (\LogicException $logicException) {
            $this->assertSame($message, $logicException->getMessage());
        }

        $this->assertNull($this->rows(Author::class)[1]['hash'], 'The batch is rolled back.');
        $this->assertNotNull($this->rows(Author::class)[0]['hash'], 'The batch before is chained.');
        $this->assertTrue($manager->hasAdoptionInProgress($table));
        $this->connection()->executeStatement('DROP TRIGGER abandoned');

        // abandoned once every old entry is chained, before the link
        $this->connection()->executeStatement(\sprintf('CREATE TRIGGER abandoned AFTER UPDATE OF hash ON %s WHEN NEW.adoption IS NOT NULL BEGIN UPDATE %s SET adoption = NULL; END', $chain, $chain));

        try {
            $manager->adopt($table, 1);
            $this->fail('An adoption abandoned by another process must not be linked.');
        } catch (\LogicException $logicException) {
            $this->assertSame($message, $logicException->getMessage());
        }

        $this->connection()->executeStatement('DROP TRIGGER abandoned');
        $this->assertTrue($manager->hasAdoptionInProgress($table), 'The link is rolled back.');
        $this->assertSame(2, $manager->abandonAdoption($table));
        $this->assertSame($before, $this->rows(Author::class));
    }

    public function testAnAdoptionInProgressIsAbandonedByBatchesFromTheLastOldEntryDown(): void
    {
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $before = $this->rows(Author::class);
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $manager = new IntegrityManager($this->provider);

        // the old entries chained by a run that could not link the others
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $chain), [$before[2]['id'], $table]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($before, 0, 3) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $table), [$hash, $previous, $row['id']]);
            $previous = $hash;
        }

        $chained = $this->rows(Author::class);

        // interrupted after its first batch: the last old entry is unchained, the others are still a chain from the genesis
        $pdo = $this->nativeConnection();
        $batches = 0;
        HookedStatement::attach($pdo, '/^SELECT id FROM '.$table.' /i', static function () use (&$batches): void {
            if (2 === ++$batches) {
                throw new \RuntimeException('interrupted');
            }
        });

        try {
            $manager->abandonAdoption($table, 1);
            $this->fail('The abandon must be interrupted.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringContainsString('interrupted', $runtimeException->getMessage());
        } finally {
            HookedStatement::detach($pdo);
        }

        $rows = $this->rows(Author::class);
        $this->assertSame([$chained[0], $chained[1], $before[2]], \array_slice($rows, 0, 3));
        $this->assertTrue($manager->hasAdoptionInProgress($table));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(1, $report->entriesBeforeActivation);

        // and it goes on when it runs again
        $this->assertSame(2, $manager->abandonAdoption($table, 1));
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertSame($before, $this->rows(Author::class));
        $this->assertNull($manager->abandonAdoption($table, 1));

        // in batches of any size
        $this->assertSame([3, \count($before) - 3], $manager->adopt($table, 2));
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $chain), [$before[2]['id'], $table]);
        // each batch unchained by a range of ids: its statement binds two values whatever the size of the batch
        $statements = [];
        HookedStatement::attach($pdo, '/^UPDATE '.$table.' SET hash = NULL/i', static function (string $sql) use (&$statements): void {
            $statements[] = mb_substr_count($sql, '?');
        });

        try {
            $this->assertSame(3, $manager->abandonAdoption($table, 2));
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertSame([2, 2], $statements);
        $this->assertCount(\count($before) - 3, array_filter($this->rows(Author::class), static fn (array $row): bool => null !== $row['hash']), 'The entries since the activation are left chained.');

        try {
            $manager->abandonAdoption($table, 0);
            $this->fail('A batch size of 0 must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertSame('The batch size must be at least 1.', $logicException->getMessage());
        }
    }

    #[DataProvider('provideAnAdoptionStopsOnceAnAbandonUnchainedItsEntriesCases')]
    public function testAnAdoptionStopsOnceAnAbandonUnchainedItsEntries(int $check, int $unchained): void
    {
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $before = $this->rows(Author::class);
        $connection = $this->connection();
        $pdo = $this->nativeConnection();
        $checks = 0;

        // an abandon by another process unchains the last old entry committed chained, the adoption still recorded
        HookedStatement::attach($pdo, '/^SELECT hash FROM '.$table.' WHERE id <= \? ORDER BY id DESC/i', static function () use (&$checks, $check, $unchained, $before, $table, $connection): void {
            if ($check === ++$checks) {
                $connection->executeStatement(\sprintf('UPDATE %s SET hash = NULL, previous_hash = NULL WHERE id = ?', $table), [$before[$unchained]['id']]);
            }
        });

        try {
            new IntegrityManager($this->provider)->adopt($table, 2);
            $this->fail('An adoption whose entries were unchained must stop.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('The old entries of "%s" chained by this adoption were unchained by another process (an abandon): run audit:verify.', $table), $logicException->getMessage());
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertSame($check, $checks);
        $rows = $this->rows(Author::class);
        $this->assertSame(1 === $unchained ? [false, false, true] : [false, false, false], \array_map(static fn (array $row): bool => null === $row['hash'], \array_slice($rows, 0, 3)), 'The batch, or the link, is rolled back.');
        $this->assertSame(\array_slice($before, 3), \array_slice($rows, 3));
    }

    /**
     * The abandon is committed by another connection once the batch, or the link, has read: a check that read the
     * snapshot of its transaction (MySQL and MariaDB in REPEATABLE READ) would miss it.
     */
    #[DataProvider('provideAnAdoptionStopsOnceAnAbandonUnchainedItsEntriesCases')]
    public function testAnAdoptionStopsOnceAnAbandonCommittedByAnotherConnectionUnchainedItsEntries(int $check, int $unchained): void
    {
        $connection = $this->connection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            $this->markTestSkipped('Another SQLite connection waits for the write lock of the batch.');
        }

        $isolation = $connection->getTransactionIsolation();
        if ($platform instanceof MariaDBPlatform) {
            // as chained tables need it there (in REPEATABLE READ, MariaDB refuses the locking read: error 1020)
            $connection->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);
        }

        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $before = $this->rows(Author::class);
        $other = DriverManager::getConnection($connection->getParams());
        $pdo = $this->nativeConnection();
        $checks = 0;

        HookedStatement::attach($pdo, '/^SELECT hash FROM '.$table.' WHERE id <= \? ORDER BY id DESC/i', static function () use (&$checks, $check, $unchained, $before, $table, $other): void {
            if ($check === ++$checks) {
                $other->executeStatement(\sprintf('UPDATE %s SET hash = NULL, previous_hash = NULL WHERE id = ?', $table), [$before[$unchained]['id']]);
            }
        });

        try {
            new IntegrityManager($this->provider)->adopt($table, 2);
            $this->fail('An adoption whose entries were unchained must stop.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('The old entries of "%s" chained by this adoption were unchained by another process (an abandon): run audit:verify.', $table), $logicException->getMessage());
        } finally {
            HookedStatement::detach($pdo);
            $other->close();
            $connection->setTransactionIsolation($isolation);
        }

        $this->assertSame($check, $checks);
        $rows = $this->rows(Author::class);
        // the entry unchained by the other connection stays so
        $this->assertSame([false, 1 === $unchained, true], \array_map(static fn (array $row): bool => null === $row['hash'], \array_slice($rows, 0, 3)), 'The batch, or the link, is rolled back.');
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideAnAdoptionStopsOnceAnAbandonUnchainedItsEntriesCases(): iterable
    {
        // the check of the second batch (of the third old entry), after the first one, of two, was committed
        yield 'between two batches' => [2, 1];

        // the check of the link, once the old entries are chained
        yield 'before the link' => [3, 2];
    }

    public function testAnEntryChainedWhileTheAdoptionChecksTheChainIsLinked(): void
    {
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $pdo = $this->nativeConnection();
        $em = $this->entityManager();
        $reads = 0;

        // the first entry since the activation, committed once the start of the chain is read, before the head
        HookedStatement::attach($pdo, '/^SELECT hash FROM '.$chain.' /i', static function () use (&$reads, $pdo, $em): void {
            if (1 === ++$reads) {
                HookedStatement::detach($pdo);
                $em->persist(new Author()->setFullname('John')->setEmail('john@example.com'));
                $em->flush();
            }
        });

        try {
            $this->assertSame([2, 1], new IntegrityManager($this->provider)->adopt($table));
        } finally {
            HookedStatement::detach($pdo);
        }

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(3, $report->entries);
    }

    public function testAnEntryChainedOnceTheAdoptionReadTheHeadIsLeftToTheLink(): void
    {
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $connection = $this->connection();
        $pdo = $this->nativeConnection();
        $em = $this->entityManager();
        $headRead = false;
        $saved = false;

        // the first entry since the activation, committed once the head (at the genesis) is read: the checks before the
        // adoption do not look for it, the link, with the head locked, does
        HookedStatement::attach($pdo, '/^SELECT (MIN\(id\)|hash) FROM /i', static function (string $sql) use (&$headRead, &$saved, $chain, $connection, $pdo, $em): void {
            if (str_contains($sql, $chain)) {
                $headRead = true;
            } elseif ($headRead && !$saved && str_starts_with($sql, 'SELECT MIN') && !$connection->isTransactionActive()) {
                $saved = true;
                HookedStatement::detach($pdo);
                $em->persist(new Author()->setFullname('John')->setEmail('john@example.com'));
                $em->flush();
            }
        });

        try {
            $result = new IntegrityManager($this->provider)->adopt($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertFalse($saved, 'The start of the chain is not read again once the head is at the genesis.');
        $this->assertSame([2, 0], $result);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnAdoptionBatchTakesTheWriteLockBeforeItReadsOnSqlite(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('SQLite only: the other databases lock rows.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $pdo = $this->nativeConnection();
        $statements = [];
        HookedStatement::attach($pdo, '/./', static function (string $sql) use (&$statements): void {
            $statements[] = $sql;
        });

        try {
            new IntegrityManager($this->provider)->adopt($table, 1);
        } finally {
            HookedStatement::detach($pdo);
        }

        $locks = array_keys(array_filter($statements, static fn (string $sql): bool => 1 === preg_match('/^UPDATE \w+ SET adoption = adoption /i', $sql)));
        $this->assertCount(3, $locks, 'One per batch: two of one entry, then an empty one.');
        foreach ($locks as $position) {
            $this->assertMatchesRegularExpression('/^SELECT \* FROM '.$table.' WHERE \(?id > \?\)? AND \(?id <= \?\)?/i', $statements[$position + 1] ?? '');
        }
    }

    public function testAnAdoptionInProgressCanBeAbandoned(): void
    {
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $manager = new IntegrityManager($this->provider);
        // no head yet: none is created
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertNull($manager->abandonAdoption($table), 'no adoption in progress');
        $this->assertNull($this->head(Author::class));

        $this->writeBlog();
        $before = $this->rows(Author::class);
        $head = $this->head(Author::class);
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertNull($manager->abandonAdoption($table), 'no adoption in progress');

        // the old entries chained by a run that could not link the others
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$before[1]['id'], $table]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($before, 0, 2) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $table), [$hash, $previous, $row['id']]);
            $previous = $hash;
        }

        $this->assertTrue($manager->hasAdoptionInProgress($table));

        $this->assertSame(2, $manager->abandonAdoption($table));
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertSame($before, $this->rows(Author::class), 'the table is as before the adoption');
        $this->assertSame($head, $this->head(Author::class));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame(2, $report->entriesBeforeActivation);

        // and the old entries can be adopted again
        $this->assertSame([2, \count($before) - 2], $manager->adopt($table));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    #[DataProvider('provideACheckpointWrittenDuringTheAdoptionStopsItCases')]
    public function testACheckpointWrittenDuringTheAdoptionStopsIt(bool $beforeTheLink): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        [$old] = $this->rows(Author::class);
        // a seal written by another process, once the adoption is recorded (with the head locked), or before it
        $this->connection()->executeStatement(\sprintf(
            "CREATE TRIGGER other_seal AFTER UPDATE %s ON %s%s BEGIN INSERT INTO %s (audit_table, kind, entry_id, entry_hash, data, created_at) VALUES ('%s', 'seal', 1, '%s', '{}', '2026-12-18 00:00:00'); END",
            $beforeTheLink ? 'OF hash' : '',
            $beforeTheLink ? $table : $this->configuration()->getChainTableName(),
            $beforeTheLink ? ' WHEN NEW.id = '.$old['id'] : '',
            $this->configuration()->getCheckpointTableName(),
            $table,
            str_repeat('f', 64),
        ));

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->fail('A checkpoint written during the adoption must stop it.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('has checkpoints', $logicException->getMessage());
        }

        if ($beforeTheLink) {
            $this->assertSame((int) $old['id'], $this->adoption(Author::class), 'the adoption is left to finish');
            $this->assertNotNull($this->rows(Author::class)[0]['hash']);
        } else {
            $this->assertNull($this->adoption(Author::class));
            $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideACheckpointWrittenDuringTheAdoptionStopsItCases(): iterable
    {
        yield 'before the adoption is recorded' => [false];

        yield 'before the link' => [true];
    }

    #[DataProvider('provideAdoptionRefusesTheEntriesOfTheSchemaV1Cases')]
    public function testAdoptionRefusesTheEntriesOfTheSchemaV1(int $schemaVersion, ?string $ip, bool $refused): void
    {
        $table = $this->auditTable(Author::class);
        $this->connection()->executeStatement(\sprintf('ALTER TABLE %s ADD ip VARCHAR(45) DEFAULT NULL', $table));
        $this->insertUnchainedEntry(Author::class);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET schema_version = ?, ip = ?', $table), [$schemaVersion, $ip]);
        $this->writeBlog();

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->assertFalse($refused, 'The entries of the schema v1 must be refused.');
            $this->assertTrue($this->verify(Author::class)->isValid());
        } catch (\LogicException $logicException) {
            $this->assertTrue($refused, $logicException->getMessage());
            $this->assertStringContainsString('in the format of the schema v1 (#'.$this->rows(Author::class)[0]['id'].'): convert them first', $logicException->getMessage());
            $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
            $this->assertNull($this->adoption(Author::class));
        }
    }

    /**
     * @return iterable<string, array{int, ?string, bool}>
     */
    public static function provideAdoptionRefusesTheEntriesOfTheSchemaV1Cases(): iterable
    {
        yield 'schema v2' => [2, null, false];

        yield 'schema v1' => [1, null, true];

        yield 'legacy column holding a value' => [2, '1.2.3.4', true];
    }

    public function testAdoptionRefusesAnInvalidBatchSize(): void
    {
        $this->expectException(\LogicException::class);

        new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class), 0);
    }

    public function testAForgedCheckpointIsFound(): void
    {
        $this->writeBlog();
        $seal = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET entry_id = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), [1, $seal->id]);

        $findings = \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getViolations());
        $this->assertContains(ViolationKind::InvalidSignature, $findings);
    }

    public function testARedactionIsToldFromATampering(): void
    {
        $this->writeBlog();
        $row = $this->rows(Author::class)[0];
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET blame = NULL, blame_id = NULL WHERE id = ?', $this->auditTable(Author::class)), [$row['id']]);
        $this->assertFalse($this->verify(Author::class)->isValid());

        $checkpoint = new IntegrityManager($this->provider)->recordRedaction($this->auditTable(Author::class), (int) $row['id']);

        $this->assertSame(CheckpointKind::Redaction, $checkpoint->kind);
        $this->assertSame($row['hash'], $checkpoint->entryHash);
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->redactedEntries);
    }

    public function testARedactionOfAnUnknownEntryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IntegrityManager($this->provider)->recordRedaction($this->auditTable(Author::class), 404);
    }

    public function testARedactionOfAnUnchainedEntryIsRefused(): void
    {
        $this->insertUnchainedEntry(Author::class);
        $id = (int) $this->rows(Author::class)[0]['id'];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Entry #%d of "%s" does not exist or is not chained.', $id, $this->auditTable(Author::class)));

        new IntegrityManager($this->provider)->recordRedaction($this->auditTable(Author::class), $id);
    }

    public function testATableNotChainedIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"unknown_audit" is not a chained audit table.');

        new IntegrityManager($this->provider)->verify('unknown_audit');
    }

    public function testRetentionThatDeletesNothingWritesNothing(): void
    {
        $this->dispatchEntry(Author::class, 'kept', 'P1D');
        $pruner = new RetentionPruner($this->provider);

        $statements = $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertSame([], $statements);
        $this->assertSame(['kept'], $this->objectIds(Author::class));
        $this->assertSame([], new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class)));
    }

    public function testRetentionDeletesTheStartOfTheChainOnly(): void
    {
        $this->dispatchEntry(Author::class, 'older', 'P40D');
        $this->dispatchEntry(Author::class, 'old', 'P35D');
        $this->dispatchEntry(Author::class, 'kept', 'P1D');
        $this->dispatchEntry(Author::class, 'late', 'P50D'); // written after, with an older date: it stays
        $pruner = new RetentionPruner($this->provider);

        $statements = $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertNotEmpty($statements);
        $this->assertSame(['kept', 'late'], $this->objectIds(Author::class));
        $checkpoints = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertCount(1, $checkpoints);
        $this->assertSame(CheckpointKind::Prune, $checkpoints[0]->kind);
        $this->assertSame(2, $checkpoints[0]->data['deleted']);
        $this->assertSame((int) $this->rows(Author::class)[0]['id'], $checkpoints[0]->entryId);

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame(2, $report->entries);
    }

    public function testRetentionByCountKeepsTheChainVerifiable(): void
    {
        foreach (['a' => 'P5D', 'b' => 'P4D', 'c' => 'P3D', 'd' => 'P2D'] as $objectId => $age) {
            $this->dispatchEntry(Author::class, $objectId, $age);
        }

        new RetentionPruner($this->provider)->pruneEntity(Author::class, new RetentionPolicy(maxEntries: 2), null);

        $this->assertSame(['c', 'd'], $this->objectIds(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testRetentionOfTheWholeTableKeepsTheChainGoing(): void
    {
        $this->dispatchEntry(Author::class, 'a', 'P40D');
        $this->dispatchEntry(Author::class, 'b', 'P35D');
        $pruner = new RetentionPruner($this->provider);
        $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));
        $this->assertSame([], $this->objectIds(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());

        $this->dispatchEntry(Author::class, 'c', 'PT1M');

        $checkpoints = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertNull($checkpoints[0]->entryId);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testRetentionOfASingleTableInheritanceClassStopsAtTheEntriesOfAnother(): void
    {
        $this->dispatchEntry(Car::class, 'car1', 'P40D');
        $this->dispatchEntry(Bike::class, 'bike1', 'P40D');
        $this->dispatchEntry(Car::class, 'car2', 'P40D');
        $pruner = new RetentionPruner($this->provider);

        $pruner->pruneEntity(Car::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertSame(['bike1', 'car2'], $this->objectIds(Car::class));
        $this->assertTrue($this->verify(Car::class)->isValid());
    }

    public function testRetentionOfEntriesWrittenBeforeTheChainNeedsNoCheckpoint(): void
    {
        $this->insertUnchainedEntry(Author::class, 'P40D');
        $this->dispatchEntry(Author::class, 'kept', 'P1D');
        $pruner = new RetentionPruner($this->provider);

        $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertSame(['kept'], $this->objectIds(Author::class));
        $this->assertSame([], new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class)));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testADryRunOfTheRetentionDeletesNothing(): void
    {
        $this->dispatchEntry(Author::class, 'old', 'P40D');
        $pruner = new RetentionPruner($this->provider);

        $statements = $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')), true);

        $this->assertCount(1, $statements);
        $this->assertStringStartsWith('DELETE FROM', $statements[0]);
        $this->assertSame(['old'], $this->objectIds(Author::class));
        $this->assertSame([], new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class)));
    }

    /**
     * @param list<string> $ages
     */
    #[DataProvider('provideADryRunShowsTheStatementsOfTheRunCases')]
    public function testADryRunShowsTheStatementsOfTheRun(array $ages): void
    {
        foreach ($ages as $i => $age) {
            $this->dispatchEntry(Author::class, 'entry'.$i, $age);
        }

        $pruner = new RetentionPruner($this->provider);
        $cutoff = $pruner->now()->sub(new \DateInterval('P30D'));

        $dryRun = $pruner->pruneEntity(Author::class, null, $cutoff, true);
        $this->assertNotSame([], $dryRun);
        $this->assertSame($pruner->pruneEntity(Author::class, null, $cutoff), $dryRun);

        // nothing left to delete
        $this->assertSame([], $pruner->pruneEntity(Author::class, null, $cutoff, true));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideADryRunShowsTheStatementsOfTheRunCases(): iterable
    {
        yield 'the start of the chain' => [['P40D', 'P35D', 'P1D']];

        yield 'the whole table' => [['P40D', 'P35D']];
    }

    public function testSnapshotsAreChained(): void
    {
        $this->provider->getAuditor()->getConfiguration()->disable();
        $em = $this->entityManager();
        foreach (['a', 'b', 'c'] as $name) {
            $em->persist(new Author()->setFullname($name)->setEmail($name.'@example.com'));
        }

        $em->flush();
        $this->provider->getAuditor()->getConfiguration()->enable();

        $result = new Snapshotter($this->provider)->snapshot(Author::class, 2);

        $this->assertSame(3, $result->snapshotted);
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(3, $report->entries);
    }

    public function testChainedTablesOfUnknownEntitiesAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IntegrityManager($this->provider)->getChainedTables([\stdClass::class]);
    }

    /**
     * An audit table stored on another connection than its entity manager would be written outside of the flushed
     * transaction: the flush is refused and rolled back, also while that connection has a transaction of its own open
     * (it would commit the entries apart).
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testEntriesStoredOnAnotherConnectionAreRefused(bool $otherTransaction): void
    {
        $other = $this->createEntityManager(null, 'integrity_other', [
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $this->provider->registerStorageService(new StorageService('other', $other));
        $this->configuration()->setStorageMapper(
            static fn (string $entity, array $services): StorageService => $services[Tag::class === $entity ? 'other' : 'default']
        );
        new SchemaManager($this->provider)->updateAuditSchema();

        if ($otherTransaction) {
            $other->getConnection()->beginTransaction();
        }

        $em = $this->entityManager();
        $em->persist(new Tag()->setTitle('elsewhere'));

        try {
            $em->flush();
            $this->fail('The flush should have been refused.');
        } catch (\Throwable $throwable) {
            $this->assertStringContainsString('store the audit table on the connection of the entity manager it audits', $throwable->getMessage());
        } finally {
            if ($otherTransaction) {
                $other->getConnection()->commit();
            }
        }

        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM tag'));
        $this->assertSame(0, (int) $other->getConnection()->fetchOne('SELECT COUNT(*) FROM tag_audit'), 'Nothing is written on the other connection.');
        $this->assertSame(0, (int) $other->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$this->configuration()->getChainTableName()));
    }

    private static function keyPair(): KeyPair
    {
        return self::$keyPair ??= KeyPair::generate();
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration($this->options + [
            'integrity_signing_key' => self::keyPair()->secretKey,
        ]));
    }

    private function configureEntities(): void
    {
        $entities = [];
        foreach ([Author::class, Post::class, Comment::class, Tag::class, Vehicle::class, Car::class, Bike::class] as $entity) {
            $entities[$entity] = ['enabled' => true] + ($this->entityOptions[$entity] ?? []);
        }

        $this->provider->getConfiguration()->setEntities($entities);
    }

    /**
     * Builds the provider and the schema again with other options; with $keepSchema, a provider with these options on
     * the entity manager (and database) of the current one.
     *
     * @param array<string, mixed> $options
     */
    private function rebuild(array $options = [], bool $keepSchema = false): void
    {
        $this->options = $options + $this->options;
        if ($keepSchema) {
            $entityManager = $this->entityManager();
            $this->provider = new DoctrineProvider($this->createProviderConfiguration($this->options));
            $this->createAuditor()->registerProvider($this->provider);
            $this->provider->registerStorageService(new StorageService('default', $entityManager));
            $this->provider->registerAuditingService(new AuditingService('default', $entityManager));
            $this->configureEntities();

            return;
        }

        $this->tearDown();
        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
    }

    /**
     * @return array{IntegrityManager, Checkpoint, FakeTimestampAuthority}
     */
    private function timestampedSeal(): array
    {
        $authority = new FakeTimestampAuthority('mine');
        $this->rebuild(['integrity_timestamp_authorities' => [$authority], 'integrity_signing_key' => self::keyPair()->secretKey], keepSchema: true);
        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);

        return [$manager, $seal, $authority];
    }

    private function writeTimestamps(Checkpoint $checkpoint, ?string $column): void
    {
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET timestamps = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), [$column, $checkpoint->id]);
    }

    /**
     * Timestamps $checkpoint as IntegrityManager::timestamp() does, once it has read it.
     */
    private function addTimestamp(IntegrityManager $manager, Checkpoint $checkpoint, FakeTimestampAuthority $authority): void
    {
        new \ReflectionMethod(IntegrityManager::class, 'addTimestamp')->invoke($manager, $this->connection(), $checkpoint, $authority);
    }

    private function writeBlog(): void
    {
        $em = $this->entityManager();
        $author = new Author()->setFullname('John')->setEmail('john@example.com');
        $other = new Author()->setFullname('Chuck')->setEmail('chuck@example.com');
        $tag = new Tag()->setTitle('php');
        $post = new Post()->setTitle('First')->setBody('Body')->setCreatedAt(new \DateTimeImmutable())->setAuthor($author)->addTag($tag);
        $comment = new Comment()->setBody('Nice')->setAuthor('Chuck')->setCreatedAt(new \DateTimeImmutable());
        $post->addComment($comment);
        foreach ([$author, $other, $tag, $post, $comment] as $entity) {
            $em->persist($entity);
        }

        $em->flush();

        $author->setFullname('John Doe');
        $post->setTitle('First post');
        $em->flush();

        $em->getConnection()->transactional(static function () use ($em, $other, $post): void {
            $other->setEmail('chuck.norris@example.com');
            $em->flush();
            $post->setBody('Another body');
            $em->flush();
        });

        $em->remove($other);
        $em->flush();
    }

    private function dispatchEntry(string $entity, string $objectId, string $age, string $format = 'Y-m-d H:i:s'): void
    {
        $createdAt = new \DateTimeImmutable('now', new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone))->sub(new \DateInterval($age));
        $this->provider->getAuditor()->getEventDispatcher()->dispatch(new LifecycleEvent([
            'entity' => $entity,
            'table' => $this->auditTable($entity),
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => $objectId,
            'discriminator' => \in_array($entity, [Car::class, Bike::class], true) ? $entity : null,
            'transaction_id' => (string) new Ulid(),
            'diffs' => '{"source":{"id":"'.$objectId.'"},"changes":{"name":{"old":null,"new":"é/ü"}}}',
            'extra_data' => null,
            'blame_id' => '1',
            'blame' => '{"username":"dark.vador","user_fqdn":null,"user_firewall":"main","ip":"1.2.3.4"}',
            'created_at' => $createdAt->format($format),
        ]));
    }

    private function insertUnchainedEntry(string $entity, string $age = 'PT1M'): void
    {
        $jsonCast = $this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? '::jsonb' : '';
        $createdAt = new \DateTimeImmutable('now', new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone))->sub(new \DateInterval($age));
        $this->connection()->executeStatement(
            \sprintf('INSERT INTO %s (schema_version, type, object_id, diffs, created_at) VALUES (?, ?, ?, ?%s, ?)', $this->auditTable($entity), $jsonCast),
            [2, 'update', 'unchained', '{}', $createdAt->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Rewrites every entry of the table with $change and links them again, head included.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    private function rewriteChain(string $entity, callable $change): void
    {
        $previous = EntryHasher::GENESIS;
        foreach ($this->rows($entity) as $row) {
            $row = $change($row);
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->executeStatement(
                \sprintf('UPDATE %s SET blame_id = ?, hash = ?, previous_hash = ? WHERE id = ?', $this->auditTable($entity)),
                [$row['blame_id'], $hash, $previous, $row['id']],
            );
            $previous = $hash;
        }

        $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ? WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$previous, $this->auditTable($entity)]);
    }

    private function adoption(string $entity): ?int
    {
        $adoption = $this->connection()->fetchOne(\sprintf('SELECT adoption FROM %s WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$this->auditTable($entity)]);

        return is_numeric($adoption) ? (int) $adoption : null;
    }

    private function verify(string $entity): IntegrityReport
    {
        return new IntegrityManager($this->provider)->verify($this->auditTable($entity));
    }

    /**
     * @param list<array{ViolationKind, ?int}> $expected
     */
    private function assertFindings(array $expected, IntegrityReport $report): void
    {
        $this->assertSame(
            $expected,
            \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->entryId], $report->getViolations()),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $entity): array
    {
        $rows = $this->connection()->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY id', $this->auditTable($entity)));

        return \array_map(static fn (array $row): array => \array_map(static fn (mixed $value): mixed => \is_string($value) ? mb_rtrim($value) : $value, array_change_key_case($row)), $rows);
    }

    /**
     * @return list<string>
     */
    private function objectIds(string $entity): array
    {
        return \array_map(\strval(...), $this->connection()->fetchFirstColumn(\sprintf('SELECT object_id FROM %s ORDER BY id', $this->auditTable($entity))));
    }

    /**
     * @return list<string>
     */
    private function columns(string $entity): array
    {
        return \array_map(
            static fn (Column $column): string => mb_strtolower($column->getObjectName()->getIdentifier()->getValue()),
            $this->connection()->createSchemaManager()->introspectTableColumnsByUnquotedName($this->auditTable($entity)),
        );
    }

    private function head(string $entity): ?string
    {
        $head = $this->connection()->fetchOne(\sprintf('SELECT hash FROM %s WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$this->auditTable($entity)]);

        return \is_string($head) ? mb_trim($head) : null;
    }

    private function auditTable(string $entity): string
    {
        $table = new SchemaManager($this->provider)->resolveAuditTableName($entity, $this->configuration());
        \assert(\is_string($table));

        return $table;
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    private function nativeConnection(): \PDO
    {
        $native = $this->connection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $native);

        return $native;
    }
}
