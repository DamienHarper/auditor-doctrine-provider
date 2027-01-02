<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Integrity;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\CaseStorage\Author as CaseAuthor;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\HomonymStorage\Author as HomonymAuthor;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Integrity\SecondStorage\Writer;
use DH\Auditor\Tests\Provider\Doctrine\Traits\DoctrineProviderTrait;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

/**
 * Chained audit tables stored by two storages, each on the connection of the entity manager it audits.
 *
 * @internal
 */
#[Small]
final class MultipleStoragesTest extends TestCase
{
    use DoctrineProviderTrait;

    private DoctrineProvider $provider;

    private EntityManagerInterface $first;

    private EntityManagerInterface $second;

    public function testEachStorageKeepsTheChainsAndCheckpointsOfItsTables(): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/SecondStorage', Writer::class);
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->first->persist(new Author()->setFullname('John Doe')->setEmail('john@example.com'));
        $this->first->flush();
        $this->second->persist(new Writer()->setName('Jane Doe'));
        $this->second->flush();

        $manager = new IntegrityManager($this->provider);
        $tables = $manager->getChainedTables();
        $this->assertSame(['author_audit', 'writer_audit'], array_keys($tables));
        $this->assertSame($this->first->getConnection(), $tables['author_audit'][0]);
        $this->assertSame($this->second->getConnection(), $tables['writer_audit'][0]);

        $this->assertInstanceOf(Checkpoint::class, $manager->seal('author_audit'));
        $this->assertInstanceOf(Checkpoint::class, $manager->seal('writer_audit'));
        $this->assertTrue($manager->verify('author_audit')->isValid());
        $this->assertTrue($manager->verify('writer_audit')->isValid());

        $configuration = $this->configuration();
        foreach ([['author_audit', $this->first], ['writer_audit', $this->second]] as [$table, $entityManager]) {
            $connection = $entityManager->getConnection();
            $this->assertSame([$table], $connection->fetchFirstColumn('SELECT audit_table FROM '.$configuration->getChainTableName()));
            $this->assertSame([$table], $connection->fetchFirstColumn('SELECT audit_table FROM '.$configuration->getCheckpointTableName()));
        }

