<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Command\AdoptAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\CleanAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\CreateCheckpointCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\GenerateIntegrityKeyCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Command\VerifyAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\HookedStatement;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\FakeTimestampAuthority;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * audit:verify, audit:checkpoint, audit:integrity:adopt and audit:integrity:keygen.
 *
 * @internal
 */
#[Small]
final class IntegrityCommandsTest extends TestCase
{
    use SchemaSetupTrait;

    private static ?KeyPair $keyPair = null;

    public function testVerifyReportsIntactChains(): void
    {
        $this->writeAuthors();

        $tester = new CommandTester($this->verifyCommand());
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString($this->auditTable(Author::class), $tester->getDisplay());
        $this->assertStringContainsString('2 chained entries, 0 checkpoints', $tester->getDisplay());
        $this->assertStringContainsString('The chain is intact.', $tester->getDisplay());
        $this->assertStringNotContainsString($this->auditTable(Post::class), $tester->getDisplay(), 'Post is not chained.');
    }

    public function testVerifyFailsOnAFinding(): void
    {
        $this->writeAuthors();
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET object_id = ? WHERE id = (SELECT MIN(id) FROM (SELECT id FROM %1$s) t)', $this->auditTable(Author::class)), ['42']);

        $tester = new CommandTester($this->verifyCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['entities' => [Author::class]]));
        $this->assertStringContainsString('modified_entry', $tester->getDisplay());
        $this->assertStringContainsString('1 findings.', $tester->getDisplay());
    }

    public function testVerifyAsJson(): void
    {
        $this->writeAuthors();

        $tester = new CommandTester($this->verifyCommand());
        $tester->execute(['--format' => 'json']);

        $tester->assertCommandIsSuccessful();
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertTrue($report['valid']);
        $this->assertCount(1, $report['tables']);
        $this->assertSame(2, $report['tables'][0]['entries']);
        $this->assertTrue($report['tables'][0]['recorded']);
        $this->assertTrue($report['recorded']);
    }

    public function testATableThatCannotBeVerifiedDoesNotStopTheOthers(): void
    {
        // the posts chained too
        $this->tearDown();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['integrity_signing_key' => self::keyPair()->secretKey]));
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => true],
            Post::class => ['enabled' => true, 'integrity' => true],
        ]);
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->writeAuthors();
        // the audit table of the authors, verified first, is gone
        $this->connection()->executeStatement('DROP TABLE '.$this->auditTable(Author::class));
        $tester = new CommandTester($this->verifyCommand());
        $error = \sprintf('The audit table "%s" could not be verified:', $this->auditTable(Author::class));

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString($error, self::flat($tester->getErrorOutput()));
        $this->assertStringContainsString('The chain is intact.', $tester->getDisplay(), 'The other tables are verified.');

        $this->assertSame(Command::FAILURE, $tester->execute(['--format' => 'json'], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString($error, self::flat($tester->getErrorOutput()));
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertFalse($report['valid']);
        // reported as unverifiable, so that a monitoring reading the report alerts
        $this->assertSame([$this->auditTable(Author::class), $this->auditTable(Post::class)], array_column($report['tables'], 'table'));
        $this->assertFalse($report['tables'][0]['valid']);
        $this->assertSame(ViolationKind::Unverifiable->value, $report['tables'][0]['violations'][0]['kind']);
        $this->assertStringStartsWith('The table could not be verified: ', $report['tables'][0]['violations'][0]['message']);
        $this->assertTrue($report['tables'][1]['valid']);
        // the table that could not be verified is recorded as such
        $records = $this->connection()->fetchAllAssociative(\sprintf('SELECT * FROM %s WHERE audit_table = ?', $this->verificationTable()), [$this->auditTable(Author::class)]);
        $this->assertCount(2, $records);
        $this->assertSame([ViolationKind::Unverifiable->value => 1], VerificationRecord::fromRow(array_change_key_case($records[0]))->violations);

        // compared with the anchored copy: the table that could not be verified was not
        $anchor = (string) tempnam(sys_get_temp_dir(), 'dh_auditor_anchor_');

        try {
            $this->assertSame(Command::FAILURE, $tester->execute(['--anchor' => $anchor], ['capture_stderr_separately' => true]));
        } finally {
            unlink($anchor);
        }

        $manager = new IntegrityManager($this->provider);
        $this->assertFalse($manager->getLastVerification($this->auditTable(Author::class))?->anchored);
        $this->assertTrue($manager->getLastVerification($this->auditTable(Post::class))?->anchored);
    }

    public function testVerifyRecordsTheResultOfEachTable(): void
    {
        $this->writeAuthors();
        $tester = new CommandTester($this->verifyCommand());

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET object_id = ? WHERE id = (SELECT MIN(id) FROM (SELECT id FROM %1$s) t)', $this->auditTable(Author::class)), ['42']);
        $this->assertSame(Command::FAILURE, $tester->execute(['--from-last-seal' => true]));
        $this->assertSame(Command::FAILURE, $tester->execute(['--no-record' => true]));

        $records = $this->connection()->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY id', $this->verificationTable()));
        $this->assertCount(2, $records, 'one per run, but the one with --no-record');
        $first = VerificationRecord::fromRow(array_change_key_case($records[0]));
        $second = VerificationRecord::fromRow(array_change_key_case($records[1]));
        $this->assertSame($this->auditTable(Author::class), $first->auditTable);
        $this->assertTrue($first->valid);
        $this->assertSame(2, $first->entries);
        $this->assertFalse($first->fromLastSeal);
        $this->assertFalse($first->anchored);
        $this->assertNotNull($first->signature, 'signed with the signing key');
        $this->assertFalse($second->valid);
        $this->assertSame(['modified_entry' => 1], $second->violations);
        $this->assertFalse($second->fromLastSeal, 'no seal to start from: the whole table was read');
        $this->assertSame($first->firstEntryId, $second->firstEntryId);
    }

    public function testAVerificationThatCannotBeRecordedFailsTheCommand(): void
    {
        $this->writeAuthors();
        $this->connection()->executeStatement('DROP TABLE '.$this->verificationTable());
        $tester = new CommandTester($this->verifyCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The verification of "%s" could not be recorded (--no-record verifies without storing it):', $this->auditTable(Author::class)), self::flat($tester->getErrorOutput()));
        $this->assertStringContainsString('The chain is intact.', $tester->getDisplay());

        $this->assertSame(Command::FAILURE, $tester->execute(['--format' => 'json'], ['capture_stderr_separately' => true]));
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertTrue($report['valid'], 'the verification stands');
        $this->assertSame([false], array_unique(array_column($report['tables'], 'recorded')), 'what failed is told');
        $this->assertFalse($report['recorded']);
        $this->assertTrue($report['valid'], 'the chains are intact');

        $this->assertSame(Command::SUCCESS, $tester->execute(['--no-record' => true, '--format' => 'json']));
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($report);
        $this->assertSame([null], array_unique(array_column($report['tables'], 'recorded'), SORT_REGULAR), 'nothing to record');
        $this->assertNull($report['recorded']);
    }

    public function testVerifyRefusesAnUnknownFormatAndAnEntityNotChained(): void
    {
        $tester = new CommandTester($this->verifyCommand());

        $this->assertSame(Command::INVALID, $tester->execute(['--format' => 'xml']));
        $this->assertSame(Command::FAILURE, $tester->execute(['entities' => [Post::class]]));
        $this->assertStringContainsString('has no chained audit table', $tester->getDisplay());
    }

    public function testVerifyFromTheLastSeal(): void
    {
        $this->writeAuthors();
        new CommandTester($this->checkpointCommand())->execute([]);
        $this->writeAuthors();

        $tester = new CommandTester($this->verifyCommand());
        $tester->execute(['--from-last-seal' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('2 chained entries, 1 checkpoints', $tester->getDisplay());
    }

    public function testCheckpointSealsEachChainedTable(): void
    {
        $this->writeAuthors();

        $tester = new CommandTester($this->checkpointCommand());
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString($this->auditTable(Author::class), $tester->getDisplay());
        $this->assertStringContainsString(KeyPair::keyId(self::keyPair()->publicKey), $tester->getDisplay());

        $tester->execute(['entities' => [Author::class]]);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('already sealed', $tester->getDisplay());
    }

    public function testCheckpointTimestampsTheCheckpoints(): void
    {
        $down = new FakeTimestampAuthority('down', fails: true);
        $this->rebuild([new FakeTimestampAuthority('up'), $down]);
        $this->writeAuthors();

        $tester = new CommandTester($this->checkpointCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString('Timestamps added', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/'.$this->auditTable(Author::class).'\s+\d+\s+\d+\s+[0-9a-f]{16}\s+1\s/', $tester->getDisplay(), 'one timestamp added, by the authority that is up');
        $this->assertStringContainsString('could not all be timestamped: The timestamp authority down cannot be reached.', self::flat($tester->getErrorOutput()));

        // the authority is back: the next run timestamps the checkpoint it missed
        $down->fails = false;
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('already sealed', $tester->getDisplay());
        $this->assertCount(2, new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class))[0]->timestamps);
    }

    public function testATableThatCannotBeTimestampedIsStillListed(): void
    {
        $this->rebuild([new class implements TimestampAuthorityInterface {
            public function getName(): string
            {
                return 'broken';
            }

            public function timestamp(string $hash): Timestamp
            {
                throw new \UnexpectedValueException('Unexpected answer.');
            }
        }]);
        $this->writeAuthors();

        $tester = new CommandTester($this->checkpointCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertMatchesRegularExpression('/'.$this->auditTable(Author::class).'\s+\d+\s+\d+\s+[0-9a-f]{16}\s+0\s/', $tester->getDisplay(), 'sealed, no timestamp');
        $this->assertStringContainsString('could not be timestamped: Unexpected answer.', self::flat($tester->getErrorOutput()));
    }

    public function testVerifyComparesWithTheAnchoredCopy(): void
    {
        $path = sys_get_temp_dir().'/dh_auditor_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        touch($path);
        $log = new NdjsonCheckpointLog($path);
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use ($log): void {
            $log->publish($event->checkpoint);
        });

        try {
            $this->writeAuthors();
            new CommandTester($this->checkpointCommand())->execute([]);
            $tester = new CommandTester($this->verifyCommand());

            $tester->execute(['--anchor' => $path]);
            $tester->assertCommandIsSuccessful();
            $this->assertStringContainsString('1 checkpoints, 1 found in the anchored copy', $tester->getDisplay());
            $record = $this->connection()->fetchAssociative(\sprintf('SELECT * FROM %s ORDER BY id DESC', $this->verificationTable()));
            $this->assertIsArray($record);
            $this->assertTrue(VerificationRecord::fromRow(array_change_key_case($record))->anchored, 'recorded as compared with the anchored copy');

            $this->connection()->executeStatement('DELETE FROM '.$this->checkpointTable());
            $this->assertSame(Command::FAILURE, $tester->execute(['--anchor' => $path]));
            $this->assertStringContainsString('anchor_mismatch', $tester->getDisplay());

            // a copy not created yet: nothing to compare for a table without checkpoint
            $tester->execute(['--anchor' => $path.'.missing']);
            $tester->assertCommandIsSuccessful();
            new CommandTester($this->checkpointCommand())->execute([]);
            $this->assertSame(Command::FAILURE, $tester->execute(['--anchor' => $path.'.missing'], ['capture_stderr_separately' => true]));
            $this->assertStringContainsString('anchor_unavailable', $tester->getDisplay());
            $this->assertStringContainsString('does not exist, although the table has checkpoints: they were never published, or the copy was deleted.', self::flat($tester->getDisplay()));
            $this->assertStringContainsString('1 checkpoints, last entry', $tester->getDisplay(), 'the table is verified');
            $this->assertSame(Command::FAILURE, $tester->execute(['--anchor' => $path.'.missing', '--format' => 'json'], ['capture_stderr_separately' => true]));
            $json = json_decode($tester->getDisplay(), true);
            $this->assertIsArray($json);
            $this->assertFalse($json['valid']);
            $this->assertSame([['kind' => 'anchor_unavailable', 'message' => \sprintf('The anchored copy "%s.missing" does not exist, although the table has checkpoints: they were never published, or the copy was deleted.', $path), 'entry_id' => null, 'checkpoint_id' => null]], $json['tables'][0]['violations']);

            // a copy that cannot be read: the tables are verified without it
            file_put_contents($path.'.broken', "not json\n");
            $this->assertSame(Command::FAILURE, $tester->execute(['--anchor' => $path.'.broken'], ['capture_stderr_separately' => true]));
            $this->assertStringContainsString('is not JSON', self::flat($tester->getErrorOutput()));
            $this->assertStringContainsString('The tables are verified without it.', self::flat($tester->getErrorOutput()));
            $this->assertStringContainsString('cannot be read: the table was verified without it.', self::flat($tester->getDisplay()));
            $this->assertStringNotContainsString('does not exist', self::flat($tester->getDisplay()));
            $this->assertStringContainsString('1 checkpoints, last entry', $tester->getDisplay(), 'the table is verified');
            $this->assertSame(Command::FAILURE, $tester->execute(['--anchor' => $path.'.broken', '--format' => 'json'], ['capture_stderr_separately' => true]));
            $json = json_decode($tester->getDisplay(), true);
            $this->assertIsArray($json);
            $this->assertFalse($json['valid']);
            $this->assertSame(['anchor_unavailable'], array_column($json['tables'][0]['violations'], 'kind'));
        } finally {
            @unlink($path);
            @unlink($path.'.broken');
        }
    }

    public function testAdoptChainsTheOldEntries(): void
    {
        $this->insertOldEntry();
        $this->writeAuthors();
        $tester = new CommandTester($this->adoptCommand());

        $tester->execute(['--dry-run' => true]);
        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Old entries to chain', $tester->getDisplay());
        $this->assertSame(1, new IntegrityManager($this->provider)->verify($this->auditTable(Author::class))->entriesBeforeActivation);

        $tester->execute(['entities' => [Author::class], '--seal' => true, '--batch-size' => '1']);
        $tester->assertCommandIsSuccessful();
        $this->assertMatchesRegularExpression('/'.$this->auditTable(Author::class).'\s+1\s+2\s+#\d+/', $tester->getDisplay());
        $report = new IntegrityManager($this->provider)->verify($this->auditTable(Author::class));
        $this->assertTrue($report->isValid());
        $this->assertSame(3, $report->entries);
        $this->assertSame(1, $report->checkpoints);
        $this->assertStringContainsString('run audit:verify to check the tables', self::flat($tester->getDisplay()));
        $this->assertStringNotContainsString('seal the tables', self::flat($tester->getDisplay()));

        // sealed: a second run is refused
        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString('has checkpoints', self::flat($tester->getErrorOutput()));
        $this->assertStringNotContainsString('in progress', self::flat($tester->getErrorOutput()), 'no adoption started');

        $this->assertSame(Command::INVALID, $tester->execute(['--batch-size' => '0'], ['capture_stderr_separately' => true]));
    }

    public function testAdoptWithoutSealSaysToSeal(): void
    {
        $this->writeAuthors();
        $tester = new CommandTester($this->adoptCommand());

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('seal the tables (audit:checkpoint)', $tester->getDisplay());
    }

    public function testAdoptRefusesToSealWithoutSigningKey(): void
    {
        $this->tearDown();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration());
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->insertOldEntry();
        $tester = new CommandTester($this->adoptCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--seal' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString('integrity_signing_key', $tester->getErrorOutput());
        $this->assertSame(1, new IntegrityManager($this->provider)->verify($this->auditTable(Author::class))->entriesBeforeActivation, 'nothing is adopted');

        // a dry run seals nothing, and needs no key
        $tester->execute(['--seal' => true, '--dry-run' => true]);
        $tester->assertCommandIsSuccessful();
        $this->assertMatchesRegularExpression('/'.$this->auditTable(Author::class).'\s+1\s+0\s+-/', $tester->getDisplay());
    }

    public function testATableThatCannotBeAdoptedDoesNotStopTheOthers(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => true],
            Post::class => ['enabled' => true, 'integrity' => true],
        ]);
        $this->setupAuditSchemas();
        $this->insertOldEntry();
        $this->writeAuthors();
        $postTable = $this->auditTable(Post::class);
        new IntegrityManager($this->provider)->seal($postTable);
        $tester = new CommandTester($this->adoptCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The audit table "%s" could not be adopted:', $postTable), self::flat($tester->getErrorOutput()));
        $this->assertMatchesRegularExpression('/'.$this->auditTable(Author::class).'\s+1\s+2\s+-/', $tester->getDisplay());
        $this->assertStringNotContainsString($postTable, $tester->getDisplay(), 'The table that was not adopted is not listed.');
        $this->assertSame(0, new IntegrityManager($this->provider)->verify($this->auditTable(Author::class))->entriesBeforeActivation);
    }

    public function testAnAdoptionThatStoppedCanBeAbandoned(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The failure is played by an SQLite trigger.');
        }

        $this->insertOldEntry();
        $this->insertOldEntry();
        $this->writeAuthors();
        $table = $this->auditTable(Author::class);
        $second = $this->connection()->fetchOne(\sprintf("SELECT MAX(id) FROM %s WHERE object_id = 'old'", $table));
        $this->connection()->executeStatement(\sprintf("CREATE TRIGGER stopped AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN SELECT RAISE(ABORT, 'disk full'); END", $table, $second));
        $tester = new CommandTester($this->adoptCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--batch-size' => '1'], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The adoption of "%s" is in progress: no checkpoint can be written until it is finished. Run the command again once the cause is fixed, or abandon it (--abandon).', $table), self::flat($tester->getErrorOutput()));
        $manager = new IntegrityManager($this->provider);
        $this->assertTrue($manager->hasAdoptionInProgress($table));

        foreach (['--seal', '--dry-run'] as $option) {
            $this->assertSame(Command::INVALID, $tester->execute(['--abandon' => true, $option => true], ['capture_stderr_separately' => true]));
            $this->assertStringContainsString('--abandon cannot be combined with --dry-run or --seal.', self::flat($tester->getErrorOutput()));
        }

        $this->connection()->executeStatement(\sprintf("CREATE TRIGGER kept BEFORE UPDATE OF adoption ON %s BEGIN SELECT RAISE(ABORT, 'read only'); END", $this->chainTable()));
        $this->assertSame(Command::FAILURE, $tester->execute(['--abandon' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The adoption of the audit table "%s" could not be abandoned:', $table), self::flat($tester->getErrorOutput()));
        $this->assertTrue($manager->hasAdoptionInProgress($table));
        $this->assertSame(0, (int) $this->connection()->fetchOne(\sprintf("SELECT COUNT(*) FROM %s WHERE object_id = 'old' AND hash IS NOT NULL", $table)), 'The old entries are unchained by batches before the adoption is cleared.');
        $this->connection()->executeStatement('DROP TRIGGER kept');

        $tester->execute(['--abandon' => true]);
        $tester->assertCommandIsSuccessful();
        $this->assertMatchesRegularExpression('/'.$table.'\s+0\s/', $tester->getDisplay());
        $this->assertStringContainsString('Abandoned: the old entries are out of the chain again', self::flat($tester->getDisplay()));
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $report = $manager->verify($table);
        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->entriesBeforeActivation);

        $tester->execute(['--abandon' => true]);
        $tester->assertCommandIsSuccessful();
        $this->assertMatchesRegularExpression('/'.$table.'\s+no adoption in progress/', $tester->getDisplay());
    }

    public function testAnAdoptionIsAbandonedByBatchesOfTheBatchSize(): void
    {
        $this->insertOldEntry();
        $this->insertOldEntry();
        $this->writeAuthors();
        $table = $this->auditTable(Author::class);
        $rows = $this->connection()->fetchAllAssociative(\sprintf("SELECT * FROM %s WHERE object_id = 'old' ORDER BY id", $table));
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = ? WHERE audit_table = ?', $this->chainTable()), [$rows[1]['id'], $table]);
        $previous = EntryHasher::GENESIS;
        foreach ($rows as $row) {
            $hash = EntryHasher::hash(array_change_key_case($row), $previous);
            $this->connection()->executeStatement(\sprintf('UPDATE %s SET hash = ?, previous_hash = ? WHERE id = ?', $table), [$hash, $previous, $row['id']]);
            $previous = $hash;
        }

        $pdo = $this->connection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $pdo);
        $batches = 0;
        HookedStatement::attach($pdo, '/^SELECT id FROM '.$table.' /i', static function () use (&$batches): void {
            ++$batches;
        });

        try {
            $tester = new CommandTester($this->adoptCommand());
            $tester->execute(['--abandon' => true, '--batch-size' => '1']);
        } finally {
            HookedStatement::detach($pdo);
        }

        $tester->assertCommandIsSuccessful();
        $this->assertMatchesRegularExpression('/'.$table.'\s+2\s/', $tester->getDisplay());
        $this->assertSame(3, $batches, 'One entry per batch, then the batch that finds none left.');
    }

    public function testATableBeingAdoptedIsNotCleanedAndDoesNotStopTheOthers(): void
    {
        $this->insertOldEntry();
        $this->writeAuthors();
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = 1 WHERE audit_table = ?', $this->chainTable()), [$this->auditTable(Author::class)]);
        $this->connection()->executeStatement(\sprintf("INSERT INTO %s (schema_version, type, object_id, diffs, created_at) VALUES (2, 'insert', '1', '{}', '2026-01-01 00:00:00')", $this->auditTable(Post::class)));
        $tester = new CommandTester(new CleanAuditLogsCommand()->setAuditor($this->provider->getAuditor()));
        $refusal = \sprintf('The audit entries of %s could not be cleaned: An adoption of the old entries of "%s" is in progress', Author::class, $this->auditTable(Author::class));

        // the dry run says it too
        $this->assertSame(Command::FAILURE, $tester->execute(['keep' => 'P1D', '--no-confirm' => true, '--dry-run' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString($refusal, self::flat($tester->getErrorOutput()));

        $this->assertSame(Command::FAILURE, $tester->execute(['keep' => 'P1D', '--no-confirm' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString($refusal, self::flat($tester->getErrorOutput()));
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM '.$this->auditTable(Post::class)), 'The other tables are cleaned.');
        $this->assertSame(3, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM '.$this->auditTable(Author::class)));
    }

    public function testATableWhosePruneCheckpointIsNotPublishedIsCleaned(): void
    {
        $this->writeAuthors();
        $this->connection()->executeStatement(\sprintf("UPDATE %s SET created_at = '2026-01-01 00:00:00'", $this->auditTable(Author::class)));
        $this->connection()->executeStatement(\sprintf("INSERT INTO %s (schema_version, type, object_id, diffs, created_at) VALUES (2, 'insert', '1', '{}', '2026-01-01 00:00:00')", $this->auditTable(Post::class)));
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event): never {
            throw new \RuntimeException('Unreachable storage.');
        });
        $tester = new CommandTester(new CleanAuditLogsCommand()->setAuditor($this->provider->getAuditor()));

        $this->assertSame(Command::FAILURE, $tester->execute(['keep' => 'P1D', '--no-confirm' => true, '--dump-sql' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The audit entries of %s were cleaned, but their prune checkpoint was not published: The prune checkpoint #', Author::class), self::flat($tester->getErrorOutput()));
        $this->assertStringContainsString('a listener of CheckpointCreatedEvent failed: Unreachable storage.', self::flat($tester->getErrorOutput()));
        $this->assertStringContainsString('DELETE FROM '.$this->auditTable(Author::class), $tester->getDisplay(), 'The statements run are listed.');
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM '.$this->auditTable(Author::class)));
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM '.$this->auditTable(Post::class)), 'The other tables are cleaned.');
    }

    public function testAnAdoptionThatCannotBeCheckedDoesNotStopTheCommand(): void
    {
        $this->insertOldEntry();
        $this->writeAuthors();
        $this->connection()->executeStatement('DROP TABLE '.$this->chainTable());
        $tester = new CommandTester($this->adoptCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The adoption of "%s" may be in progress (it could not be checked): no checkpoint can be written until it is finished.', $this->auditTable(Author::class)), self::flat($tester->getErrorOutput()));
    }

    public function testAnAdoptedTableWhoseSealIsNotPublishedIsListedWithItsCheckpoint(): void
    {
        $this->writeAuthors();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (): never {
            throw new \RuntimeException('Unreachable storage.');
        });
        $tester = new CommandTester($this->adoptCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--seal' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString('a listener of CheckpointCreatedEvent failed: Unreachable storage.', self::flat($tester->getErrorOutput()));
        $checkpoints = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertCount(1, $checkpoints);
        $this->assertMatchesRegularExpression(\sprintf('/%s\s+0\s+0\s+#%d/', $this->auditTable(Author::class), $checkpoints[0]->id), $tester->getDisplay());
    }

    public function testAnAdoptedTableThatCannotBeSealedIsReported(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The failure is played by an SQLite trigger.');
        }

        $this->insertOldEntry();
        $this->writeAuthors();
        $this->connection()->executeStatement(\sprintf("CREATE TRIGGER no_room BEFORE INSERT ON %s BEGIN SELECT RAISE(ABORT, 'no room left'); END", $this->checkpointTable()));
        $tester = new CommandTester($this->adoptCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--seal' => true], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString(\sprintf('The audit table "%s" was adopted but could not be sealed:', $this->auditTable(Author::class)), self::flat($tester->getErrorOutput()));
        $this->assertMatchesRegularExpression('/'.$this->auditTable(Author::class).'\s+1\s+2\s+failed/', $tester->getDisplay());
        $this->assertSame(0, new IntegrityManager($this->provider)->verify($this->auditTable(Author::class))->entriesBeforeActivation, 'the table is adopted');
    }

    public function testCheckpointFailsWithoutSigningKey(): void
    {
        $this->tearDown();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration());
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();

        $tester = new CommandTester($this->checkpointCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('integrity_signing_key', $tester->getDisplay());
    }

    public function testATableThatCannotBeSealedDoesNotStopTheOthers(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => true],
            Post::class => ['enabled' => true, 'integrity' => true],
        ]);
        $this->setupAuditSchemas();
        $this->writeAuthors();
        $authorTable = $this->auditTable(Author::class);
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use ($authorTable): void {
            if ($event->checkpoint->auditTable === $authorTable) {
                throw new \RuntimeException('Unreachable storage.');
            }
        });

        $tester = new CommandTester($this->checkpointCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $errors = preg_replace('/\s+/', ' ', $tester->getErrorOutput());
        $this->assertStringContainsString(\sprintf('The seal checkpoint #1 of the audit table "%s" is stored, but a listener of CheckpointCreatedEvent failed: Unreachable storage.', $authorTable), (string) $errors);
        $this->assertStringContainsString($this->auditTable(Post::class), $tester->getDisplay());
        $this->assertMatchesRegularExpression(\sprintf('/%s\s+1\s/', $authorTable), $tester->getDisplay(), 'The table whose checkpoint is stored is listed with it.');
        $this->assertCount(1, new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Post::class)));
    }

    public function testATableThatFailsToBeSealedIsReported(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => true],
            Post::class => ['enabled' => true, 'integrity' => true],
        ]);
        $this->setupAuditSchemas();
        $this->writeAuthors();
        $authorTable = $this->auditTable(Author::class);
        // a hash that no checkpoint can hold
        $this->connection()->executeStatement(\sprintf("UPDATE %s SET hash = 'not a hash'", $authorTable));

        $tester = new CommandTester($this->checkpointCommand());

        $this->assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        $errors = preg_replace('/\s+/', ' ', $tester->getErrorOutput());
        $this->assertStringContainsString(\sprintf('The audit table "%s" could not be sealed:', $authorTable), (string) $errors);
        $this->assertCount(0, new IntegrityManager($this->provider)->getCheckpoints($authorTable));
        $this->assertCount(1, new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Post::class)));
    }

    public function testWithoutChainedTableTheCommandsWarn(): void
    {
        $this->tearDown();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity_signing_key' => self::keyPair()->secretKey,
        ]));
        $this->provider->getConfiguration()->setEntities([Author::class => ['enabled' => true]]);
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();

        foreach ([$this->verifyCommand(), $this->checkpointCommand(), $this->adoptCommand()] as $command) {
            $tester = new CommandTester($command);
            $tester->execute([], ['capture_stderr_separately' => true]);

            $tester->assertCommandIsSuccessful();
            $this->assertStringContainsString('No audit table is chained', $tester->getErrorOutput());
            $this->assertSame('', mb_trim($tester->getDisplay()));
        }

        $tester = new CommandTester($this->verifyCommand());
        $tester->execute(['--format' => 'json'], ['capture_stderr_separately' => true]);
        $tester->assertCommandIsSuccessful();
        $this->assertSame(['valid' => true, 'recorded' => null, 'tables' => []], json_decode($tester->getDisplay(), true));
    }

    public function testKeygenPrintsAUsableKeyPair(): void
    {
        $tester = new CommandTester(new GenerateIntegrityKeyCommand());
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $lines = explode("\n", $tester->getDisplay());
        $keyPair = KeyPair::fromSecretKey(mb_trim($lines[1]));
        $this->assertSame($keyPair->publicKey, mb_trim($lines[4]));
        $this->assertStringContainsString('Key id: '.KeyPair::keyId($keyPair->publicKey), $tester->getDisplay());
    }

    /**
     * The output on one line, as the console wraps it.
     */
    private static function flat(string $output): string
    {
        return (string) preg_replace('/\s+/', ' ', $output);
    }

    private static function keyPair(): KeyPair
    {
        return self::$keyPair ??= KeyPair::generate();
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity_signing_key' => self::keyPair()->secretKey,
        ]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => true],
            Post::class => ['enabled' => true],
        ]);
    }

    private function insertOldEntry(): void
    {
        $this->connection()->executeStatement(\sprintf("INSERT INTO %s (schema_version, type, object_id, diffs, created_at) VALUES (2, 'update', 'old', '{}', '2026-01-01 00:00:00')", $this->auditTable(Author::class)));
    }

    private function writeAuthors(): void
    {
        $em = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
        $em->persist(new Author()->setFullname('John')->setEmail('john@example.com'));
        $em->persist(new Author()->setFullname('Chuck')->setEmail('chuck@example.com'));
        $em->flush();
    }

    private function verifyCommand(): VerifyAuditLogsCommand
    {
        return new VerifyAuditLogsCommand()->setAuditor($this->provider->getAuditor());
    }

    private function adoptCommand(): AdoptAuditLogsCommand
    {
        return new AdoptAuditLogsCommand()->setAuditor($this->provider->getAuditor());
    }

    /**
     * Builds the provider again with timestamp authorities.
     *
     * @param list<FakeTimestampAuthority> $authorities
     */
    private function rebuild(array $authorities): void
    {
        $this->tearDown();
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity_signing_key' => self::keyPair()->secretKey,
            'integrity_timestamp_authorities' => $authorities,
        ]));
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
    }

    private function chainTable(): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration->getChainTableName();
    }

    private function checkpointTable(): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration->getCheckpointTableName();
    }

    private function verificationTable(): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration->getVerificationTableName();
    }

    private function checkpointCommand(): CreateCheckpointCommand
    {
        return new CreateCheckpointCommand()->setAuditor($this->provider->getAuditor());
    }

    private function auditTable(string $entity): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $table = new SchemaManager($this->provider)->resolveAuditTableName($entity, $configuration);
        \assert(\is_string($table));

        return $table;
    }

    private function connection(): Connection
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager()->getConnection();
    }
}
