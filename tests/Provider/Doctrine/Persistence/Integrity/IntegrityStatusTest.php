<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Integrity;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\ChainVerifier;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\IntegrityState;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Verification records and the integrity status of the chained audit tables, as the Reader gives them.
 *
 * @internal
 */
#[Small]
final class IntegrityStatusTest extends TestCase
{
    use SchemaSetupTrait;

    private static ?KeyPair $keyPair = null;

    /**
     * @var array<string, mixed>
     */
    private array $options = [];

    public function testAVerificationIsRecordedSignedAndReadBack(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $report = $manager->verify($this->auditTable(Author::class));

        $record = $manager->recordVerification($report, anchored: true);

        $this->assertNotNull($record->id);
        $this->assertSame(KeyPair::keyId(self::keyPair()->publicKey), $record->keyId);
        $read = $manager->getLastVerification($this->auditTable(Author::class));
        $this->assertInstanceOf(VerificationRecord::class, $read);
        $this->assertSame($record->id, $read->id);
        $this->assertSame($record->payload(), $read->payload(), 'read back as written, whatever the database does to the columns');
        $this->assertTrue($read->anchored);
        $this->assertSame($report->firstEntryId, $read->firstEntryId);

        $status = $this->integrityStatus(Author::class);
        $this->assertSame(IntegrityState::Verified, $status->state());
        $this->assertSame(SignatureStatus::Valid, $status->verificationSignature);
        $this->assertSame($record->id, $status->lastVerification?->id);
    }

    public function testAFailedVerificationIsRecordedAsSuch(): void
    {
        $this->writeAuthors(2);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET object_id = ? WHERE id = (SELECT MIN(id) FROM (SELECT id FROM %1$s) t)', $this->auditTable(Author::class)), ['42']);
        $manager = $this->manager();

        $manager->recordVerification($manager->verify($this->auditTable(Author::class)));

        $status = $this->integrityStatus(Author::class);
        $this->assertSame(IntegrityState::Failed, $status->state());
        $this->assertSame(1, $status->lastVerification?->violationCount);
        $this->assertSame(['modified_entry' => 1], $status->lastVerification->violations);
    }

    public function testARecordChangedInTheDatabaseIsUntrusted(): void
    {
        $this->writeAuthors(2);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET object_id = ? WHERE id = (SELECT MIN(id) FROM (SELECT id FROM %1$s) t)', $this->auditTable(Author::class)), ['42']);
        $manager = $this->manager();
        $record = $manager->recordVerification($manager->verify($this->auditTable(Author::class)));

        // the failure is hidden by hand
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET valid = ?, violation_count = 0 WHERE id = ?', $this->verificationTable()), [true, $record->id], ['boolean', 'integer']);

        $status = $this->integrityStatus(Author::class);
        $this->assertSame(SignatureStatus::Invalid, $status->verificationSignature);
        $this->assertSame(IntegrityState::Untrusted, $status->state());
    }

    public function testWithTheSigningKeyAnUnsignedRecordIsIgnored(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $signed = $manager->recordVerification($manager->verify($this->auditTable(Author::class)));
        // later than the signed record, within the clock skew
        $later = new \DateTimeImmutable('+1 minute', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $forged = VerificationRecord::fromRow(['audit_table' => $this->auditTable(Author::class), 'valid' => true, 'violation_count' => 0, 'verified_at' => $later, 'last_hash' => $signed->lastHash, 'data' => '{}']);
        $this->connection()->insert($this->verificationTable(), $forged->toRow(), ['valid' => 'boolean', 'from_last_seal' => 'boolean']);

        $this->assertSame($signed->id, $manager->getLastVerification($this->auditTable(Author::class))?->id);
        // nor an empty signature, or one without key
        $this->connection()->insert($this->verificationTable(), ['signature' => '', 'key_id' => 'k'] + $forged->toRow(), ['valid' => 'boolean', 'from_last_seal' => 'boolean']);
        $this->connection()->insert($this->verificationTable(), ['signature' => 'c2lnbmF0dXJl'] + $forged->toRow(), ['valid' => 'boolean', 'from_last_seal' => 'boolean']);
        $this->assertSame($signed->id, $manager->getLastVerification($this->auditTable(Author::class))?->id);

        // with the verify keys only, the same
        $this->rebuild(['integrity_signing_key' => null, 'integrity_verify_keys' => [self::keyPair()->publicKey]], keepSchema: true);
        $this->assertSame($signed->id, $this->integrityStatus(Author::class)->lastVerification?->id);
        $this->assertSame(IntegrityState::Verified, $this->integrityStatus(Author::class)->state());

        // without any key, nothing tells the records apart
        $this->rebuild(['integrity_signing_key' => null, 'integrity_verify_keys' => []], keepSchema: true);
        $status = $this->integrityStatus(Author::class);
        $this->assertSame($later, $status->lastVerification?->verifiedAt->format('Y-m-d H:i:s'));
        $this->assertSame(SignatureStatus::Unsigned, $status->verificationSignature, 'a signature without key, as CheckpointSigner::verify() tells it');
        $this->assertSame(IntegrityState::Verified, $status->state());
    }

    public function testAVerificationFromTheLastSealOfATableNeverSealedKnowsTheStartOfTheChain(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);

        $record = $manager->recordVerification($manager->verify($table, true));

        $this->assertNotNull($record->firstEntryId, 'the whole chain was read');
    }