        $this->second->getConnection()->executeStatement("UPDATE writer_audit SET diffs = '{}'");
        $report = $manager->verify('writer_audit');
        $this->assertSame([ViolationKind::ModifiedEntry], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $report->getViolations()));
        $this->assertTrue($manager->verify('author_audit')->isValid());
    }

    /**
     * An entry dispatched by hand while another connection commits (here by a listener of its audit events) is linked
     * in a transaction of its own connection, as at any other time, never in the insert buffer of the other commit:
     * it is kept when that commit fails.
     */
    #[TestWith([0, false])]
    #[TestWith(['auto', false])]
    #[TestWith([0, true])]
    #[TestWith(['auto', true])]
    public function testAnEntryDispatchedByHandWhileAnotherConnectionCommitsIsLinkedApart(int|string $batchSize, bool $flushFails): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/SecondStorage', Writer::class, options: ['batch_size' => $batchSize]);
        new SchemaManager($this->provider)->updateAuditSchema();
        $dispatcher = $this->provider->getAuditor()->getEventDispatcher();
        $dispatched = false;
        $authors = 0;
        // dispatched with the second entry of the commit: the first one is in its buffer, the next ones too
        $dispatcher->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use ($dispatcher, &$dispatched, &$authors, $flushFails): void {
            if (Author::class !== $event->getPayload()['entity'] || 2 !== ++$authors) {
                return;
            }

            $dispatched = true;
            $dispatcher->dispatch(new LifecycleEvent([
                'entity' => Writer::class,
                'table' => 'writer_audit',
                'schema_version' => 2,
                'type' => 'update',
                'object_id' => '1',
                'discriminator' => null,
                'transaction_id' => (string) new Ulid(),
                'diffs' => '{"source":{"id":"1"},"changes":{"name":{"old":null,"new":"Jane Doe"}}}',
                'extra_data' => null,
                'blame_id' => null,
                'blame' => null,
                'created_at' => '2026-12-19 21:00:00',
            ]));
            if ($flushFails) {
                throw new \RuntimeException('Refused.');
            }
        });

        try {
            foreach (['John', 'Jane', 'Jim'] as $name) {
                $this->first->persist(new Author()->setFullname($name.' Doe')->setEmail(mb_strtolower($name).'@example.com'));
            }

            $this->first->flush();
            $this->assertFalse($flushFails);
        } catch (\RuntimeException $runtimeException) {
            $this->assertTrue($flushFails);
            $this->assertSame('Refused.', $runtimeException->getMessage());
        }

        $this->assertTrue($dispatched);
        $manager = new IntegrityManager($this->provider);
        foreach (['author_audit' => $flushFails ? 0 : 3, 'writer_audit' => 1] as $table => $entries) {
            $report = $manager->verify($table);
            $this->assertTrue($report->isValid(), $table);
            $this->assertSame($entries, $report->entries, $table);
        }
    }

    /**
     * @param class-string $entity
     */
    #[DataProvider('provideChainedTablesOfTheSameNameInTwoStoragesAreRefusedCases')]
    public function testChainedTablesOfTheSameNameInTwoStoragesAreRefused(string $path, string $entity, string $table): void
    {
        $this->build($path, $entity);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" and "%s" have a chained audit table of the same name, "%s", in two storages', Author::class, $entity, $table));

        new IntegrityManager($this->provider)->assertDistinctTableNames();
    }

    /**
     * @return iterable<string, array{string, class-string, string}>
     */
    public static function provideChainedTablesOfTheSameNameInTwoStoragesAreRefusedCases(): iterable
    {
        yield 'same name' => [__DIR__.'/../../Fixtures/Integrity/HomonymStorage', HomonymAuthor::class, 'author_audit'];

        // the checkpoints and their anchored copy compare the names without case
        yield 'same name but the case' => [__DIR__.'/../../Fixtures/Integrity/CaseStorage', CaseAuthor::class, 'Author_audit'];
    }

    public function testATableOfTheSameNameButTheCaseIsRefusedByTheMethodsThatReadIt(): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/CaseStorage', CaseAuthor::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('in two storages');

        new IntegrityManager($this->provider)->verify('Author_audit');
    }

    public function testTheStatusOfATableOfTheSameNameNamesNoOtherEntity(): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/HomonymStorage', HomonymAuthor::class);

        try {
            new Reader($this->provider)->getIntegrityStatus(Author::class);
            $this->fail('The table of the same name should have been refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            // the entity of the other storage may be one the user cannot view
            $this->assertSame(\sprintf('The integrity status of "%s" cannot be read.', Author::class), $invalidArgumentException->getMessage());
            $this->assertStringContainsString(HomonymAuthor::class, (string) $invalidArgumentException->getPrevious()?->getMessage());
        }
    }

    public function testOnlyTheTableOfTheSameNameIsRefused(): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/HomonymStorage', HomonymAuthor::class, [Post::class]);
        $manager = new IntegrityManager($this->provider);

        // listed, so that the commands report it with the others
        $tables = $manager->getChainedTables();
        $this->assertSame(['author_audit', 'post_audit'], array_keys($tables));
        $this->assertSame([Author::class, HomonymAuthor::class], $tables['author_audit'][1]);
        $manager->assertDistinctTableNames('post_audit');

        try {
            $manager->verify('author_audit');
            $this->fail('The table of the same name should have been refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('in two storages', $exception->getMessage());
        }

        // without its audit tables (the schema update is refused), but not refused
        $this->expectException(DBALException::class);
        $manager->verify('post_audit');
    }

    public function testTheSchemaToolRefusesChainedTablesOfTheSameNameInTwoStorages(): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/HomonymStorage', HomonymAuthor::class);
        $schemaManager = new SchemaManager($this->provider);

        foreach ([
            static fn (): Schema => $schemaManager->createAuditTable(HomonymAuthor::class, new Schema()),
            static function () use ($schemaManager): void {
                $schemaManager->addAuditTableToSchema(HomonymAuthor::class, new Schema());
            },
        ] as $build) {
            try {
                $build();
                $this->fail('The audit table should have been refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('in two storages', $exception->getMessage());
            }
        }
    }

    public function testTheSchemaUpdateRefusesChainedTablesOfTheSameNameInTwoStorages(): void
    {
        $this->build(__DIR__.'/../../Fixtures/Integrity/HomonymStorage', HomonymAuthor::class);

        try {
            new SchemaManager($this->provider)->updateAuditSchema();
            $this->fail('The schema update should have been refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('in two storages', $exception->getMessage());
        }

        $this->assertFalse($this->first->getConnection()->createSchemaManager()->tablesExist(['author_audit']));
        $this->assertFalse($this->second->getConnection()->createSchemaManager()->tablesExist(['author_audit']));
    }

    /**
     * Two entity managers, each audited and stored on its own database: the Blog entities on the first, $entity on
     * the second.
     *
     * @param list<class-string>   $others  more entities of the first entity manager
     * @param array<string, mixed> $options more options of the provider
     */
    private function build(string $path, string $entity, array $others = [], array $options = []): void
    {
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration([
            'integrity' => true,
            'integrity_signing_key' => KeyPair::generate()->secretKey,
            ...$options,
        ]));

        $attributes = __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute';
        $id = uniqid('', true);
        $this->first = $this->createEntityManager([$attributes, __DIR__.'/../../Fixtures/Entity/Standard/Blog'], 'integrity_first_'.$id, ['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->second = $this->createEntityManager([$attributes, $path], 'integrity_second_'.$id, ['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (['first' => $this->first, 'second' => $this->second] as $name => $entityManager) {
            $this->provider->registerStorageService(new StorageService($name, $entityManager));
            $this->provider->registerAuditingService(new AuditingService($name, $entityManager));
            new SchemaTool($entityManager)->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
        }

        $auditor->registerProvider($this->provider);
        $this->configuration()->setStorageMapper(
            static fn (string $class, array $services): StorageService => $services[$entity === $class ? 'second' : 'first']
        );
        $this->configuration()->setEntities(array_fill_keys([Author::class, $entity, ...$others], ['enabled' => true]));
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }
}
