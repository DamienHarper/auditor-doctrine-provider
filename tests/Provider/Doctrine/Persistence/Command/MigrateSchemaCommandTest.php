<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Command;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Doctrine\Persistence\Command\MigrateSchemaCommand;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\SchemaHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Provider\Service\StorageServiceInterface;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\DummyEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerAnnotationEntity;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Ulid;

/**
 * @internal
 */
#[Small]
final class MigrateSchemaCommandTest extends TestCase
{
    use LockableTrait;
    use SchemaSetupTrait;

    protected function setUp(): void
    {
        // provider with 1 em for both storage and auditing
        $this->createAndInitDoctrineProvider();

        // declare audited entities
        $this->configureEntities();

        // setup entity schema + audit tables (v2 format)
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();
    }

    public function testExecuteNothingToMigrateWhenAlreadyAtV2(): void
    {
        // Audit tables were created with the current SchemaHelper (v2 format),
        // so the migration command should find nothing to do.
        $command = $this->createCommand();
        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('All audit tables are already at schema version 2', $output);
    }

    #[Depends('testExecuteNothingToMigrateWhenAlreadyAtV2')]
    public function testExecuteFailsWhileLocked(): void
    {
        $this->lock('audit:schema:migrate');

        $command = $this->createCommand();
        $commandTester = new CommandTester($command);
        $this->assertSame(Command::FAILURE, $commandTester->execute([]), 'A run that did nothing must not report a success.');

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('The command is already running in another process.', $output);

        $this->release();
    }

    #[Depends('testExecuteNothingToMigrateWhenAlreadyAtV2')]
    public function testExecuteWithLegacySchemaDumpsSql(): void
    {
        // Simulate a v1 table by removing schema_version and adding transaction_hash
        $this->simulateLegacySchema();

        $command = $this->createCommand();
        $commandTester = new CommandTester($command);
        $commandTester->execute(['--dump-sql' => true]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('The following SQL statements will be executed:', $output);
        // Existing rows are marked as legacy rows by the statement that adds the column.
        $this->assertMatchesRegularExpression('/schema_version SMALLINT[^;]*DEFAULT 1\b/i', $output);
    }

    #[Depends('testExecuteWithLegacySchemaDumpsSql')]
    public function testExecuteWithLegacySchemaAndForce(): void
    {
        // Simulate a v1 table by removing schema_version and adding transaction_hash
        $this->simulateLegacySchema();

        $command = $this->createCommand();
        $commandTester = new CommandTester($command);
        $commandTester->execute(['--force' => true]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Step done. The migration is not complete', $output);
    }

    #[Depends('testExecuteWithLegacySchemaAndForce')]
    public function testExecuteWithLegacySchemaWithoutForcePrintsCaution(): void
    {
        // Simulate a v1 table by removing schema_version and adding transaction_hash
        $this->simulateLegacySchema();

        $command = $this->createCommand();
        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('--force', $output);
        $this->assertStringContainsString('--dump-sql', $output);
    }

    public function testConvertDiffsReusesLegacyInsertSource(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'insert', '90', [
            '@source' => ['id' => 90, 'class' => Post::class, 'label' => 'First post', 'table' => 'post'],
            'title' => ['new' => 'First post'],
            'author_id' => ['new' => ['id' => 1, 'class' => Author::class, 'label' => 'John', 'table' => 'author']],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => 90, 'class' => Post::class, 'label' => 'First post', 'table' => 'post'],
            'changes' => [
                'title' => ['new' => 'First post', 'old' => null],
                'author_id' => ['new' => ['id' => 1, 'class' => Author::class, 'label' => 'John', 'table' => 'author'], 'old' => null],
            ],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsBuildsSourceFromEntityWhenLegacyInsertHasNoSource(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'insert', '7', [
            'title' => ['new' => 'Untitled'],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '7', 'class' => Post::class, 'label' => Post::class.'#7', 'table' => 'post'],
            'changes' => [
                'title' => ['new' => 'Untitled', 'old' => null],
            ],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsKeepsLegacyInsertJsonDeepDiff(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'insert', '90', [
            '@source' => ['id' => 90, 'class' => Post::class, 'label' => 'First post', 'table' => 'post'],
            'title' => ['new' => 'First post'],
            'settings' => [
                'theme' => ['new' => 'dark'],
                'notifications' => ['email' => ['new' => true]],
            ],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => 90, 'class' => Post::class, 'label' => 'First post', 'table' => 'post'],
            'changes' => [
                'title' => ['new' => 'First post', 'old' => null],
                'settings' => [
                    'theme' => ['new' => 'dark'],
                    'notifications' => ['email' => ['new' => true]],
                ],
            ],
            'deep_diffs' => ['settings'],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsKeepsLegacyUpdateJsonDeepDiff(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'update', '90', [
            'title' => ['new' => 'Second title', 'old' => 'First title'],
            'settings' => [
                'theme' => ['new' => 'dark', 'old' => 'light'],
                'lang' => ['old' => 'fr'],
                'notifications' => ['email' => ['new' => true]],
            ],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => Post::class, 'label' => Post::class.'#90', 'table' => 'post'],
            'changes' => [
                'title' => ['new' => 'Second title', 'old' => 'First title'],
                'settings' => [
                    'theme' => ['new' => 'dark', 'old' => 'light'],
                    'lang' => ['old' => 'fr'],
                    'notifications' => ['email' => ['new' => true]],
                ],
            ],
            'deep_diffs' => ['settings'],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    /**
     * A JSON value whose root only has a "new" key ({"new": "dark"}) yields the deep diff
     * {"new": {"new": "dark"}}, shaped like the field diff of an association ({"new": summary}).
     * The entity metadata tells them apart.
     */
    public function testConvertDiffsKeepsLegacyInsertJsonDeepDiffWithNewKeyAtRoot(): void
    {
        $this->simulateLegacySchema('dummy_entity_audit');
        $id = $this->insertLegacyRow('dummy_entity_audit', 'insert', '90', [
            'label' => ['new' => 'label'],
            'json_array' => ['new' => ['new' => 'dark']],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => DummyEntity::class, 'label' => DummyEntity::class.'#90', 'table' => 'dummy_entity'],
            'changes' => [
                'label' => ['new' => 'label', 'old' => null],
                'json_array' => ['new' => ['new' => 'dark']],
            ],
            'deep_diffs' => ['json_array'],
        ], $this->fetchConvertedDiffs('dummy_entity_audit', $id));
    }

    /**
     * {"new": 1} updated to {"new": 2} yields the deep diff {"new": {"new": 2, "old": 1}}.
     */
    public function testConvertDiffsKeepsLegacyUpdateJsonDeepDiffWithNewKeyAtRoot(): void
    {
        $this->simulateLegacySchema('dummy_entity_audit');
        $id = $this->insertLegacyRow('dummy_entity_audit', 'update', '90', [
            'json_array' => ['new' => ['new' => 2, 'old' => 1]],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => DummyEntity::class, 'label' => DummyEntity::class.'#90', 'table' => 'dummy_entity'],
            'changes' => [
                'json_array' => ['new' => ['new' => 2, 'old' => 1]],
            ],
            'deep_diffs' => ['json_array'],
        ], $this->fetchConvertedDiffs('dummy_entity_audit', $id));
    }

    /**
     * A JSON field whose value went from a scalar to an array got a field diff: it stays one.
     */
    public function testConvertDiffsNormalizesLegacyJsonFieldDiff(): void
    {
        $this->simulateLegacySchema('dummy_entity_audit');
        $id = $this->insertLegacyRow('dummy_entity_audit', 'update', '90', [
            'json_array' => ['old' => 'scalar', 'new' => ['new' => 1]],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => DummyEntity::class, 'label' => DummyEntity::class.'#90', 'table' => 'dummy_entity'],
            'changes' => [
                'json_array' => ['new' => ['new' => 1], 'old' => 'scalar'],
            ],
        ], $this->fetchConvertedDiffs('dummy_entity_audit', $id));
    }

    /**
     * Before auditor 3.2.0, a JSON field got a field diff holding both whole values, never a deep diff: it stays a
     * field diff, even though both of its sides are arrays.
     */
    public function testConvertDiffsKeepsAJsonFieldDiffWrittenBeforeAuditor32(): void
    {
        $this->simulateLegacySchema('dummy_entity_audit');
        $id = $this->insertLegacyRow('dummy_entity_audit', 'update', '90', [
            'json_array' => ['old' => ['theme' => 'dark', 'list' => [1, 2]], 'new' => ['theme' => 'light', 'list' => [1, 2, 3]]],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => DummyEntity::class, 'label' => DummyEntity::class.'#90', 'table' => 'dummy_entity'],
            'changes' => [
                'json_array' => ['new' => ['theme' => 'light', 'list' => [1, 2, 3]], 'old' => ['theme' => 'dark', 'list' => [1, 2]]],
            ],
        ], $this->fetchConvertedDiffs('dummy_entity_audit', $id));
    }

    /**
     * A field diff written before auditor 3.2.0 whose values only hold empty arrays ([] to {"filters": []}) is not a
     * deep diff: a deep diff with both sides holds at least one change.
     */
    public function testConvertDiffsKeepsAFieldDiffOfEmptyArraysWrittenBeforeAuditor32(): void
    {
        $this->simulateLegacySchema('dummy_entity_audit');
        $id = $this->insertLegacyRow('dummy_entity_audit', 'update', '90', [
            'json_array' => ['new' => ['filters' => []], 'old' => []],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => DummyEntity::class, 'label' => DummyEntity::class.'#90', 'table' => 'dummy_entity'],
            'changes' => [
                'json_array' => ['new' => ['filters' => []], 'old' => []],
            ],
        ], $this->fetchConvertedDiffs('dummy_entity_audit', $id));
    }

    /**
     * {"new": []} inserted yields the deep diff {"new": []}: 1.x writes an empty JSON array as is.
     */
    public function testConvertDiffsKeepsADeepDiffHoldingAnEmptyArray(): void
    {
        $this->simulateLegacySchema('dummy_entity_audit');
        $id = $this->insertLegacyRow('dummy_entity_audit', 'insert', '90', [
            'json_array' => ['new' => []],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => DummyEntity::class, 'label' => DummyEntity::class.'#90', 'table' => 'dummy_entity'],
            'changes' => [
                'json_array' => ['new' => []],
            ],
            'deep_diffs' => ['json_array'],
        ], $this->fetchConvertedDiffs('dummy_entity_audit', $id));
    }

