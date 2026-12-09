<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Schema;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Attribute\AuditableButUnauditedEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Attribute\AuditedEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\DefaultSchemaSetupTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * With the "skip_disabled_entities" option, entities disabled by their configuration get no audit table, whichever
 * tool builds the schema (audit:schema:update or the ORM schema tool through CreateSchemaListener).
 *
 * @internal
 */
#[Small]
final class SkipDisabledEntitiesTest extends TestCase
{
    use DefaultSchemaSetupTrait;

    public function testOptionIsDisabledByDefault(): void
    {
        $this->assertFalse($this->createProviderConfiguration()->isSkipDisabledEntitiesEnabled());
    }

    public function testDisabledEntitiesHaveNoAuditTable(): void
    {
        $this->assertTrue($this->provider->isAuditable(Post::class), 'Disabled entities stay auditable.');
        $this->assertFalse($this->provider->hasAuditTable(Post::class));
        $this->assertTrue($this->provider->hasAuditTable(Author::class));
        $this->assertTrue($this->provider->hasAuditTable(Comment::class), 'Entities without "enabled" key are enabled.');

        // tables built by the ORM schema tool (CreateSchemaListener) and by audit:schema:update during setUp()
        $schemaManager = $this->getStorageConnection()->createSchemaManager();
        $this->assertTrue($schemaManager->tablesExist(['author_audit']));
        $this->assertTrue($schemaManager->tablesExist(['comment_audit']));
        $this->assertFalse($schemaManager->tablesExist(['post_audit']), 'Disabled entities get no audit table.');
    }

    public function testUpdateAuditSchemaSkipsDisabledEntities(): void
    {
        $updater = new SchemaManager($this->provider);

        $this->assertSame([], array_merge(...array_values($updater->getUpdateAuditSchemaSql())), 'Nothing to create for disabled entities.');

        $tableNames = $updater->getAuditableTableNames($this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager());
        $this->assertArrayHasKey(Author::class, $tableNames);
        $this->assertArrayHasKey(Comment::class, $tableNames);
        $this->assertArrayNotHasKey(Post::class, $tableNames);
    }

    public function testDisabledEntitiesGetAnAuditTableWithoutTheOption(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration());
        $this->configureEntities();

        $this->assertTrue($this->provider->hasAuditTable(Post::class));

