<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Diagnostic;

use DH\Auditor\Auditor;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Doctrine\Auditing\Event\DoctrineSubscriber;
use DH\Auditor\Provider\Doctrine\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Doctrine\Diagnostic\Doctor;
use DH\Auditor\Provider\Doctrine\Diagnostic\Finding;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic\AuditableWithoutEntityAttribute;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic\MappedSuperclass\Document;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic\MappedSuperclass\Quote;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Attribute\AuditedEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerAnnotationEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerIgnoreEntity;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\Mapping\Driver\StaticPHPDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Small]
final class DoctorTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testNothingIsFoundOnAWorkingSetup(): void
    {
        $this->assertSame([], $this->problems($this->provider->getAuditor()));
        $this->assertSame(['Auditor', 'Auditing and storage services', 'Entity manager "default"', 'Audited entities (4)', 'Auditing attributes', 'Audited fields', 'Audit tables'], $this->labels($this->provider->getAuditor()));
    }

    public function testDisabledAuditor(): void
    {
        $this->provider->getAuditor()->getConfiguration()->disable();

        $this->assertSame(['Error: Auditing is disabled: nothing is audited.'], $this->problems($this->provider->getAuditor()));
    }

    public function testProviderWithAuditingAndStorageDisabled(): void
    {
        $auditor = $this->provider->getAuditor();
        $auditor->registerProvider($this->otherProvider());
        $auditor->disableAuditing($this->provider);
        $auditor->disableStorage($this->provider);

        $this->assertSame([
            'Error: Auditing is disabled for the Doctrine provider: nothing is audited.',
            'Warning: Storage is disabled for the Doctrine provider: the audit tables get no entry.',
        ], $this->problems($auditor));
    }

    public function testMissingProvider(): void
    {
        $this->assertSame(['Error: The Doctrine provider is not registered: no entity is audited.'], $this->problems($this->createAuditor()));
    }

    public function testMissingAuditEventSubscriber(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(LifecycleEvent::class, static fn (LifecycleEvent $event): null => null);
        $auditor = new Auditor($this->createAuditorConfiguration(), $dispatcher, false);
        $auditor->registerProvider($this->provider);

        $this->assertSame(['Error: No AuditEventSubscriber listens to LifecycleEvent on the event dispatcher of the auditor: the entries are dispatched and never stored.'], $this->problems($auditor));
    }

    public function testMissingServices(): void
    {
        $auditor = $this->createAuditor();
        $auditor->registerProvider($this->createUnregisteredDoctrineProvider());

        $this->assertSame([
            'Error: No auditing service is registered: no entity manager is audited.',
            'Error: No storage service is registered: the entries cannot be stored.',
        ], $this->problems($auditor));
    }

    public function testMissingStorageMapper(): void
    {
        $this->provider->registerStorageService(new StorageService('other', $this->entityManager()));

        $problems = $this->problems($this->provider->getAuditor());

        $this->assertContains('Error: Several storage services are registered without a storage mapper: the entries cannot be stored.', $problems);
        $this->assertContains('Error: The audit tables cannot be checked: You must provide a mapper callback to map audits to storage.', $problems);
    }

    public function testMissingMiddleware(): void
    {
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new DbalConfiguration()),
            $this->entityManager()->getConfiguration(),
        );

        $this->assertContains(
            'Error: The DBAL connection has no AuditorMiddleware: its changes are detected and never written.',
            $this->problems($this->auditorOf($entityManager)),
        );
    }

    public function testMissingListeners(): void
    {
        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration(['entities' => [Tag::class => null]]));
        $provider->disableListenerAttachment();

        $this->assertSame([
            'Error: The auditor does not listen to the "onFlush" event of the entity manager: its changes are not detected.',
            'Error: The auditor does not listen to the "postFlush" event of the entity manager: its changes are not detected.',
        ], $this->problems($this->auditorOf($this->otherEntityManager(), $provider)));
    }

    /**
     * Listeners declared by hand as before 2.4.
     */
    public function testMissingPreFlushListener(): void
    {
        $eventManager = $this->entityManager()->getEventManager();
        $eventManager->removeEventListener([Events::preFlush], $this->provider->getDoctrineSubscriber());

        $this->assertSame(
            ['Warning: The auditor does not listen to the "preFlush" event of the entity manager: a flush that fails before its transaction begins leaves its audit entries to the next commit.'],
            $this->problems($this->provider->getAuditor()),
        );
    }

    /**
     * The event manager of doctrine-bridge does not know an event without listener.
     */
    public function testEventManagerWithoutListener(): void
    {
        $eventManager = new class extends EventManager {
            #[\Override]
            public function getListeners(string $event): array
            {
                return $this->hasListeners($event) ? parent::getListeners($event) : throw new \TypeError('Unsupported operand types: array + null');
            }
        };
        $entityManager = new EntityManager($this->entityManager()->getConnection(), $this->entityManager()->getConfiguration(), $eventManager);
        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration(['entities' => [Tag::class => null]]));
        $provider->disableListenerAttachment();

        $this->assertContains(
            'Error: The auditor does not listen to the "onFlush" event of the entity manager: its changes are not detected.',
            $this->problems($this->auditorOf($entityManager, $provider)),
        );
    }

    public function testSubscriberDeclaredTwice(): void
    {
        $this->entityManager()->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], new DoctrineSubscriber($this->provider));

        $this->assertSame(
            ['Warning: Another DoctrineSubscriber listens to the entity manager: changes may be audited twice, or by another configuration.'],
            $this->problems($this->provider->getAuditor()),
        );
    }

    public function testClassThatDoesNotExist(): void
    {
        $this->provider->getConfiguration()->setEntities(['App\Entity\Typo' => null]);
        $doctor = new Doctor($this->provider->getAuditor());

        $problems = $this->problems($this->provider->getAuditor(), $doctor);

        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('Error: The audited entities cannot be loaded: ', $problems[0]);
        $this->assertStringContainsString('App\Entity\Typo', $problems[0]);
        $this->assertFalse($doctor->areEntitiesLoaded());
    }

    public function testClassThatIsNotMapped(): void
    {
        $this->provider->getConfiguration()->setEntities([Tag::class => null, self::class => null]);

        $this->assertSame(
            [\sprintf('Error: "%s" is configured but no auditing entity manager maps it: its changes are not audited.', self::class)],
            $this->problems($this->provider->getAuditor()),
        );
    }

    public function testNoAuditedEntity(): void
    {
        $this->provider->getConfiguration()->setEntities([]);

        $this->assertSame(['Error: No entity is audited.'], $this->problems($this->provider->getAuditor()));
    }

    public function testEntitiesThatAreNotAudited(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Vehicle::class => ['enabled' => true],
            Bike::class => ['enabled' => true],
            Tag::class => ['enabled' => false],
        ]);

        $findings = $this->findings($this->provider->getAuditor());

        $this->assertContains(\sprintf('Warning: "%s" is not audited although its parent "%s" is.', Car::class, Vehicle::class), $findings);
        $this->assertContains(\sprintf('Info: "%s" is configured but disabled.', Tag::class), $findings);

        $others = array_values(array_filter($findings, static fn (string $finding): bool => str_contains($finding, 'mapped entities are not audited')));
        $this->assertCount(1, $others);
        $this->assertStringContainsString(Author::class, $others[0]);
        // declared, or already reported with their parent
        foreach ([Tag::class, Vehicle::class, Bike::class, Car::class] as $class) {
            $this->assertStringNotContainsString($class, $others[0]);
        }
    }

    public function testDisabledParentAuditsNothingOfItsSubclasses(): void
    {
        $this->provider->getConfiguration()->setEntities([Tag::class => null, Vehicle::class => ['enabled' => false]]);

        $this->assertSame([], array_values(array_filter($this->findings($this->provider->getAuditor()), static fn (string $finding): bool => str_starts_with($finding, 'Warning: "'))));
    }

    public function testStaleAttributesCache(): void
    {
        $entityManager = $this->attributeEntityManager();
        $cache = new ArrayAdapter();
        $entityManager->getConfiguration()->setMetadataCache($cache);
        $auditor = $this->auditorOf($entityManager);

        // the first examination fills the cache with the current attributes
        $this->assertSame([], $this->attributeProblems($auditor));

        $item = $cache->getItem(DoctrineProvider::ATTRIBUTES_CACHE_KEY);
        $entities = $item->get();
        $this->assertIsArray($entities);
        unset($entities[AuditedEntity::class]);
        $cache->save($item->set($entities));

        $this->assertSame(
            ['Error: The auditing attributes changed since the metadata cache of the entity manager "default" was filled, and the former ones apply: '.AuditedEntity::class.'.'],
            $this->attributeProblems($this->auditorOf($entityManager)),
        );
    }

    public function testAttributeOfAClassMappedWithoutTheEntityAttribute(): void
    {
        $configuration = clone $this->entityManager()->getConfiguration();
        $configuration->setMetadataDriverImpl(new StaticPHPDriver([__DIR__.'/../Fixtures/Diagnostic']));

        $entityManager = new EntityManager($this->entityManager()->getConnection(), $configuration);

        $message = \sprintf('Error: The #[Auditable] attribute of "%s" is not read: the class is not mapped with the #[ORM\Entity] attribute.', AuditableWithoutEntityAttribute::class);
        $this->assertContains($message, $this->problems($this->auditorOf($entityManager)));

        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration(['entities' => [AuditableWithoutEntityAttribute::class => null]]));
        $this->assertNotContains($message, $this->problems($this->auditorOf($entityManager, $provider)));
    }

    public function testAttributeOfAMappedSuperclass(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Diagnostic/MappedSuperclass'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager($this->entityManager()->getConnection(), $configuration);

        $attributeProblems = fn (?DoctrineProvider $provider = null): array => array_values(array_filter(
            $this->problems($this->auditorOf($entityManager, $provider)),
            static fn (string $problem): bool => str_contains($problem, '#[Auditable]'),
        ));

        $this->assertSame(
            [\sprintf('Warning: The #[Auditable] attribute of the mapped superclass "%s" is not inherited, and these entities are not audited: %s.', Document::class, Quote::class)],
            $attributeProblems(),
            'Neither the entity that has the attribute nor the embeddable is reported.',
        );

        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration(['entities' => [Quote::class => null]]));
        $this->assertSame([], $attributeProblems($provider));
    }

    public function testAttributesOfAPreviousVersion(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/ObsoleteAttributes'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager($this->entityManager()->getConnection(), $configuration);

        $this->assertSame([
            \sprintf('Error: "%s" still has attributes of a previous version, which PHP ignores: DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable, DH\Auditor\Provider\Doctrine\Auditing\Annotation\Security, DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore.', FormerAnnotationEntity::class),
            \sprintf('Error: "%s" still has attributes of a previous version, which PHP ignores: DH\Auditor\Provider\Doctrine\Auditing\Attribute\Ignore.', FormerIgnoreEntity::class),
        ], array_values(array_filter(
            $this->problems($this->auditorOf($entityManager)),
            static fn (string $problem): bool => str_contains($problem, 'previous version'),
        )));
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideAuditedFieldsCases')]
    public function testAuditedFields(array $options, ?string $expected): void
    {
        $this->provider->getConfiguration()->setEntities([Tag::class => $options]);

        $this->assertSame(null === $expected ? [] : [$expected], $this->problems($this->provider->getAuditor()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     */
    public static function provideAuditedFieldsCases(): iterable
    {
        $nothing = \sprintf('Warning: No field of "%s" is audited: its updates write no entry.', Tag::class);

        yield 'only the title, the other side of the posts and the identifier are not looked at' => [['audited_columns' => ['title']], null];

        yield 'every field ignored' => [['ignored_columns' => ['title']], $nothing];

        yield 'empty allowlist' => [['audited_columns' => []], $nothing];

        yield 'unknown field in the allowlist' => [['audited_columns' => ['title', 'tag_title']], \sprintf('Warning: The "audited_columns" of "%s" name unknown properties: tag_title.', Tag::class)];

        yield 'disabled entity' => [['enabled' => false, 'ignored_columns' => ['title']], null];
    }

    public function testMissingAuditTables(): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement('DROP TABLE tag_audit');

        $this->assertSame(['Error: 1 audit table(s) are missing, the flushes that write to them fail: tag_audit.'], $this->problems($this->provider->getAuditor()));
    }

    public function testMissingTablesOfTheRootsAndOfIntegrity(): void
    {
        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration([
            'entities' => [Comment::class => ['roots' => ['post']]],
            'integrity' => true,
        ]));

        $this->assertSame(
            ['Error: 3 audit table(s) are missing, the flushes that write to them fail: audit_root, audit_chain, audit_checkpoint.'],
            $this->problems($this->auditorOf($this->otherEntityManager(), $provider)),
        );
    }

    public function testLegacyAuditTables(): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement('ALTER TABLE tag_audit ADD transaction_hash VARCHAR(40) DEFAULT NULL');
        $connection->executeStatement('DROP TABLE post_audit');

        $this->assertSame([
            'Error: 1 audit table(s) are still on the legacy v1 schema: tag_audit.',
            'Error: 1 audit table(s) are missing, the flushes that write to them fail: post_audit.',
        ], $this->problems($this->provider->getAuditor()));
    }

    public function testAuditTablesNotUpToDate(): void
    {
        $this->entityManager()->getConnection()->executeStatement('ALTER TABLE tag_audit DROP COLUMN extra_data');

        $problems = $this->problems($this->provider->getAuditor());

        $this->assertCount(1, $problems);
        $this->assertMatchesRegularExpression('/^Warning: The audit tables are not up to date: \d+ SQL statement\(s\) pending\.$/', $problems[0]);
    }

    public function testSkippedAuditTableIsNotMissing(): void
    {
        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration([
            'entities' => [Tag::class => null, Vehicle::class => ['enabled' => false]],
            'skip_disabled_entities' => true,
        ]));

        $this->assertSame([], $this->problems($this->auditorOf($this->otherEntityManager(), $provider)));
    }

    /**
     * Nothing is written to it: no flush fails.
     */
    public function testMissingAuditTableOfADisabledEntity(): void
    {
        $provider = $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration([
            'entities' => [Tag::class => null, Vehicle::class => ['enabled' => false]],
        ]));

        $problems = $this->problems($this->auditorOf($this->otherEntityManager(), $provider));
        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('Warning: The audit tables are not up to date', $problems[0]);
    }

    public function testResolveEntity(): void
    {
        $doctor = new Doctor($this->provider->getAuditor());

        $this->assertSame([Post::class], $doctor->resolveEntity(Post::class));
        $this->assertSame([Post::class], $doctor->resolveEntity('\\'.Post::class));
        $this->assertSame([Post::class], $doctor->resolveEntity('post'));
        $this->assertSame([], $doctor->resolveEntity('ost'));
    }

    public function testReport(): void
    {
        $this->provider->getConfiguration()->setEntities([Post::class => ['ignored_columns' => ['body'], 'audited_columns' => ['title']], Author::class => ['enabled' => false]]);
        $doctor = new Doctor($this->provider->getAuditor());

        $report = $doctor->report(Post::class);
        $this->assertNotInstanceOf(NotAuditedReason::class, $report->reason);
        $this->assertSame('post_audit', $report->auditTable);
        $this->assertStringStartsWith('20', (string) $report->lastEntry);
        $this->assertNull($report->fields['title']);
        $this->assertSame(NotAuditedReason::FieldIgnored, $report->fields['body']);
        $this->assertSame(NotAuditedReason::FieldNotListed, $report->fields['author']);
        // the changes of a collection are "associate" and "dissociate" entries: the allowlist does not apply
        $this->assertNull($report->fields['tags']);

        $this->assertSame(NotAuditedReason::EntityDisabled, $doctor->report(Author::class)->reason);

        $report = $doctor->report(Tag::class);
        $this->assertSame(NotAuditedReason::EntityNotAuditable, $report->reason);
        $this->assertNull($report->auditTable);
        $this->assertNull($report->lastEntry);
    }

    public function testReportWithoutStorageMapper(): void
    {
        $this->provider->registerStorageService(new StorageService('other', $this->entityManager()));

        $report = new Doctor($this->provider->getAuditor())->report(Post::class);

        $this->assertSame('post_audit', $report->auditTable);
        $this->assertNull($report->lastEntry);
    }

    public function testReportWithoutAuditTable(): void
    {
        $this->provider->getConfiguration()->setEntities([Vehicle::class => null]);

        $report = new Doctor($this->provider->getAuditor())->report(Vehicle::class);

        $this->assertSame('vehicle_audit', $report->auditTable);
        $this->assertNull($report->lastEntry);
    }

    public function testAttributeThatCannotBeRead(): void
    {
        $entityManager = $this->attributeEntityManager();
        $cache = new ArrayAdapter();
        $cache->save($cache->getItem(DoctrineProvider::ATTRIBUTES_CACHE_KEY)->set([]));
        $configuration = $entityManager->getConfiguration();
        $configuration->setMetadataCache($cache);
        $configuration->setMetadataDriverImpl(new AttributeDriver([__DIR__.'/../InvalidFixtures']));

        $problems = $this->attributeProblems($this->auditorOf($entityManager, $this->createUnregisteredDoctrineProvider($this->createProviderConfiguration(['entities' => [AuditedEntity::class => null]]))));

        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('Error: The auditing attributes cannot be read: Invalid #[', $problems[0]);
    }

    private function entityManager(): EntityManagerInterface
    {
        $service = $this->provider->getAuditingServices()['default'];
        $this->assertInstanceOf(AuditingService::class, $service);

        return $service->getEntityManager();
    }

    /**
     * On the same database, without the listeners of the provider of the test.
     */
    private function otherEntityManager(): EntityManagerInterface
    {
        return new EntityManager($this->entityManager()->getConnection(), $this->entityManager()->getConfiguration());
    }

    private function attributeEntityManager(): EntityManagerInterface
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Fixtures/Entity/Attribute'], true);
        $configuration->enableNativeLazyObjects(true);

        return new EntityManager($this->entityManager()->getConnection(), $configuration);
    }

    private function auditorOf(EntityManagerInterface $entityManager, ?DoctrineProvider $provider = null): Auditor
    {
        $provider ??= $this->createUnregisteredDoctrineProvider();
        $provider->registerAuditingService(new AuditingService('default', $entityManager));
        $provider->registerStorageService(new StorageService('default', $entityManager));

        return $this->createAuditor()->registerProvider($provider)->getProvider(DoctrineProvider::class)->getAuditor();
    }

    private function otherProvider(): AbstractProvider
    {
        return new class($this->createStub(ConfigurationInterface::class)) extends AbstractProvider {
            public function __construct(ConfigurationInterface $configuration)
            {
                $this->configuration = $configuration;
            }

            public function persist(LifecycleEvent $event): void {}

            public function supportsStorage(): bool
            {
                return true;
            }

            public function supportsAuditing(): bool
            {
                return true;
            }
        };
    }

    /**
     * @return list<string>
     */
    private function labels(Auditor $auditor): array
    {
        $labels = [];
        foreach (new Doctor($auditor)->examine() as $check) {
            $labels[] = $check->label;
        }

        return $labels;
    }

    /**
     * Errors and warnings.
     *
     * @return list<string>
     */
    private function problems(Auditor $auditor, ?Doctor $doctor = null): array
    {
        return array_values(array_filter($this->findings($auditor, $doctor), static fn (string $finding): bool => !str_starts_with($finding, 'Info: ')));
    }

    /**
     * @return list<string>
     */
    private function attributeProblems(Auditor $auditor): array
    {
        return array_values(array_filter($this->problems($auditor), static fn (string $finding): bool => str_contains($finding, 'auditing attributes')));
    }

    /**
     * @return list<string>
     */
    private function findings(Auditor $auditor, ?Doctor $doctor = null): array
    {
        $findings = [];
        foreach (($doctor ?? new Doctor($auditor))->examine() as $check) {
            array_push($findings, ...\array_map(static fn (Finding $finding): string => $finding->severity->name.': '.$finding->message, $check->findings));
        }

        return $findings;
    }
}
