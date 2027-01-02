<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Provider\Doctrine\Persistence\Command\ExportAuditLogsCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Small]
final class ExportAuditLogsCommandTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testExportNdjsonToStdout(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => Author::class]);

        $output = $commandTester->getDisplay();
        $lines = array_filter(explode("\n", mb_trim($output)));
        $this->assertNotEmpty($lines, 'NDJSON output must not be empty.');

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, 'Each NDJSON line must be valid JSON.');
            $this->assertArrayHasKey('id', $decoded);
            $this->assertArrayHasKey('type', $decoded);
            $this->assertArrayHasKey('object_id', $decoded);
            $this->assertArrayHasKey('created_at', $decoded);
        }
    }

    public function testExportJsonToFile(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'audit_export_').'.json';

        try {
            $commandTester = new CommandTester($this->createCommand());
            $commandTester->execute([
                'entity' => Author::class,
                '--format' => 'json',
                '--output' => $tmpFile,
            ]);

            $this->assertFileExists($tmpFile);
            $content = file_get_contents($tmpFile);
            $decoded = json_decode($content, true);
            $this->assertIsArray($decoded, 'JSON output must decode to an array.');
            $this->assertNotEmpty($decoded);
            $this->assertArrayHasKey('type', $decoded[0]);
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function testExportCsvToFile(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'audit_export_').'.csv';

        try {
            $commandTester = new CommandTester($this->createCommand());
            $commandTester->execute([
                'entity' => Author::class,
                '--format' => 'csv',
                '--output' => $tmpFile,
            ]);

            $this->assertFileExists($tmpFile);
            $handle = fopen($tmpFile, 'r');
            $this->assertIsResource($handle);

            $headers = fgetcsv($handle, escape: '');
            $this->assertIsArray($headers);
            $this->assertContains('id', $headers);
            $this->assertContains('type', $headers);
            $this->assertContains('object_id', $headers);

            $row = fgetcsv($handle, escape: '');
            $this->assertIsArray($row, 'CSV must contain at least one data row.');
            fclose($handle);
        } finally {
            if (file_exists($tmpFile)) {
                unlink($tmpFile);
            }
        }
    }

    public function testExportCsvFollowsRfc4180(): void
    {
        // the JSON of the diffs holds \" sequences: a backslash escape would leave their quotes undoubled
        $tag = new Tag();
        $tag->setTitle('say "hi" \\');

        $entityManager = $this->provider->getAuditingServiceForEntity(Tag::class)->getEntityManager();
        $entityManager->persist($tag);
        $entityManager->flush();

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => Tag::class, '--format' => 'csv', '--id' => (string) $tag->getId()]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('say \""hi\"" \\\\', $output);
        $lines = \array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", mb_rtrim($output, "\n")));
        $this->assertCount(2, $lines);
        $row = array_combine($lines[0], $lines[1]);
        $diffs = json_decode((string) $row['diffs'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($diffs);
        $this->assertSame('say "hi" \\', $diffs['title']['new']);
    }

    public function testExportWithEntityFilter(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => Tag::class]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            // Tags only have insert entries (5 tags created)
            $this->assertIsArray($decoded);
        }

        $this->assertNotEmpty($lines, 'Should export at least one Tag audit entry.');
    }

    public function testExportWithIdFilter(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute([
            'entity' => Author::class,
            '--id' => '1',
        ]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertNotEmpty($lines);

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded);
            $this->assertSame('1', $decoded['object_id'], '--id filter must restrict to matching object_id.');
        }
    }

    public function testExportWithDateRange(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute([
            'entity' => Author::class,
            '--from' => '2000-01-01',
            '--to' => '2099-12-31',
        ]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertNotEmpty($lines, 'Wide date range should return all entries.');
    }

    public function testExportWithDateRangeExcludesAll(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute([
            'entity' => Author::class,
            '--from' => '1970-01-01',
            '--to' => '1970-01-02',
        ]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertEmpty($lines, 'Past date range should return no entries.');
    }

    public function testExportDatesAreConvertedToTheTimezoneOfTheAuditor(): void
    {
        // the entries are stored in the timezone of the auditor: a date with an offset is converted to it
        $from = new \DateTimeImmutable('-1 hour')->setTimezone(new \DateTimeZone('Pacific/Kiritimati'))->format(DATE_ATOM);
        $to = new \DateTimeImmutable('+1 hour')->setTimezone(new \DateTimeZone('Pacific/Pago_Pago'))->format(DATE_ATOM);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => Author::class, '--from' => $from, '--to' => $to]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertNotEmpty($lines);
    }

    /**
     * @param array<string, string> $input
     */
    #[TestWith([[]])]
    #[TestWith([['entity' => '']])]
    public function testExportOfEveryEntityLeavesOutTheEntitiesTheUserCannotView(array $input): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(
            static fn (string $entity, string $scope): bool => Author::class !== $entity
        );

        $commandTester = new CommandTester($this->createCommand());
        $exitCode = $commandTester->execute($input, ['capture_stderr_separately' => true]);

        $this->assertSame(0, $exitCode);
        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $reader = new Reader($this->provider);
        $expected = 0;
        foreach ([Post::class, Comment::class, Tag::class] as $entity) {
            $expected += $reader->createQuery($entity, ['page_size' => null])->count();
        }

        $this->assertCount($expected, $lines, 'Every entry but those of the authors is exported.');
        $this->assertStringContainsString(
            preg_replace('/\s+/', '', \sprintf("Entity '%s' may not be viewed by the current user. Skipping.", Author::class)),
            (string) preg_replace('/\s+/', '', $commandTester->getErrorOutput()),
        );
    }

    public function testTheMessagesDoNotMixWithTheEntries(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => \stdClass::class, '--format' => 'json'], ['capture_stderr_separately' => true]);

        $this->assertSame('[]', $commandTester->getDisplay(), 'The standard output holds the entries only.');
        $this->assertStringContainsString('Skipping', $commandTester->getErrorOutput());
    }

    public function testExportRefusesAFromDateLaterThanTheToDate(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => Author::class, '--from' => '2026-02-01', '--to' => '2026-01-31']);

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('must not be later than', $commandTester->getDisplay());

        // the same day as both bounds is the whole day
        $commandTester->execute(['entity' => Author::class, '--from' => '2026-01-31', '--to' => '2026-01-31']);
        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
    }

    public function testExportToADateIncludesTheWholeDay(): void
    {
        // every entry in the last second of the day (only SQLite keeps the microseconds)
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        $createdAt = $connection->getDatabasePlatform() instanceof SQLitePlatform ? '2026-12-31 23:59:59.500000' : '2026-12-31 23:59:59';
        $connection->executeStatement(\sprintf('UPDATE %s SET created_at = ?', new Reader($this->provider)->getEntityAuditTableName(Author::class)), [$createdAt]);
        $today = '2026-12-31';

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['entity' => Author::class, '--from' => $today, '--to' => $today]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertCount(new Reader($this->provider)->createQuery(Author::class, ['page_size' => null])->count(), $lines);

        // with a time, the date is taken as it is
        $commandTester->execute(['entity' => Author::class, '--from' => $today, '--to' => $today.'T00:00:00']);
        $this->assertSame('', mb_trim($commandTester->getDisplay()));
    }

    public function testTheLockIsReleasedWhenTheExportFails(): void
    {
        $this->provider->getConfiguration()->setReadScope(static function (): never {
            throw new \RuntimeException('read scope failure');
        });
        $command = $this->createCommand();

        try {
            new CommandTester($command)->execute(['entity' => Author::class]);
            $this->fail('The failure must be thrown.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('read scope failure', $runtimeException->getMessage());
        }

        $this->provider->getConfiguration()->setReadScope(null);
        $this->assertSame(0, new CommandTester($command)->execute(['entity' => Author::class]));
    }

    public function testExportOfAnEntityTheUserCannotViewWritesNothing(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(
            static fn (string $entity, string $scope): bool => Author::class !== $entity
        );

        $tmpFile = tempnam(sys_get_temp_dir(), 'audit_export_');

        try {
            $commandTester = new CommandTester($this->createCommand());
            $exitCode = $commandTester->execute(['entity' => Author::class, '--format' => 'json', '--output' => $tmpFile]);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('You are not allowed', $commandTester->getDisplay());
            $this->assertSame('', file_get_contents($tmpFile));
        } finally {
            unlink($tmpFile);
        }
    }

    public function testExportAnonymize(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute([
            'entity' => Author::class,
            '--anonymize' => true,
        ]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertNotEmpty($lines);

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded);
            $this->assertNull($decoded['blame_id'], '--anonymize must null out blame_id.');
            $this->assertNull($decoded['blame_user'], '--anonymize must null out blame_user.');
            $this->assertNull($decoded['ip'], '--anonymize must null out ip.');
        }
    }

    public function testExportFailsWithInvalidFormat(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $exitCode = $commandTester->execute([
            'entity' => Author::class,
            '--format' => 'xml',
        ]);

        $this->assertSame(1, $exitCode, 'Invalid format must return failure exit code.');
        $this->assertStringContainsString("Invalid format 'xml'", $commandTester->getDisplay());
    }

    public function testExportFailsWithInvalidFromDate(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $exitCode = $commandTester->execute([
            'entity' => Author::class,
            '--from' => 'not-a-date',
        ]);

        $this->assertSame(1, $exitCode, 'Invalid date must return failure exit code.');
        $this->assertStringContainsString('Invalid date for --from', $commandTester->getDisplay());
    }

    public function testExportFailsWithInvalidToDate(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $exitCode = $commandTester->execute([
            'entity' => Author::class,
            '--to' => 'not-a-date',
        ]);

        $this->assertSame(1, $exitCode, 'Invalid date must return failure exit code.');
        $this->assertStringContainsString('Invalid date for --to', $commandTester->getDisplay());
    }

    public function testExportAllEntitiesWhenNoEntityArgument(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute([]);

        $lines = array_filter(explode("\n", mb_trim($commandTester->getDisplay())));
        $this->assertNotEmpty($lines, 'Export without entity argument must include all auditable entity entries.');

        $types = array_unique(array_column(
            \array_map(static fn (string $line): mixed => json_decode($line, true), $lines),
            'type'
        ));
        $this->assertNotEmpty($types);
    }

    private function createCommand(): ExportAuditLogsCommand
    {
        $command = new ExportAuditLogsCommand();
        $command->setAuditor($this->provider->getAuditor());

        return $command;
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ]);
    }
}