        $sqls = implode("\n", array_merge(...array_values(new SchemaManager($this->provider)->getUpdateAuditSchemaSql())));
        $this->assertStringContainsString('post_audit', $sqls, 'Disabled entities get an audit table by default.');
    }

    public function testAuditingCannotBeEnabledForSkippedEntities(): void
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        $this->expectException(\LogicException::class);
        $configuration->enableAuditFor(Post::class);
    }

    public function testRuntimeChangesDoNotAffectAuditTables(): void
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        $configuration->disableAuditFor(Author::class);

        $this->assertFalse($this->provider->isAudited(Author::class));
        $this->assertTrue($this->provider->hasAuditTable(Author::class), 'An entity disabled at runtime keeps its audit table.');

        $configuration->enableAuditFor(Author::class);
        $this->assertTrue($this->provider->isAudited(Author::class), 'It can be enabled again.');
    }

    public function testAnEntityDisabledBeforeTheProviderIsSetKeepsItsAuditTable(): void
    {
        $configuration = $this->createProviderConfiguration([
            'skip_disabled_entities' => true,
            'entities' => [Author::class => [], Post::class => ['enabled' => false]],
        ]);

        // nothing has read the configuration yet: the configured state must still be the one that decides
        $configuration->disableAuditFor(Author::class);
        $configuration->disableAuditFor(Author::class); // twice: the state before the first change is kept
        $configuration->disableAuditFor(Post::class);
        $this->assertFalse($configuration->getEntities()[Author::class]['enabled'] ?? null, 'The change shows before the provider is built.');

        $provider = $this->createDoctrineProvider($configuration);

        $this->assertFalse($provider->isAudited(Author::class));
        $this->assertTrue($provider->hasAuditTable(Author::class), 'An entity disabled at runtime keeps its audit table.');
        $this->assertFalse($provider->hasAuditTable(Post::class), 'An entity disabled by its configuration has none.');

        $configuration->enableAuditFor(Author::class);
        $this->assertTrue($provider->isAudited(Author::class));
    }

    public function testAnEntityDisabledByItsAttributeStaysWithoutAuditTable(): void
    {
        // the bundle sets "enabled: true" on every entity: #[Auditable(enabled: false)] still disables it
        $configuration = $this->createProviderConfiguration(['skip_disabled_entities' => true, 'entities' => [AuditableButUnauditedEntity::class => ['enabled' => true]]]);
        $configuration->disableAuditFor(AuditableButUnauditedEntity::class);

        $provider = $this->createAttributeProvider($configuration);

        $this->assertFalse($provider->isAudited(AuditableButUnauditedEntity::class));
        $this->assertFalse($provider->hasAuditTable(AuditableButUnauditedEntity::class), 'The attributes are part of the configuration.');
    }

    public function testAnEntityDisabledByItsAttributeCannotBeEnabledBeforeTheProviderIsBuilt(): void
    {
        $configuration = $this->createProviderConfiguration(['skip_disabled_entities' => true]);
        $configuration->enableAuditFor(AuditableButUnauditedEntity::class);
        $configuration->disableAuditFor(AuditedEntity::class);

        $provider = $this->createAttributeProvider($configuration);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level.': '.strtr((string) $message, ['{entity}' => (string) ($context['entity'] ?? '')]);
            }
        };
        $provider->setLogger($logger);

        // known only once the attributes are loaded: the change is left out, with a warning
        $this->assertFalse($provider->isAudited(AuditableButUnauditedEntity::class));
        $this->assertFalse($provider->hasAuditTable(AuditableButUnauditedEntity::class));
        $this->assertCount(1, $logger->messages);
        $this->assertStringContainsString('warning: Auditing cannot be enabled for "'.AuditableButUnauditedEntity::class.'"', $logger->messages[0]);
        $this->assertFalse($provider->isAudited(AuditedEntity::class), 'The other changes are applied.');
    }

    public function testTheChangesWaitForTheAuditingServices(): void
    {
        $configuration = $this->createProviderConfiguration(['skip_disabled_entities' => true]);
        $configuration->disableAuditFor(AuditedEntity::class);

        $provider = new DoctrineProvider($configuration);
        $this->createAuditor()->registerProvider($provider);

        // no auditing service yet: no attributes, nothing to apply the change to
        $this->assertFalse($provider->isAuditable(AuditedEntity::class));
        $this->assertFalse($configuration->isAuditTableSkipped(AuditedEntity::class));

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/Entity/Attribute',
        ], 'default');
        $provider->registerStorageService(new StorageService('default', $entityManager));
        $provider->registerAuditingService(new AuditingService('default', $entityManager));

        $this->assertTrue($provider->isAuditable(AuditedEntity::class));
        $this->assertFalse($provider->isAudited(AuditedEntity::class), 'The change is applied once the attributes are loaded.');
        $this->assertTrue($provider->hasAuditTable(AuditedEntity::class));
    }

    public function testAnEntityDeclaredByItsAttributeOnlyCanBeDisabledBeforeTheProviderIsBuilt(): void
    {
        $configuration = $this->createProviderConfiguration(['skip_disabled_entities' => true]);
        $configuration->disableAuditFor(AuditedEntity::class);

        $provider = $this->createAttributeProvider($configuration);

        $this->assertFalse($provider->isAudited(AuditedEntity::class), 'The change waits for the attributes.');
        $this->assertTrue($provider->hasAuditTable(AuditedEntity::class));
    }

    public function testNewEntitiesStartFromTheirOwnConfiguration(): void
    {
        $configuration = $this->createProviderConfiguration(['skip_disabled_entities' => true, 'entities' => [Author::class => []]]);
        $configuration->disableAuditFor(Author::class);
        $configuration->disableAuditFor(Post::class);

        // entities set again: their configuration decides, not the runtime changes made to the former ones
        $configuration->setEntities([Author::class => ['enabled' => false], Post::class => []]);

        $provider = $this->createDoctrineProvider($configuration);

        $this->assertFalse($provider->hasAuditTable(Author::class));
        $this->assertTrue($provider->hasAuditTable(Post::class));
        $this->assertTrue($provider->isAudited(Post::class), 'The changes made before are forgotten.');
    }

    public function testReaderRefusesSkippedEntities(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Reader($this->provider)->createQuery(Post::class);
    }

    public function testReaderIgnoresSkippedEntitiesWhenReadingATransaction(): void
    {
        $this->assertSame([], new Reader($this->provider)->getAuditsByTransactionId('01JNOTATRANSACTIONID00000'));
    }

    public function testReaderDoesNotListSkippedEntitiesAsReadable(): void
    {
        $reader = new Reader($this->provider);

        $this->assertSame([Author::class, Comment::class], $reader->getReadableEntities());
        $this->assertTrue($reader->find(new EntryCriteria())->isEmpty(), 'Reading every entity skips the entities without audit table.');
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['skip_disabled_entities' => true]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => false],
            Comment::class => [],
        ]);
    }

    private function getStorageConnection(): Connection
    {
        return $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
    }

    private function createAttributeProvider(Configuration $configuration): DoctrineProvider
    {
        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/Entity/Attribute',
        ], 'default');

        $auditor = $this->createAuditor();
        $provider = new DoctrineProvider($configuration);
        $provider->registerStorageService(new StorageService('default', $entityManager));
        $provider->registerAuditingService(new AuditingService('default', $entityManager));

        $auditor->registerProvider($provider);

        return $provider;
    }
}