    /**
     * A table already rid of its legacy columns but still holding unconverted diffs is converted along with the legacy
     * tables, not only once no legacy table is left.
     */
    public function testConvertDiffsAlsoConvertsTablesWithoutLegacyColumns(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $connection->insert('comment_audit', [
            'schema_version' => 1,
            'type' => 'update',
            'object_id' => '1',
            'transaction_id' => '01HXYZ1234567890ABCDEFGHIJ',
            'diffs' => json_encode(['body' => ['old' => 'Old', 'new' => 'New']], JSON_THROW_ON_ERROR),
            'created_at' => '2024-01-01 00:00:00',
        ]);
        $id = (int) $connection->lastInsertId();

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-all' => true]));

        $this->assertSameDiffs(['body' => ['new' => 'New', 'old' => 'Old']], $this->fetchConvertedDiffs('comment_audit', $id)['changes'] ?? null);
    }

    /**
     * The field diff of an association ({"new": summary}) only holds arrays: it stays a field diff.
     */
    public function testConvertDiffsNormalizesLegacyAssociationFieldDiff(): void
    {
        $this->simulateLegacySchema('post_audit');
        $author = ['id' => 1, 'class' => Author::class, 'label' => 'An author', 'table' => 'author'];
        $id = $this->insertLegacyRow('post_audit', 'update', '90', [
            'author' => ['new' => $author],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => Post::class, 'label' => Post::class.'#90', 'table' => 'post'],
            'changes' => [
                'author' => ['new' => $author, 'old' => null],
            ],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsBuildsSourceFromEntityForLegacyUpdate(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'update', '12', [
            'title' => ['old' => 'Draft', 'new' => 'Final'],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '12', 'class' => Post::class, 'label' => Post::class.'#12', 'table' => 'post'],
            'changes' => [
                'title' => ['new' => 'Final', 'old' => 'Draft'],
            ],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsUsesDiscriminatorAsClassForSingleTableInheritance(): void
    {
        $this->simulateLegacySchema('vehicle_audit');
        $id = $this->insertLegacyRow('vehicle_audit', 'update', '3', [
            'wheels' => ['old' => 4, 'new' => 3],
        ], Car::class);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '3', 'class' => Car::class, 'label' => Car::class.'#3', 'table' => 'vehicle'],
            'changes' => [
                'wheels' => ['new' => 3, 'old' => 4],
            ],
        ], $this->fetchConvertedDiffs('vehicle_audit', $id));
    }