    public function testAVerificationFromTheLastSealDoesNotKeepTheStartOfAnUntrustedRecord(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $first = $manager->recordVerification($manager->verify($table));
        $this->assertNotNull($first->firstEntryId);
        $manager->seal($table);
        $this->writeAuthors(1);

        // an earlier start of the chain, written by hand: the signature no longer verifies
        $data = json_decode((string) $first->toRow()['data'], true, flags: JSON_THROW_ON_ERROR);
        $this->connection()->update($this->verificationTable(), ['data' => json_encode(['first_entry_id' => 0] + $data, JSON_THROW_ON_ERROR)], ['id' => $first->id]);
        $this->assertNull($manager->recordVerification($manager->verify($table, true))->firstEntryId);

        // a trusted one is kept
        $trusted = $manager->recordVerification($manager->verify($table));
        $this->assertSame($first->firstEntryId, $manager->recordVerification($manager->verify($table, true))->firstEntryId);
        $this->assertSame($first->firstEntryId, $trusted->firstEntryId);
    }

    public function testAVerificationFromTheLastSealKeepsTheStartOfTheLastRecordOnlyWhenItFoundTheTableIntact(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $first = $manager->recordVerification($manager->verify($table));
        $this->assertNotNull($first->firstEntryId);
        $manager->seal($table);
        $this->assertSame($first->firstEntryId, $manager->recordVerification($manager->verify($table, true))->firstEntryId);
        $this->assertSame($first->firstEntryId, $manager->recordVerification($manager->verify($table, true))->firstEntryId, 'from a record that inherited it');

        // a run that could not read the table (the database unreachable) tells nothing of the chain: passed over
        $unverifiable = new IntegrityReport($table);
        $unverifiable->add(new Violation(ViolationKind::Unverifiable, 'The table could not be verified.'));
        $manager->recordVerification($unverifiable);
        $this->assertSame($first->firstEntryId, $manager->recordVerification($manager->verify($table, true))->firstEntryId);

        // a run that failed: an entry before the seal may be the one changed
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64), firstEntryId: $first->firstEntryId);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.'));
        $manager->recordVerification($failed);
        $this->assertNull($manager->recordVerification($manager->verify($table, true))->firstEntryId);
        $this->assertNull($manager->recordVerification($manager->verify($table, true))->firstEntryId, 'not the start of an older record');
        $this->assertFalse($this->integrityStatus(Author::class)->isSealed($first->firstEntryId), 'nothing sealed');

        // until a verification of the whole table passes (started after the failure: of two runs started in the same
        // second, a failure wins)
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('+1 minute'));
        $this->assertSame($first->firstEntryId, $manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('+2 minutes'))->firstEntryId);
        $this->assertTrue($this->integrityStatus(Author::class)->isSealed($first->firstEntryId), 'the sealed marks are back');
    }

    public function testARecordThatCannotBeReadIsSkipped(): void
    {
        $this->writeAuthors(1);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $first = $manager->recordVerification($manager->verify($table));
        $second = $manager->recordVerification($manager->verify($table));
        $this->connection()->update($this->verificationTable(), ['data' => '"not an object"'], ['id' => $second->id]);

        $this->assertSame($first->id, $manager->getLastVerification($table)?->id, 'the one before it');
        $this->assertSame($first->id, $this->integrityStatus(Author::class)->lastVerification?->id);

        $this->connection()->executeStatement(\sprintf('UPDATE %s SET data = ?', $this->verificationTable()), ['"not an object"']);
        $this->assertNull($manager->getLastVerification($table));
        $this->assertSame(IntegrityState::NotVerified, $this->integrityStatus(Author::class)->state());
        $this->assertNull($this->integrityStatus(Author::class)->verificationSignature, 'no record, no signature');
        // the next verification is recorded as usual
        $this->assertSame($manager->recordVerification($manager->verify($table))->id, $manager->getLastVerification($table)?->id);
    }

    public function testRecordsThatCannotBeReadDoNotHideAFailedVerification(): void
    {
        $this->writeAuthors(1);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $failed = new IntegrityReport($table);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'changed', 1));
        $row = $manager->recordVerification($failed)->toRow();
        // more rows than one query reads, signed as far as a query can tell
        for ($i = 0; $i <= IntegrityManager::LAST_RECORDS_READ; ++$i) {
            $this->connection()->insert($this->verificationTable(), ['data' => '{'] + $row, ['valid' => ParameterType::BOOLEAN, 'from_last_seal' => ParameterType::BOOLEAN]);
        }

        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
        $this->assertFalse($manager->getLastVerification($table)?->valid);
    }

    public function testTheLastRecordIsTheLatestByTheStartOfItsVerification(): void
    {
        $this->writeAuthors(1);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $failed = new IntegrityReport($table);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'changed', 1));
        // a run that found the change, recorded before a longer run, started earlier, that read the table before it
        $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 10:05:00'));
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-20 10:00:00'));

        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
        $this->assertSame('2026-12-20 10:05:00', $manager->getLastVerification($table)?->verifiedAt->format('Y-m-d H:i:s'));
    }

    public function testVerificationsFromTheLastSealAloneTellTheState(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $manager->seal($table);
        $record = $manager->recordVerification($manager->verify($table, true));
        $this->assertTrue($record->fromLastSeal);

        $this->assertSame($record->id, $manager->getLastVerification($table)?->id);
        $this->assertSame(IntegrityState::Verified, $this->integrityStatus(Author::class)->state());
    }

    public function testTheRecordsBeforeAVerificationOfTheWholeTableAreNotRead(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $older = $manager->recordVerification($manager->verify($table));
        // its signature no longer verifies
        $this->connection()->update($this->verificationTable(), ['violation_count' => 5], ['id' => $older->id]);
        $full = $manager->recordVerification($manager->verify($table));
        $manager->seal($table);

        $this->assertSame($full->firstEntryId, $manager->recordVerification($manager->verify($table, true))->firstEntryId);
    }

    public function testAVerificationOfTheWholeTableWhoseSignatureDoesNotVerifyClearsNoFailure(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $full = $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-19 03:00:00'));
        $manager->seal($table);
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64), firstEntryId: $full->firstEntryId);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00'));
        $manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 04:00:00'));
        // a signed record of the whole table moved between them: its signature no longer verifies
        $this->connection()->insert($this->verificationTable(), ['verified_at' => '2026-12-20 03:30:00'] + $full->toRow(), ['valid' => ParameterType::BOOLEAN, 'from_last_seal' => ParameterType::BOOLEAN]);

        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
        $this->assertNull($manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 05:00:00'))->firstEntryId);
    }

    public function testARunThatCouldNotReadTheTableIsShown(): void
    {
        $this->writeAuthors(1);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $manager->recordVerification($manager->verify($table));
        $unverifiable = new IntegrityReport($table);
        $unverifiable->add(new Violation(ViolationKind::Unverifiable, 'The table could not be verified.'));
        $manager->recordVerification($unverifiable);

        $status = $this->integrityStatus(Author::class);
        $this->assertSame(IntegrityState::Failed, $status->state());
        $this->assertSame([ViolationKind::Unverifiable->value => 1], $status->lastVerification?->violations);
    }

    public function testAFailureStaysUntilAVerificationOfTheWholeTablePasses(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable('2026-12-20 '.$time);
        $first = $manager->recordVerification($manager->verify($table), verifiedAt: $at('01:00:00'));
        $manager->seal($table);
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64), firstEntryId: $first->firstEntryId);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $manager->recordVerification($failed, verifiedAt: $at('02:00:00'));

        // the runs from the seal do not read the entry changed
        $manager->recordVerification($manager->verify($table, true), verifiedAt: $at('03:00:00'));
        $manager->recordVerification($manager->verify($table, true), verifiedAt: $at('04:00:00'));
        $status = $this->integrityStatus(Author::class);
        $this->assertSame(IntegrityState::Failed, $status->state());
        $this->assertSame('2026-12-20 02:00:00', $status->lastVerification?->verifiedAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-20 04:00:00', $status->lastRunAt?->format('Y-m-d H:i:s'), 'the latest run');

        $manager->recordVerification($manager->verify($table), verifiedAt: $at('05:00:00'));
        $manager->recordVerification($manager->verify($table, true), verifiedAt: $at('06:00:00'));
        $this->assertSame(IntegrityState::Verified, $this->integrityStatus(Author::class)->state());
        $this->assertTrue($this->integrityStatus(Author::class)->isSealed((int) $first->firstEntryId));
    }

    public function testOfTwoRunsStartedInTheSameSecondAFailureWins(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $first = $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-19 03:00:00'));
        // the failure, started last, is recorded first; two full runs started in the same second, which read the table
        // before the change, are recorded after it
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64), firstEntryId: $first->firstEntryId);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00.600000'));
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00.100000'));
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00.200000'));

        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
        $this->assertFalse($manager->getLastVerification($table)?->valid);

        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:01'));
        $this->assertSame(IntegrityState::Verified, $this->integrityStatus(Author::class)->state(), 'a run started in the next second');
    }

    public function testAVerificationFromTheLastSealIsNotConfirmedByAFullVerificationOfTheSameSecondAsAFailure(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $first = $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-19 03:00:00'));
        $manager->seal($table);
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64), firstEntryId: $first->firstEntryId);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00'));
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00'));
        $manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 04:00:00'));

        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
        $this->assertNull($manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 05:00:00'))->firstEntryId, 'no start kept');
    }

    public function testARecordDatedInTheFutureIsIgnored(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        // by a host whose clock is a year ahead
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('+1 year'));
        $this->assertNull($manager->getLastVerification($table));

        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64));
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $manager->recordVerification($failed);
        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state(), 'a later failure is not hidden');

        // a clock a little ahead: within the skew allowed
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable(\sprintf('+%d seconds', ChainVerifier::CLOCK_SKEW - 60)));
        $this->assertSame(IntegrityState::Verified, $this->integrityStatus(Author::class)->state());
    }

    public function testAVerificationFromTheLastSealDoesNotHideAFullVerificationThatWasRunningAndFailed(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $first = $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-19 03:00:00'));
        $manager->seal($table);
        // the run from the seal began at 04:00 and was recorded first; the full run began at 03:00 and failed at 05:00
        $partial = $manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 04:00:00'));
        $this->assertSame($first->firstEntryId, $partial->firstEntryId);
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64), firstEntryId: $first->firstEntryId);
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00'));

        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
        $this->assertSame('2026-12-20 03:00:00', $manager->getLastVerification($table)?->verifiedAt->format('Y-m-d H:i:s'));
        $this->assertNull($manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 06:00:00'))->firstEntryId, 'the next run from the seal keeps no start');
        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
    }

    public function testAVerificationFromTheLastSealIsNotHiddenByARecordThatCannotBeRead(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);
        $manager->recordVerification($manager->verify($table), verifiedAt: new \DateTimeImmutable('2026-12-19 03:00:00'));
        $manager->seal($table);
        $partial = $manager->recordVerification($manager->verify($table, true), verifiedAt: new \DateTimeImmutable('2026-12-20 04:00:00'));
        $failed = new IntegrityReport($table, entries: 2, lastEntryId: 2, lastHash: str_repeat('0', 64));
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'The entry was modified.', 1));
        $unreadable = $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 03:30:00'));
        $this->connection()->update($this->verificationTable(), ['data' => '{'], ['id' => $unreadable->id]);

        $this->assertSame($partial->id, $manager->getLastVerification($table)?->id);
        $this->assertSame(IntegrityState::Verified, $this->integrityStatus(Author::class)->state());

        // nor are the records after it
        $manager->recordVerification($failed, verifiedAt: new \DateTimeImmutable('2026-12-20 03:00:00'));
        $this->assertSame(IntegrityState::Failed, $this->integrityStatus(Author::class)->state());
    }

    public function testATableWhoseStatusCannotBeReadIsLeftOut(): void
    {
        $this->writeAuthors(1);
        // the schema of a new version not updated yet
        $this->connection()->executeStatement('DROP TABLE '.$this->verificationTable());

        $this->assertSame([], $this->reader()->getIntegrityStatuses());

        $this->expectException(InvalidArgumentException::class);
        $this->reader()->getIntegrityStatus(Author::class);
    }

    public function testTheErrorOfAStatusThatCannotBeReadHoldsNoSql(): void
    {
        $this->writeAuthors(1);
        $this->connection()->executeStatement('DROP TABLE '.$this->verificationTable());

        try {
            $this->reader()->getIntegrityStatus(Author::class);
            $this->fail('the status cannot be read');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(\sprintf('The integrity status of "%s" cannot be read.', Author::class), $exception->getMessage());
            $this->assertInstanceOf(DBALException::class, $exception->getPrevious());
        }
    }

    public function testInATransactionAStatusThatCannotBeReadLeavesTheTransactionUsable(): void
    {
        $this->writeAuthors(1);
        $connection = $this->connection();
        $connection->executeStatement('DROP TABLE '.$this->verificationTable());

        $connection->beginTransaction();

        try {
            $this->assertSame([], $this->reader()->getIntegrityStatuses());
            // PostgreSQL aborts the transaction on a failed query, unless it ran in a savepoint
            $this->assertSame(1, $connection->fetchOne('SELECT 1'));
        } finally {
            $connection->rollBack();
        }
    }

    public function testInATransactionAbortedByPostgreSqlTheStatusesAreLeftOut(): void
    {
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('PostgreSQL only: the other databases do not abort a transaction on a failed query.');
        }

        $this->writeAuthors(1);
        $connection->beginTransaction();

        try {
            try {
                $connection->executeQuery('SELECT * FROM a_table_that_does_not_exist');
            } catch (DBALException) {
                // the application caught it: the transaction is aborted
            }

            $this->assertSame([], $this->reader()->getIntegrityStatuses());
            $this->assertSame(1, $connection->getTransactionNestingLevel());
            $this->expectException(InvalidArgumentException::class);
            $this->reader()->getIntegrityStatus(Author::class);
        } finally {
            $connection->rollBack();
        }
    }

    public function testWithTheVerifyKeysOnlyAVerificationIsNotRecorded(): void
    {
        $this->writeAuthors(1);
        $this->rebuild(['integrity_signing_key' => null, 'integrity_verify_keys' => [self::keyPair()->publicKey]], keepSchema: true);
        $manager = $this->manager();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('the readers that hold a key read the signed records only');
        $manager->recordVerification($manager->verify($this->auditTable(Author::class)));
    }

    public function testWithoutKeysASignedRecordIsReadUnchecked(): void
    {
        $this->writeAuthors(1);
        $manager = $this->manager();
        $manager->recordVerification($manager->verify($this->auditTable(Author::class)));

        $this->rebuild(['integrity_signing_key' => null], keepSchema: true);
        $status = $this->integrityStatus(Author::class);

        $this->assertNull($status->verificationSignature);
        $this->assertSame(IntegrityState::Verified, $status->state());

        $this->rebuild(['integrity_signing_key' => null, 'integrity_verify_keys' => [KeyPair::generate()->publicKey]], keepSchema: true);
        $status = $this->integrityStatus(Author::class);
        $this->assertSame(SignatureStatus::UnknownKey, $status->verificationSignature);
        $this->assertSame(IntegrityState::Untrusted, $status->state());
    }

    public function testWithoutKeysTheRecordsAreUnsigned(): void
    {
        $this->rebuild(['integrity_signing_key' => null]);
        $this->writeAuthors(1);
        $manager = $this->manager();

        $record = $manager->recordVerification($manager->verify($this->auditTable(Author::class)));

        $this->assertNull($record->signature);
        $status = $this->integrityStatus(Author::class);
        $this->assertSame(SignatureStatus::Unsigned, $status->verificationSignature);
        $this->assertSame(IntegrityState::Verified, $status->state());
    }

    public function testTheLastSealAndTheEntriesWrittenSince(): void
    {
        $this->writeAuthors(3);
        $manager = $this->manager();
        $table = $this->auditTable(Author::class);

        $status = $this->integrityStatus(Author::class);
        $this->assertSame(IntegrityState::NotVerified, $status->state());
        $this->assertNull($status->lastSeal);
        $this->assertSame(3, $status->unsealedEntries);
        $this->assertFalse($status->adoptionInProgress);

        $seal = $manager->seal($table);
        $this->assertInstanceOf(Checkpoint::class, $seal);
        $this->writeAuthors(2);
        $manager->recordVerification($manager->verify($table));

        $status = $this->integrityStatus(Author::class);
        $this->assertSame($seal->id, $status->lastSeal?->id);
        $this->assertSame(2, $status->unsealedEntries);
        $first = $status->lastVerification?->firstEntryId;
        $this->assertNotNull($first);
        $this->assertTrue($status->isSealed($first));
        $this->assertTrue($status->isSealed((int) $seal->entryId));
        $this->assertFalse($status->isSealed((int) $seal->entryId + 1));

        // a redaction is a checkpoint, not a seal
        $manager->recordRedaction($table, (int) $seal->entryId);
        $this->assertSame($seal->id, $this->integrityStatus(Author::class)->lastSeal?->id);
    }

    public function testASealOfAnEmptyTableSealsNoEntry(): void
    {
        $table = $this->auditTable(Author::class);
        $this->assertInstanceOf(Checkpoint::class, $this->manager()->seal($table));
        $this->writeAuthors(2);

        $status = $this->integrityStatus(Author::class);

        $this->assertNull($status->lastSeal);
        $this->assertSame(2, $status->unsealedEntries);
    }

    public function testASealThatDoesNotVerifyIsNoSeal(): void
    {
        $this->writeAuthors(2);
        $manager = $this->manager();
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET entry_id = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), [1_000, $seal->id]);

        $status = $this->integrityStatus(Author::class);

        $this->assertNull($status->lastSeal);
        $this->assertSame(2, $status->unsealedEntries);

        // a value that cannot be encoded again (read back as INF): its payload cannot be the one signed
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET data = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), ['{"x": 1e999}', $seal->id]);
        $this->assertNull($this->integrityStatus(Author::class)->lastSeal);
        $this->assertArrayHasKey(Author::class, $this->reader()->getIntegrityStatuses(), 'not left out');

        // a seal that cannot be read does not hide the state of the table
        $failed = new IntegrityReport($this->auditTable(Author::class));
        $failed->add(new Violation(ViolationKind::ModifiedEntry, 'changed', 1));
        $manager->recordVerification($failed);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET data = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), ['{', $seal->id]);
        $this->assertSame(IntegrityState::Failed, $this->reader()->getIntegrityStatuses()[Author::class]->state());
        $this->assertNull($this->reader()->getIntegrityStatus(Author::class)?->lastSeal);
    }

    public function testTheEntriesWrittenSinceTheLastSealAreCountedUpToALimit(): void
    {
        $this->writeAuthors(1);
        $rows = [];
        for ($i = 0; $i < IntegrityStatus::UNSEALED_COUNT_LIMIT + 10; ++$i) {
            $rows[] = "(2, 'update', 'bulk', '{}', '2026-01-01 00:00:00')";
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->connection()->executeStatement(\sprintf('INSERT INTO %s (schema_version, type, object_id, diffs, created_at) VALUES %s', $this->auditTable(Author::class), implode(', ', $chunk)));
        }

        $status = $this->integrityStatus(Author::class);

        $this->assertSame(IntegrityStatus::UNSEALED_COUNT_LIMIT + 1, $status->unsealedEntries);
        $this->assertTrue($status->hasMoreUnsealedEntries());
    }

    public function testAnAdoptionInProgressIsTold(): void
    {
        $this->writeAuthors(1);
        $this->connection()->executeStatement(\sprintf('UPDATE %s SET adoption = 1 WHERE audit_table = ?', $this->configuration()->getChainTableName()), [$this->auditTable(Author::class)]);

        $this->assertTrue($this->integrityStatus(Author::class)->adoptionInProgress);
    }

    public function testTheStatusesOfTheReadableChainedEntities(): void
    {
        $this->writeAuthors(1);
        $manager = $this->manager();
        $manager->recordVerification($manager->verify($this->auditTable(Vehicle::class)));

        $statuses = $this->reader()->getIntegrityStatuses();

        $this->assertSame([Bike::class, Car::class, Vehicle::class, Author::class], array_keys($statuses), 'Post is not chained');
        $this->assertSame(Car::class, $statuses[Car::class]->entity);
        $this->assertSame($statuses[Vehicle::class]->auditTable, $statuses[Car::class]->auditTable, 'one table');
        $this->assertSame(IntegrityState::Verified, $statuses[Car::class]->state());
        $this->assertSame(IntegrityState::NotVerified, $statuses[Author::class]->state());

        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Author::class !== $entity);
        $this->assertSame([Bike::class, Car::class, Vehicle::class], array_keys($this->reader()->getIntegrityStatuses()));
    }

    public function testTheStatusOfAnEntityFollowsTheAccessRules(): void
    {
        $this->assertNull($this->reader()->getIntegrityStatus(Post::class), 'not chained');

        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Author::class !== $entity);
        $this->expectException(AccessDeniedException::class);

        $this->reader()->getIntegrityStatus(Author::class);
    }

    public function testTheStatusOfAnEntityNotAudited(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->getIntegrityStatus(\stdClass::class);
    }

    public function testWithoutIntegrityThereIsNoStatus(): void
    {
        $this->rebuild(['integrity' => false], [Author::class => ['enabled' => true], Post::class => ['enabled' => true]]);

        $this->assertSame([], $this->reader()->getIntegrityStatuses());
        $this->assertNull($this->reader()->getIntegrityStatus(Author::class));
    }

    public function testTheVerificationTableIsCreatedWithTheOtherIntegrityTables(): void
    {
        $columns = \array_map(
            static fn (Column $column): string => mb_strtolower($column->getObjectName()->getIdentifier()->getValue()),
            $this->connection()->createSchemaManager()->introspectTableColumnsByUnquotedName($this->verificationTable()),
        );

        $this->assertSame(['id', 'audit_table', 'verified_at', 'valid', 'from_last_seal', 'violation_count', 'last_entry_id', 'last_hash', 'data', 'key_id', 'algorithm', 'signature'], $columns);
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
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'integrity' => true],
            Post::class => ['enabled' => true],
            Vehicle::class => ['enabled' => true, 'integrity' => true],
            Car::class => ['enabled' => true, 'integrity' => true],
            Bike::class => ['enabled' => true, 'integrity' => true],
        ]);
    }

    /**
     * Builds the provider and the schema again with other options, the entities of configureEntities() unless given;
     * with $keepSchema, a provider with these options on the entity manager (and database) of the current one.
     *
     * @param array<string, mixed>                     $options
     * @param null|array<string, array<string, mixed>> $entities
     */
    private function rebuild(array $options, ?array $entities = null, bool $keepSchema = false): void
    {
        $this->options = $options + $this->options;
        if ($keepSchema) {
            $entityManager = $this->entityManager();
            $this->provider = new DoctrineProvider($this->createProviderConfiguration($this->options + ['integrity_signing_key' => self::keyPair()->secretKey]));
            $this->createAuditor()->registerProvider($this->provider);
            $this->provider->registerStorageService(new StorageService('default', $entityManager));
            $this->provider->registerAuditingService(new AuditingService('default', $entityManager));
            $this->configureEntities();

            return;
        }

        $this->tearDown();
        $this->createAndInitDoctrineProvider();
        null === $entities ? $this->configureEntities() : $this->provider->getConfiguration()->setEntities($entities);
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
    }

    private function writeAuthors(int $count): void
    {
        $em = $this->entityManager();
        for ($i = 0; $i < $count; ++$i) {
            $em->persist(new Author()->setFullname('John '.$i)->setEmail('john'.$i.'@example.com'));
            $em->flush();
        }
    }

    private function integrityStatus(string $entity): IntegrityStatus
    {
        $status = $this->reader()->getIntegrityStatus($entity);
        $this->assertInstanceOf(IntegrityStatus::class, $status);

        return $status;
    }

    private function manager(): IntegrityManager
    {
        return new IntegrityManager($this->provider);
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }

    private function auditTable(string $entity): string
    {
        $table = new SchemaManager($this->provider)->resolveAuditTableName($entity, $this->configuration());
        \assert(\is_string($table));

        return $table;
    }

    private function verificationTable(): string
    {
        return $this->configuration()->getVerificationTableName();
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
}