    public function testConvertDiffsLeavesClassEmptyWhenSeveralEntitiesShareTheAuditTable(): void
    {
        $this->simulateLegacySchema('vehicle_audit');
        $id = $this->insertLegacyRow('vehicle_audit', 'update', '3', [
            'wheels' => ['old' => 4, 'new' => 3],
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '3', 'class' => '', 'label' => '', 'table' => 'vehicle'],
            'changes' => [
                'wheels' => ['new' => 3, 'old' => 4],
            ],
        ], $this->fetchConvertedDiffs('vehicle_audit', $id));
    }

    public function testConvertDiffsKeepsLegacyRemoveSummaryAsSource(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'remove', '90', [
            'id' => 90, 'class' => Post::class, 'label' => 'First post', 'table' => 'post',
        ]);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => 90, 'class' => Post::class, 'label' => 'First post', 'table' => 'post'],
            'changes' => [],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsBuildsSourceFromEntityWhenLegacyRemoveIsEmpty(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'remove', '90', []);

        $this->executeConvertDiffs();

        $this->assertSameDiffs([
            'source' => ['id' => '90', 'class' => Post::class, 'label' => Post::class.'#90', 'table' => 'post'],
            'changes' => [],
        ], $this->fetchConvertedDiffs('post_audit', $id));
    }

    public function testConvertDiffsConvertsEveryRowAcrossBatchesAndResumes(): void
    {
        // More rows than one batch (500), converted by a limited run ending in the middle of the second
        // batch, then by a run that resumes after the rows already converted.
        $this->simulateLegacySchema('post_audit');
        $ids = [];
        for ($i = 1; $i <= 1_201; ++$i) {
            $ids[] = $this->insertLegacyRow('post_audit', 'update', (string) $i, ['title' => ['old' => 'Old '.$i, 'new' => 'New '.$i]]);
        }

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-diffs' => true, '--limit' => '700']);
        $this->assertStringContainsString('Step done. The migration is not complete', $commandTester->getDisplay(true));

        $connection = $this->auditConnection();
        $this->assertSame(
            \array_slice($ids, 0, 700),
            \array_map(\intval(...), $connection->fetchFirstColumn('SELECT id FROM post_audit WHERE schema_version = 2 ORDER BY id')),
        );

        $this->executeConvertDiffs();

        $this->assertSame(1_201, (int) $connection->fetchOne('SELECT COUNT(*) FROM post_audit WHERE schema_version = 2'));
        foreach ([0, 499, 500, 699, 700, 1_200] as $index) {
            $number = $index + 1;
            $changes = $this->fetchConvertedDiffs('post_audit', $ids[$index])['changes'] ?? null;
            $this->assertIsArray($changes);
            $this->assertSameDiffs(['title' => ['new' => 'New '.$number, 'old' => 'Old '.$number]], $changes);
        }
    }

    /**
     * A row whose diffs cannot be converted without losing or misreading them is left as it is, reported, and
     * does not stop the conversion of the others.
     */
    public function testConvertDiffsLeavesUnconvertibleRowsAsTheyAre(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $before = $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'Old', 'new' => 'New']]);
        $scalar = $this->insertLegacyRow('post_audit', 'update', '2', []);
        $connection->update('post_audit', ['diffs' => '"a JSON string"'], ['id' => $scalar]);
        $fieldNotAnObject = $this->insertLegacyRow('post_audit', 'update', '3', ['title' => 'not a field diff']);
        $unknownType = $this->insertLegacyRow('post_audit', 'merge', '4', ['title' => ['new' => 'Merged']]);
        $unconvertible = [$scalar, $fieldNotAnObject, $unknownType];

        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // native JSON columns reject an invalid value on insert
            $invalid = $this->insertLegacyRow('post_audit', 'update', '5', []);
            $connection->update('post_audit', ['diffs' => '{not json'], ['id' => $invalid]);
            $unconvertible[] = $invalid;
        }

        $after = $this->insertLegacyRow('post_audit', 'update', '6', ['title' => ['old' => 'Old', 'new' => 'New']]);
        $legacyDiffs = \array_map(static fn (int $id): mixed => $connection->fetchOne('SELECT diffs FROM post_audit WHERE id = ?', [$id]), $unconvertible);

        $commandTester = new CommandTester($this->createCommand());
        $exitCode = $commandTester->execute(['--force' => true, '--convert-all' => true]);
        $display = $commandTester->getDisplay(true);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('could not be converted', $display);
        $this->assertStringContainsString(implode(', ', $unconvertible), $display);
        foreach ($unconvertible as $i => $id) {
            $this->assertSame(1, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [$id]));
            $this->assertSame($legacyDiffs[$i], $connection->fetchOne('SELECT diffs FROM post_audit WHERE id = ?', [$id]), 'An unconvertible row must be left as it is.');
        }

        foreach ([$before, $after] as $id) {
            $this->assertSame(2, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [$id]));
        }

        // the check of the upgrade guide reports them
        $commandTester->execute([]);
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('still have legacy diffs', $commandTester->getDisplay(true));
    }

    /**
     * --force alone keeps transaction_hash: it is only dropped once converted, or with --drop-transaction-hash.
     */
    public function testUnconvertedTransactionHashIsOnlyDroppedOnRequest(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true]));
        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'), '--force alone must keep transaction_hash.');
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('blame_user'), 'The migrated blame columns are dropped.');
        $this->assertStringContainsString('transaction_hash has been kept', $commandTester->getDisplay(true));

        $this->assertSame(Command::FAILURE, $commandTester->execute(['--force' => true, '--convert-all' => true, '--drop-transaction-hash' => true]), 'Converting and dropping without conversion contradict each other.');

        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--drop-transaction-hash' => true]));
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertStringContainsString('dropped without conversion', $commandTester->getDisplay(true));
    }

    /**
     * After a run that keeps transaction_hash, the check without options must not report "nothing to migrate".
     */
    public function testCheckFailsWhileTransactionHashIsKept(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $commandTester = new CommandTester($this->createCommand());
        foreach ([['--force' => true], ['--force' => true, '--convert-diffs' => true]] as $options) {
            $this->assertSame(Command::SUCCESS, $commandTester->execute($options));
            $this->assertStringContainsString('Step done. The migration is not complete', $commandTester->getDisplay(true));

            $this->assertSame(Command::FAILURE, $commandTester->execute([]), 'The check must fail while transaction_hash is kept.');
            $this->assertStringContainsString('still have transaction_hash', $commandTester->getDisplay(true));
        }
    }

    public function testLimitNeedsAConversionAndNoDrop(): void
    {
        $this->simulateLegacySchema('post_audit');

        foreach ([['--force' => true, '--limit' => '10'], ['--force' => true, '--convert-diffs' => true, '--drop-transaction-hash' => true, '--limit' => '10']] as $options) {
            $commandTester = new CommandTester($this->createCommand());
            $this->assertSame(Command::FAILURE, $commandTester->execute($options));
            $this->assertStringContainsString('--limit limits the conversions', $commandTester->getDisplay(true));
        }

        $this->assertFalse($this->auditTable('post_audit')->hasColumn('schema_version'), 'Nothing must have been migrated.');
    }

    /**
     * In a table being migrated, a row whose transaction_hash is not converted yet is found by that hash.
     */
    public function testUnconvertedTransactionIsFoundByItsHash(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'a', 'new' => 'b']]);
        $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'b', 'new' => 'c']]);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-diffs' => true]));
        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'));

        $audits = new Reader($this->provider)->getAuditsByTransactionId(sha1('post_auditupdate1'));
        $this->assertCount(2, $audits[Post::class] ?? []);

        // a row already converted belongs to its ULID, not to its legacy hash any more
        $connection = $this->auditConnection();
        $converted = (int) $connection->fetchOne('SELECT MIN(id) FROM post_audit');
        $connection->update('post_audit', ['transaction_id' => '01HXYZ1234567890ABCDEFGHIJ'], ['id' => $converted]);
        $audits = new Reader($this->provider)->getAuditsByTransactionId(sha1('post_auditupdate1'));
        $this->assertCount(1, $audits[Post::class] ?? []);
        $this->assertNotSame($converted, $audits[Post::class][0]->id);
    }

    /**
     * The converted diffs are escaped like the ones the provider writes: ASCII only, whatever the column charset.
     */
    public function testConvertedDiffsAreEscaped(): void
    {
        $platform = $this->auditConnection()->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform || ($platform instanceof MySQLPlatform && !$platform instanceof MariaDBPlatform)) {
            $this->markTestSkipped('A native JSON column returns the JSON it stores in its own form.');
        }

        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'Zoë', 'new' => '🚀 中文']]);

        $this->executeConvertDiffs();

        $diffs = $this->auditConnection()->fetchOne('SELECT diffs FROM post_audit WHERE id = ?', [$id]);
        $this->assertIsString($diffs);
        $this->assertMatchesRegularExpression('/^[\x00-\x7F]*$/', $diffs);
        $this->assertSameDiffs(['title' => ['new' => '🚀 中文', 'old' => 'Zoë']], $this->fetchConvertedDiffs('post_audit', $id)['changes'] ?? null);
    }

    /**
     * --limit counts converted rows: a row left unconverted, read again by every run, does not use it up.
     */
    public function testUnconvertibleRowsDoNotUseUpTheLimit(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $unconvertible = $this->insertLegacyRow('post_audit', 'merge', '1', ['title' => ['new' => 'Merged']]);
        $convertible = $this->insertLegacyRow('post_audit', 'update', '2', ['title' => ['old' => 'Old', 'new' => 'New']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-diffs' => true, '--limit' => '1']);

        $this->assertSame(1, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [$unconvertible]));
        $this->assertSame(2, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [$convertible]), 'The limit must go to a row that can be converted.');
    }

    public function testLimitMustBeAPositiveInteger(): void
    {
        $this->simulateLegacySchema('post_audit');

        foreach (['0', '-5', 'abc', '1.5'] as $limit) {
            $commandTester = new CommandTester($this->createCommand());
            $this->assertSame(Command::FAILURE, $commandTester->execute(['--force' => true, '--convert-all' => true, '--limit' => $limit]), '--limit='.$limit);
            $this->assertStringContainsString('--limit must be a positive integer', $commandTester->getDisplay(true));
        }

        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'), 'Nothing must have been migrated.');
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('schema_version'), 'Nothing must have been migrated.');
    }

    /**
     * A table that lost transaction_hash (to a Doctrine migration, say) but kept the legacy blame columns is still
     * a legacy table: the blame is migrated before the columns are dropped, and audit:schema:update refuses to run.
     */
    public function testTableWithLegacyBlameColumnsOnlyIsMigrated(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $id = $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);
        $connection->update('post_audit', ['blame_user' => 'dark.vador', 'ip' => '1.2.3.4'], ['id' => $id]);
        foreach ($this->auditTable('post_audit')->getIndexes() as $index) {
            if (\in_array('transaction_hash', \array_map(static fn ($column): string => $column->getColumnName()->getIdentifier()->getValue(), $index->getIndexedColumns()), true)) {
                $connection->executeStatement($connection->getDatabasePlatform()->getDropIndexSQL($index->getObjectName()->toSQL($connection->getDatabasePlatform()), 'post_audit'));
            }
        }

        $connection->executeStatement('ALTER TABLE post_audit DROP COLUMN transaction_hash');

        $updater = new SchemaManager($this->provider);
        $this->assertContains('post_audit', $updater->collectLegacyAuditTables(), 'audit:schema:update must refuse to run.');

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-all' => true]));
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('blame_user'));
        $this->assertSame(2, $this->schemaVersionDefault('post_audit'), 'Dropping the blame columns drops the last legacy column.');
        $blame = json_decode((string) $connection->fetchOne('SELECT blame FROM post_audit WHERE id = ?', [$id]), true);
        $this->assertIsArray($blame);
        $this->assertSame('dark.vador', $blame['username']);
        $this->assertSame('1.2.3.4', $blame['ip']);
    }

    public function testLimitedTransactionHashConversionKeepsTheTransactionHashIndex(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->createLegacyTransactionHashIndex('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);
        $this->insertLegacyRow('post_audit', 'insert', '2', ['title' => ['new' => 'Second']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true, '--limit' => '1']);

        $this->assertStringContainsString('Step done. The migration is not complete', $commandTester->getDisplay(true));
        $this->assertTrue($this->hasLegacyTransactionHashIndex('post_audit'), 'The conversion must still find rows by transaction_hash through its index.');
        $this->assertSame(1, (int) $this->auditConnection()->fetchOne('SELECT COUNT(*) FROM post_audit WHERE transaction_id IS NOT NULL'));
    }

    public function testDiffsConversionAloneKeepsTheTransactionHashIndex(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->createLegacyTransactionHashIndex('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $this->executeConvertDiffs();

        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertTrue($this->hasLegacyTransactionHashIndex('post_audit'), 'A later --convert-transaction-hash run needs the transaction_hash index.');
    }

    public function testCompleteMigrationDropsTheTransactionHashIndexWithItsColumn(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->createLegacyTransactionHashIndex('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);
        $this->insertLegacyRow('post_audit', 'insert', '2', ['title' => ['new' => 'Second']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]);

        $this->assertMatchesRegularExpression('/(\[OK\] Audit schema migration completed successfully!|Step done\. The migration is not complete)/', $commandTester->getDisplay());
        $this->assertFalse($this->hasLegacyTransactionHashIndex('post_audit'));
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertSame(0, (int) $this->auditConnection()->fetchOne('SELECT COUNT(*) FROM post_audit WHERE transaction_id IS NULL'));
    }

    public function testInterruptedTransactionHashConversionKeepsTheTransactionGroupedAcrossTables(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->simulateLegacySchema('comment_audit');
        $postRow = $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);
        $commentRow = $this->insertLegacyRow('comment_audit', 'insert', '1', ['body' => ['new' => 'Hello']]);

        // Both rows were written by the same flush; a previous run converted post_audit, then stopped.
        $connection = $this->auditConnection();
        $connection->executeStatement('ALTER TABLE post_audit ADD COLUMN transaction_id CHAR(26)');
        $connection->executeStatement('UPDATE comment_audit SET transaction_hash = ? WHERE id = ?', ['shared-hash', $commentRow]);
        $connection->executeStatement('UPDATE post_audit SET transaction_hash = ?, transaction_id = ? WHERE id = ?', ['shared-hash', '01JZZZZZZZZZZZZZZZZZZZZZZZ', $postRow]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]);

        $this->assertMatchesRegularExpression('/(\[OK\] Audit schema migration completed successfully!|Step done\. The migration is not complete)/', $commandTester->getDisplay());
        $this->assertSame('01JZZZZZZZZZZZZZZZZZZZZZZZ', $connection->fetchOne('SELECT transaction_id FROM comment_audit WHERE id = ?', [$commentRow]));
    }

    /**
     * The ULID of a legacy transaction carries the date of the transaction (its earliest entry), not the date of the
     * migration: the viewer shows it on the page of an action.
     */
    #[DataProvider('provideConvertedTransactionIdCarriesTheDateOfItsTransactionCases')]
    public function testConvertedTransactionIdCarriesTheDateOfItsTransaction(string $timezone): void
    {
        // the provider of this test, registered to an auditor whose entries are written in that timezone
        $auditor = new Auditor($this->createAuditorConfiguration(['timezone' => $timezone]), new EventDispatcher());
        $auditor->registerProvider($this->provider);

        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $first = $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'a', 'new' => 'b']]);
        $second = $this->insertLegacyRow('post_audit', 'update', '2', ['title' => ['old' => 'c', 'new' => 'd']]);
        $connection->executeStatement('UPDATE post_audit SET transaction_hash = ?, created_at = ? WHERE id = ?', ['one-transaction', '2023-05-17 10:42:13', $first]);
        $connection->executeStatement('UPDATE post_audit SET transaction_hash = ?, created_at = ? WHERE id = ?', ['one-transaction', '2023-05-17 10:42:14', $second]);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]));

        $ulids = array_unique($connection->fetchFirstColumn('SELECT transaction_id FROM post_audit WHERE id IN (?, ?)', [$first, $second]));
        $this->assertCount(1, $ulids);
        $ulid = reset($ulids);
        $this->assertIsString($ulid);
        $this->assertTrue(Ulid::isValid($ulid));
        $this->assertSame(
            new \DateTimeImmutable('2023-05-17 10:42:13', new \DateTimeZone($timezone))->getTimestamp(),
            Ulid::fromString($ulid)->getDateTime()->getTimestamp(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideConvertedTransactionIdCarriesTheDateOfItsTransactionCases(): iterable
    {
        yield 'UTC' => ['UTC'];

        // 08:42:13 UTC: a conversion that read the dates as UTC would be two hours late
        yield 'Europe/Paris' => ['Europe/Paris'];
    }

    /**
     * A transaction spread over the first and the last of three tables, and not the one in between, keeps one ULID:
     * the last table looks it up in every table converted before, not only in the previous one.
     */
    public function testTransactionSkippingATableKeepsOneUlid(): void
    {
        foreach (['post_audit', 'comment_audit', 'tag_audit'] as $tableName) {
            $this->simulateLegacySchema($tableName);
        }

        $connection = $this->auditConnection();
        $postRow = $this->insertLegacyRow('post_audit', 'insert', 'shared', ['title' => ['new' => 'Shared']]);
        $tagRow = $this->insertLegacyRow('tag_audit', 'insert', 'shared', ['title' => ['new' => 'Shared']]);
        $connection->executeStatement('UPDATE post_audit SET transaction_hash = ? WHERE id = ?', ['shared-hash', $postRow]);
        $connection->executeStatement('UPDATE tag_audit SET transaction_hash = ? WHERE id = ?', ['shared-hash', $tagRow]);
        // posts converted first (5 hashes), then comments (3), then tags (1)
        for ($i = 1; $i <= 4; ++$i) {
            $this->insertLegacyRow('post_audit', 'insert', (string) $i, ['title' => ['new' => 'Post '.$i]]);
        }

        for ($i = 1; $i <= 3; ++$i) {
            $this->insertLegacyRow('comment_audit', 'insert', (string) $i, ['body' => ['new' => 'Comment '.$i]]);
        }

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]), $commandTester->getDisplay(true));

        $postUlid = $connection->fetchOne('SELECT transaction_id FROM post_audit WHERE id = ?', [$postRow]);
        $this->assertIsString($postUlid);
        $this->assertSame($postUlid, $connection->fetchOne('SELECT transaction_id FROM tag_audit WHERE id = ?', [$tagRow]));
        $this->assertSame(8, (int) $connection->fetchOne('SELECT COUNT(*) FROM (SELECT transaction_id FROM post_audit UNION SELECT transaction_id FROM comment_audit UNION SELECT transaction_id FROM tag_audit) t'));
    }

    /**
     * The converted diffs of a batch are written by statements of at most MAX_PARAMETERS parameters and
     * MAX_STATEMENT_BYTES bytes of values (max_allowed_packet on MySQL and MariaDB); a larger row gets one of its own.
     */
    public function testConvertedDiffsAreWrittenByStatementsOfBoundedSize(): void
    {
        $chunk = new \ReflectionMethod(MigrateSchemaCommand::class, 'chunkConvertedDiffs');
        $command = $this->createCommand();
        $row = static fn (int $id, int $bytes): array => ['id' => $id, 'diffs' => str_repeat('x', $bytes), 'blame' => null];

        // by the number of parameters: 3 per row (300 rows), 5 with the blame (180 rows)
        $small = \array_map(static fn (int $id): array => $row($id, 10), range(1, 500));
        $this->assertSame([300, 200], \array_map(\count(...), $chunk->invoke($command, $small, false)));
        $this->assertSame([180, 180, 140], \array_map(\count(...), $chunk->invoke($command, $small, true)));

        // by the size of the values: 4 MiB per statement, a larger row alone
        $mib = 1_024 * 1_024;
        $large = [$row(1, 3 * $mib), $row(2, $mib), $row(3, 1), $row(4, 5 * $mib), $row(5, 1)];
        $this->assertSame([[1, 2], [3], [4], [5]], \array_map(static fn (array $statement): array => array_column($statement, 'id'), $chunk->invoke($command, $large, false)));
    }

    /**
     * A legacy blame that cannot be encoded in JSON by PHP (invalid UTF-8) does not stop the conversion: the blame
     * phase writes it in SQL, as before.
     */
    public function testBlameThatCannotBeEncodedIsLeftToTheBlamePhase(): void
    {
        $connection = $this->auditConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('MySQL, MariaDB and PostgreSQL reject invalid UTF-8 in a text column.');
        }

        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'Old', 'new' => 'New']]);
        $connection->executeStatement('UPDATE post_audit SET blame_user = ?, ip = ? WHERE id = ?', ["dark.vador\xff", '1.2.3.4', $id]);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-all' => true]), $commandTester->getDisplay(true));

        $this->assertSame(2, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [$id]));
        $this->assertNotNull($connection->fetchOne('SELECT blame FROM post_audit WHERE id = ?', [$id]), 'The blame phase writes the blame.');
    }

    /**
     * A legacy transaction spread over several tables gets one ULID, whichever table is converted first: the tables
     * are converted from the one with the most transactions to the one with the fewest.
     */
    #[DataProvider('provideTransactionSpreadOverTablesKeepsOneUlidCases')]
    public function testTransactionSpreadOverTablesKeepsOneUlid(int $otherPostTransactions, int $otherCommentTransactions): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->simulateLegacySchema('comment_audit');
        $connection = $this->auditConnection();

        $postRow = $this->insertLegacyRow('post_audit', 'insert', 'shared', ['title' => ['new' => 'Shared']]);
        $commentRow = $this->insertLegacyRow('comment_audit', 'insert', 'shared', ['body' => ['new' => 'Shared']]);
        $connection->executeStatement('UPDATE post_audit SET transaction_hash = ? WHERE id = ?', ['shared-hash', $postRow]);
        $connection->executeStatement('UPDATE comment_audit SET transaction_hash = ? WHERE id = ?', ['shared-hash', $commentRow]);
        for ($i = 1; $i <= $otherPostTransactions; ++$i) {
            $this->insertLegacyRow('post_audit', 'insert', (string) $i, ['title' => ['new' => 'Post '.$i]]);
        }

        for ($i = 1; $i <= $otherCommentTransactions; ++$i) {
            $this->insertLegacyRow('comment_audit', 'insert', (string) $i, ['body' => ['new' => 'Comment '.$i]]);
        }

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]));

        $postUlid = $connection->fetchOne('SELECT transaction_id FROM post_audit WHERE id = ?', [$postRow]);
        $this->assertIsString($postUlid);
        $this->assertSame($postUlid, $connection->fetchOne('SELECT transaction_id FROM comment_audit WHERE id = ?', [$commentRow]));
        $this->assertSame(1 + $otherPostTransactions + $otherCommentTransactions, (int) $connection->fetchOne('SELECT COUNT(*) FROM (SELECT transaction_id FROM post_audit UNION SELECT transaction_id FROM comment_audit) t'));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideTransactionSpreadOverTablesKeepsOneUlidCases(): iterable
    {
        yield 'posts converted first' => [3, 0];

        yield 'comments converted first' => [0, 3];
    }

    /**
     * The blame of a row whose diffs cannot be converted is migrated all the same: the legacy columns are dropped.
     */
    public function testBlameIsMigratedForARowLeftUnconverted(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $unconvertible = $this->insertLegacyRow('post_audit', 'merge', '1', ['title' => ['new' => 'Merged']]);
        $converted = $this->insertLegacyRow('post_audit', 'update', '2', ['title' => ['old' => 'Old', 'new' => 'New']]);
        $connection->executeStatement('UPDATE post_audit SET blame_user = ?, blame_user_fqdn = ?, blame_user_firewall = ?, ip = ?', ['dark.vador', 'App\User', 'main', '1.2.3.4']);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::FAILURE, $commandTester->execute(['--force' => true, '--convert-all' => true]), 'The unconvertible row is reported.');
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('blame_user'));

        foreach ([$unconvertible, $converted] as $id) {
            $blame = json_decode((string) $connection->fetchOne('SELECT blame FROM post_audit WHERE id = ?', [$id]), true);
            $this->assertSame(['ip' => '1.2.3.4', 'user_firewall' => 'main', 'user_fqdn' => 'App\User', 'username' => 'dark.vador'], \is_array($blame) ? $this->sortKeysRecursively($blame) : $blame, 'Row '.$id);
        }
    }

    /**
     * Without --convert-diffs, the blame is migrated too.
     */
    public function testBlameIsMigratedWithoutTheConversionOfTheDiffs(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $id = $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'Old', 'new' => 'New']]);
        $connection->update('post_audit', ['blame_user' => 'dark.vador', 'ip' => '1.2.3.4'], ['id' => $id]);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]));

        $blame = json_decode((string) $connection->fetchOne('SELECT blame FROM post_audit WHERE id = ?', [$id]), true);
        $this->assertIsArray($blame);
        $this->assertSame('dark.vador', $blame['username']);
        $this->assertSame('1.2.3.4', $blame['ip']);
        $this->assertSame(1, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [$id]), 'The diffs are not converted.');
    }

    /**
     * A legacy row without any blame (written outside a request or a command) keeps no blame.
     */
    public function testRowWithoutLegacyBlameKeepsNoBlame(): void
    {
        $this->simulateLegacySchema('post_audit');
        $id = $this->insertLegacyRow('post_audit', 'update', '1', ['title' => ['old' => 'Old', 'new' => 'New']]);

        $commandTester = new CommandTester($this->createCommand());
        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-all' => true]), $commandTester->getDisplay(true));

        $this->assertNull($this->auditConnection()->fetchOne('SELECT blame FROM post_audit WHERE id = ?', [$id]));
    }

    public function testCompleteMigrationDropsTheLegacyBlameUserIndex(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->createLegacyBlameUserIndex('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true]);

        $this->assertStringContainsString('Step done. The migration is not complete', $commandTester->getDisplay(true));
        $table = $this->auditTable('post_audit');
        $this->assertFalse($table->hasColumn('blame_user'));
        $this->assertFalse($table->hasIndex($this->legacyBlameUserIndexName('post_audit')), 'The 1.x (blame_user, blame_id) index must not survive the migration.');

        // audit:schema:update then brings the table to the v2 indexes, and only those.
        new SchemaManager($this->provider)->updateAuditSchema();

        $expectedIndexes = \array_map(
            static fn (array $struct): string => mb_strtolower($struct['name']),
            array_filter(SchemaHelper::getAuditTableIndices('post_audit'), static fn (array $struct): bool => isset($struct['name'])),
        );
        $actualIndexes = [];
        foreach ($this->auditTable('post_audit')->getIndexes() as $index) {
            $columns = \array_map(static fn (IndexedColumn $column): string => $column->getColumnName()->toString(), $index->getIndexedColumns());
            if (['id'] !== $columns) { // primary key
                $actualIndexes[] = mb_strtolower($index->getObjectName()->toString());
            }
        }

        $this->assertEqualsCanonicalizing(array_values($expectedIndexes), $actualIndexes);
    }

    /**
     * The run that drops the last legacy column sets the default of schema_version of the v2 schema: no v1 row can be
     * written any more, and a row inserted without schema_version is a v2 row. audit:schema:update has nothing left
     * to do on that column.
     */
    public function testCompleteMigrationSetsTheV2DefaultOfSchemaVersion(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--dump-sql' => true, '--convert-all' => true]);
        $this->assertMatchesRegularExpression('/schema_version[^;]*DEFAULT 2\b/i', $commandTester->getDisplay(true), 'The dumped destructive statements must set the default.');

        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-all' => true]));
        $this->assertSame(2, $this->schemaVersionDefault('post_audit'));

        $connection = $this->auditConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // On SQLite, the SQL of audit:schema:update rebuilds the table and lists every column: it cannot show
            // whether schema_version changes. Compare the introspected table with the expected one instead.
            $expectedTable = new SchemaManager($this->provider)->createAuditTable(Post::class, new Schema())->getTable('post_audit');
            $diff = $connection->createSchemaManager()->createComparator()->compareTables($this->auditTable('post_audit'), $expectedTable);
            $changedColumns = \array_map(
                static fn (ColumnDiff $columnDiff): string => mb_strtolower($columnDiff->getOldColumn()->getObjectName()->getIdentifier()->getValue()),
                array_values($diff->getChangedColumns()),
            );
            $this->assertNotContains('schema_version', $changedColumns, 'schema_version must match the expected audit table.');
        } else {
            // The ALTER statements of audit:schema:update only name the columns they change.
            foreach (new SchemaManager($this->provider)->getUpdateAuditSchemaSql() as $sqls) {
                foreach ($sqls as $sql) {
                    $this->assertStringNotContainsStringIgnoringCase('schema_version', $sql, 'audit:schema:update must have nothing to do on schema_version.');
                }
            }
        }

        $connection->insert('post_audit', [
            'type' => 'insert',
            'object_id' => '2',
            'diffs' => '{}',
            'created_at' => '2024-01-01 00:00:00',
        ]);
        $this->assertSame(2, (int) $connection->fetchOne('SELECT schema_version FROM post_audit WHERE id = ?', [(int) $connection->lastInsertId()]));
    }

    /**
     * The audit tables of auditor 3.x have no extra_data column: 2.x cannot write into them without it.
     */
    public function testTableWithoutExtraDataColumnGetsIt(): void
    {
        $this->simulateLegacySchema('post_audit');
        $connection = $this->auditConnection();
        $connection->executeStatement('ALTER TABLE post_audit DROP COLUMN extra_data');
        $id = $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $this->assertSame(Command::SUCCESS, new CommandTester($this->createCommand())->execute(['--force' => true, '--convert-all' => true]));

        $this->assertTrue($this->auditTable('post_audit')->hasColumn('extra_data'));
        $this->assertNull($connection->fetchOne('SELECT extra_data FROM post_audit WHERE id = ?', [$id]));
    }

    /**
     * A run limited by --limit keeps the legacy columns: rows written by 1.x meanwhile are v1 rows, the default stays 1.
     */
    public function testLimitedMigrationKeepsTheLegacyDefaultOfSchemaVersion(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);
        $this->insertLegacyRow('post_audit', 'insert', '2', ['title' => ['new' => 'Second']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-all' => true, '--limit' => '1']);

        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertSame(1, $this->schemaVersionDefault('post_audit'));
    }

    /**
     * A table that keeps transaction_hash keeps the default 1, until the run that drops it.
     */
    public function testSchemaVersionDefaultIsSetByTheRunThatDropsTransactionHash(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-diffs' => true]);
        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertSame(1, $this->schemaVersionDefault('post_audit'));

        $commandTester->execute(['--force' => true, '--convert-transaction-hash' => true]);
        $this->assertFalse($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertSame(2, $this->schemaVersionDefault('post_audit'));
    }

    public function testDroppingTransactionHashWithoutConversionSetsTheV2DefaultOfSchemaVersion(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->insertLegacyRow('post_audit', 'insert', '1', ['title' => ['new' => 'First']]);

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--drop-transaction-hash' => true]);

        $this->assertFalse($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertSame(2, $this->schemaVersionDefault('post_audit'));
    }

    /**
     * PHP ignores the attributes whose class is gone: these entities are not audited any more, and the command would
     * leave their tables out while reporting a complete migration.
     */
    public function testObsoleteAttributesRefuseTheMigration(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->registerObsoleteAttributeEntities();

        $commandTester = new CommandTester($this->createCommand());

        $this->assertSame(Command::FAILURE, $commandTester->execute(['--force' => true, '--convert-all' => true]));
        $this->assertStringContainsString(FormerAnnotationEntity::class, $commandTester->getDisplay());
        $this->assertStringContainsString('Nothing was migrated', $commandTester->getDisplay());
        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'));
    }

    public function testLegacyTablesOfUnauditedEntitiesAreReported(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->simulateLegacySchema('comment_audit');
        $configuration = $this->provider->getConfiguration();
        $configuration->setEntities(array_diff_key($configuration->getEntities(), [Post::class => true]));

        $commandTester = new CommandTester($this->createCommand());

        $this->assertSame(Command::SUCCESS, $commandTester->execute(['--force' => true, '--convert-all' => true]));
        $display = $commandTester->getDisplay();
        $this->assertStringContainsString('1 table(s) hold legacy audit entries', $display);
        $this->assertMatchesRegularExpression('/\* "?(\w+\.)?"?post_audit"?\s/', $display);
        $this->assertTrue($this->auditTable('post_audit')->hasColumn('transaction_hash'));
        $this->assertFalse($this->auditTable('comment_audit')->hasColumn('transaction_hash'));

        $commandTester->execute(['--force' => true, '--convert-all' => true]);
        $this->assertStringContainsString('only the 1 table(s) above are left', $commandTester->getDisplay());
        $this->assertStringNotContainsString('All audit tables are already at schema version 2', $commandTester->getDisplay());
    }

    /**
     * A table that lost transaction_hash to a Doctrine migration still holds the legacy blame columns.
     */
    public function testPartlyMigratedTableOfAnUnauditedEntityIsReported(): void
    {
        $this->simulateLegacySchema('post_audit');
        $this->auditConnection()->executeStatement('ALTER TABLE post_audit DROP COLUMN transaction_hash');
        $configuration = $this->provider->getConfiguration();
        $configuration->setEntities(array_diff_key($configuration->getEntities(), [Post::class => true]));

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute([]);

        $this->assertStringContainsString('1 table(s) hold legacy audit entries', $commandTester->getDisplay());
    }

    /**
     * Two storages may have their own connection to the same database: the tables migrated through one of them are not
     * reported as left out by the other.
     */
    public function testTableKnownThroughAnotherConnectionIsNotReported(): void
    {
        $path = $this->temporaryDatabase();

        try {
            $commandTester = $this->executeWithASecondStorage($path, $path);

            $this->assertStringContainsString('Found 1 audit table(s) to migrate', $commandTester->getDisplay());
            $this->assertStringNotContainsString('hold legacy audit entries', $commandTester->getDisplay());
        } finally {
            unlink($path);
        }
    }

    /**
     * The search for the forgotten tables reads databases the migration does not need: a column type that DBAL does not
     * know must not stop it.
     */
    public function testStorageThatCannotBeReadDoesNotStopTheMigration(): void
    {
        $path = $this->temporaryDatabase();
        $otherPath = $this->temporaryDatabase();

        try {
            $commandTester = $this->executeWithASecondStorage($path, $otherPath, 'CREATE TABLE place (position geometry)');

            $this->assertStringContainsString('The tables of the storage "second" could not be searched', $commandTester->getDisplay());
            $this->assertStringContainsString('Found 1 audit table(s) to migrate', $commandTester->getDisplay());
        } finally {
            unlink($path);
            unlink($otherPath);
        }
    }

    public function testNoTableIsReportedWhenEveryLegacyTableIsMigrated(): void
    {
        $this->simulateLegacySchema('post_audit');

        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-all' => true]);

        $this->assertStringNotContainsString('hold legacy audit entries', $commandTester->getDisplay());
    }

    /**
     * Manipulates the first audit table to look like a v1 schema:
     * drops schema_version, adds transaction_hash (VARCHAR 40).
     */
    protected function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
            DummyEntity::class => ['enabled' => true],
            Vehicle::class => ['enabled' => true],
            Car::class => ['enabled' => true],
            Bike::class => ['enabled' => true],
        ]);
    }

    /**
     * Creates the (blame_user, blame_id) index added to v1 audit tables by provider 1.x.
     */
    private function createLegacyBlameUserIndex(string $tableName): void
    {
        $this->auditConnection()->executeStatement(\sprintf(
            'CREATE INDEX %s ON %s (blame_user, blame_id)',
            $this->legacyBlameUserIndexName($tableName),
            $tableName,
        ));
    }

    private function legacyBlameUserIndexName(string $tableName): string
    {
        return 'blame_user_blame_id_'.md5($tableName).'_idx';
    }

    /**
     * @param ?string $tableName Audit table to downgrade (null = the first audit table found)
     */
    private function simulateLegacySchema(?string $tableName = null): void
    {
        $connection = $this->auditConnection();
        $schemaManager = $connection->createSchemaManager();
        $schema = $schemaManager->introspectSchema();

        foreach ($schema->getTables() as $table) {
            $name = $table->getObjectName()->getUnqualifiedName()->getValue();
            if (!str_ends_with((string) $name, '_audit')) {
                continue;
            }

            if (null !== $tableName && $tableName !== (string) $name) {
                continue;
            }

            if ($table->hasColumn('schema_version') && !$table->hasColumn('transaction_hash')) {
                // Drop all indexes first (required by SQLite before dropping indexed columns)
                $platform = $connection->getDatabasePlatform();
                foreach (SchemaHelper::getAuditTableIndices((string) $name) as $struct) {
                    if (!isset($struct['name']) || !$table->hasIndex($struct['name'])) {
                        continue; // primary key
                    }

                    // MySQL/MariaDB require ON <table>; no IF EXISTS support for DROP INDEX
                    if ($platform instanceof MySQLPlatform || $platform instanceof MariaDBPlatform) {
                        $connection->executeStatement(\sprintf('DROP INDEX %s ON %s', $struct['name'], $name));
                    } else {
                        $connection->executeStatement(\sprintf('DROP INDEX IF EXISTS %s', $struct['name']));
                    }
                }

                // Simulate a v1 schema: drop v2 columns, add v1 columns
                $connection->executeStatement(\sprintf('ALTER TABLE %s DROP COLUMN schema_version', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s DROP COLUMN transaction_id', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s DROP COLUMN blame', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN transaction_hash VARCHAR(40)', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN blame_user VARCHAR(255)', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN blame_user_fqdn VARCHAR(255)', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN blame_user_firewall VARCHAR(255)', $name));
                $connection->executeStatement(\sprintf('ALTER TABLE %s ADD COLUMN ip VARCHAR(255)', $name));

                return; // Only do this for the first audit table
            }
        }
    }

    /**
     * Inserts a row in the v1 format into a table downgraded by simulateLegacySchema().
     *
     * @param array<string, mixed> $diffs         legacy diffs payload
     * @param ?string              $discriminator class of the audited entity (single table inheritance only)
     */
    private function insertLegacyRow(string $tableName, string $type, string $objectId, array $diffs, ?string $discriminator = null): int
    {
        $connection = $this->auditConnection();
        $connection->insert($tableName, [
            'type' => $type,
            'object_id' => $objectId,
            'discriminator' => $discriminator,
            'diffs' => json_encode($diffs, JSON_THROW_ON_ERROR),
            'transaction_hash' => sha1($tableName.$type.$objectId),
            'created_at' => '2024-01-01 00:00:00',
        ]);

        return (int) $connection->lastInsertId();
    }

    private function executeConvertDiffs(): void
    {
        $commandTester = new CommandTester($this->createCommand());
        $commandTester->execute(['--force' => true, '--convert-diffs' => true]);

        $this->assertStringContainsString('Step done. The migration is not complete', $commandTester->getDisplay(true));
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchConvertedDiffs(string $tableName, int $id): array
    {
        $row = $this->auditConnection()->fetchAssociative(
            \sprintf('SELECT schema_version, diffs FROM %s WHERE id = ?', $tableName),
            [$id],
        );

        $this->assertIsArray($row);
        $this->assertSame(2, (int) $row['schema_version']);

        $diffs = json_decode((string) $row['diffs'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($diffs);

        /** @var array<string, mixed> $diffs */
        return $diffs;
    }

    /**
     * Compares converted diffs regardless of key order: JSON columns on MySQL and PostgreSQL (jsonb)
     * do not preserve the order of object keys.
     *
     * @param array<array-key, mixed> $expected
     * @param array<array-key, mixed> $actual
     */
    private function assertSameDiffs(array $expected, array $actual): void
    {
        $this->assertSame($this->sortKeysRecursively($expected), $this->sortKeysRecursively($actual));
    }

    /**
     * @param array<array-key, mixed> $array
     *
     * @return array<array-key, mixed>
     */
    private function sortKeysRecursively(array $array): array
    {
        ksort($array);

        return \array_map(fn (mixed $value): mixed => \is_array($value) ? $this->sortKeysRecursively($value) : $value, $array);
    }

    /**
     * Creates the transaction_hash index of a v1 audit table, which simulateLegacySchema() leaves out.
     */
    private function createLegacyTransactionHashIndex(string $tableName): void
    {
        $this->auditConnection()->executeStatement(\sprintf(
            'CREATE INDEX %s ON %s (transaction_hash)',
            $this->legacyTransactionHashIndexName($tableName),
            $tableName,
        ));
    }

    private function hasLegacyTransactionHashIndex(string $tableName): bool
    {
        return $this->auditTable($tableName)->hasIndex($this->legacyTransactionHashIndexName($tableName));
    }

    private function legacyTransactionHashIndexName(string $tableName): string
    {
        return 'transaction_hash_'.md5($tableName).'_idx';
    }

    private function auditTable(string $tableName): Table
    {
        return $this->auditConnection()->createSchemaManager()->introspectSchema()->getTable($tableName);
    }

    private function registerObsoleteAttributeEntities(): void
    {
        $entityManager = $this->createEntityManager([__DIR__.'/../../Fixtures/ObsoleteAttributes'], 'obsolete', ['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->provider->registerAuditingService(new AuditingService('obsolete', $entityManager));
    }

    private function temporaryDatabase(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'auditor');
        $this->assertIsString($path);

        return $path;
    }

    /**
     * Runs the command (without --force) on a provider that stores the audits of Author, in the v1 format, in a first
     * database, and has a second storage.
     */
    private function executeWithASecondStorage(string $path, string $secondPath, ?string $secondStorageSql = null): CommandTester
    {
        $ormConfiguration = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager()->getConfiguration();
        $first = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]), $ormConfiguration);
        $second = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $secondPath]), $ormConfiguration);

        $first->getConnection()->executeStatement('CREATE TABLE author_audit (id INTEGER PRIMARY KEY, type VARCHAR(10), object_id VARCHAR(255), discriminator VARCHAR(255), transaction_hash VARCHAR(40), diffs CLOB, blame_id VARCHAR(255), created_at DATETIME)');
        if (null !== $secondStorageSql) {
            $second->getConnection()->executeStatement($secondStorageSql);
        }

        $provider = $this->createUnregisteredDoctrineProvider();
        $provider->registerStorageService(new StorageService('first', $first));
        $provider->registerStorageService(new StorageService('second', $second));
        $provider->registerAuditingService(new AuditingService('first', $first));
        $provider->setStorageMapper(static fn (string $entity, array $storageServices): StorageServiceInterface => $storageServices['first']);
        $auditor = $this->createAuditor();
        $auditor->registerProvider($provider);
        $provider->getConfiguration()->setEntities([Author::class => ['enabled' => true]]);

        $command = new MigrateSchemaCommand();
        $command->setAuditor($auditor);

        $commandTester = new CommandTester($command);
        $commandTester->execute([]);

        return $commandTester;
    }

    private function schemaVersionDefault(string $tableName): int
    {
        $default = $this->auditTable($tableName)->getColumn('schema_version')->getDefault();
        $this->assertIsNumeric($default, 'schema_version must have a numeric default.');

        return (int) $default;
    }

    private function auditConnection(): Connection
    {
        $storageService = array_values($this->provider->getStorageServices())[0];

        return $storageService->getEntityManager()->getConnection();
    }

    private function createCommand(): MigrateSchemaCommand
    {
        $command = new MigrateSchemaCommand();
        $command->setAuditor($this->provider->getAuditor());

        return $command;
    }
}
