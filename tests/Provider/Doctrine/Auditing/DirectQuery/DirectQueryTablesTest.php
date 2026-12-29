<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorConnection;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorMiddleware;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditor;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectWrite;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Animal;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Cat;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Dog;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Issue101\ParentEntity;
use DH\Auditor\Tests\Provider\Doctrine\Traits\DoctrineProviderTrait;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The tables of the audited entities a direct statement is looked for in.
 *
 * @internal
 */
#[Small]
final class DirectQueryTablesTest extends TestCase
{
    use DoctrineProviderTrait;

    private const array PATHS = [
        __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
        __DIR__.'/../../Fixtures/Entity/Standard/Blog',
        __DIR__.'/../../Fixtures/Entity/Inheritance',
        __DIR__.'/../../Fixtures/Issue101',
    ];

    private DoctrineProvider $provider;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        parent::setUp();

        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration([
            'direct_queries' => Configuration::DIRECT_QUERIES_WARN,
            'entities' => [
                Post::class => ['enabled' => true],
                Animal::class => ['enabled' => true],
                Cat::class => ['enabled' => true],
                Dog::class => ['enabled' => true],
                Vehicle::class => ['enabled' => true],
                Car::class => ['enabled' => true],
                Bike::class => ['enabled' => true],
                // not an entity, a mapped superclass: no table
                \stdClass::class => ['enabled' => true],
                ParentEntity::class => ['enabled' => true],
            ],
        ]));

        $this->entityManager = $this->createEntityManager(self::PATHS, 'direct_query_tables', ['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->provider->registerStorageService(new StorageService('default', $this->entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $this->entityManager));

        // another entity manager of the same connection, mapping the same tables
        $this->provider->registerAuditingService(new AuditingService('same_connection', $this->createEntityManager(self::PATHS, 'direct_query_tables')));

        // an entity manager whose connection is not connected yet
        $configuration = new DbalConfiguration();
        $configuration->setMiddlewares([new AuditorMiddleware()]);
        $ormConfiguration = ORMSetup::createAttributeMetadataConfiguration(self::PATHS, true);
        $ormConfiguration->enableNativeLazyObjects(true);
        $this->provider->registerAuditingService(new AuditingService('not_connected', new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $ormConfiguration,
        )));

        $auditor->registerProvider($this->provider);
    }

    public function testAClassTableInheritance(): void
    {
        $write = $this->inspect('UPDATE animal SET label = ?');

        $this->assertInstanceOf(DirectWrite::class, $write);
        $this->assertSame($this->entityManager, $write->entityManager, 'The first entity manager of the connection tells the entries.');
        $this->assertSame([Animal::class, Cat::class, Dog::class], $write->entityNames(), 'The table of the parent holds the rows of its subclasses.');

        $write = $this->inspect('DELETE FROM cat');
        $this->assertInstanceOf(DirectWrite::class, $write);
        $this->assertSame([Cat::class], $write->entityNames());
    }

    public function testASingleTableInheritance(): void
    {
        $write = $this->inspect("UPDATE vehicle SET label = 'x'");

        $this->assertInstanceOf(DirectWrite::class, $write);
        $this->assertSame([Vehicle::class, Car::class, Bike::class], $write->entityNames(), 'The entity mapping the table comes first.');
    }

    public function testTablesWithoutAuditedEntity(): void
    {
        $this->assertNull($this->inspect('UPDATE entity SET label = ?'), 'A mapped superclass has no table.');
        $this->assertNull($this->inspect('UPDATE author SET fullname = ?'), 'Author is not audited.');
        $this->assertNotContains(Author::class, array_keys($this->provider->getConfiguration()->getEntities()));
    }

    public function testATableInASchemaIsKnownUnderBothNames(): void
    {
        $this->entityManager->getClassMetadata(Post::class)->setPrimaryTable(['schema' => 'blog']);

        $this->assertInstanceOf(DirectWrite::class, $this->inspect('UPDATE blog.post SET title = ?'));
        $this->assertInstanceOf(DirectWrite::class, $this->inspect('UPDATE post SET title = ?'));
    }

    public function testATableNamedWithTheSchemaOfTheConnection(): void
    {
        $this->assertInstanceOf(DirectWrite::class, $this->inspect('UPDATE main.post SET title = ?'));
        $this->assertInstanceOf(DirectWrite::class, $this->inspect('UPDATE "main"."Post" SET title = ?'));
        $this->assertNull($this->inspect('UPDATE other.post SET title = ?'));
        $this->assertNull($this->inspect('UPDATE main.author SET fullname = ?'), 'Author is not audited.');

        // an entity mapped with a schema is in another table
        $this->entityManager->getClassMetadata(Post::class)->setPrimaryTable(['schema' => 'blog']);
        $this->assertNull($this->inspect('UPDATE main.post SET title = ?'));
        $this->assertInstanceOf(DirectWrite::class, $this->inspect('UPDATE blog.post SET title = ?'));
    }

    public function testTheTablesAreKeptUntilReset(): void
    {
        $auditor = new DirectQueryAuditor($this->provider);
        $connection = $this->driverConnection();

        $this->assertNull($auditor->inspect($connection, 'UPDATE blog.post SET title = ?'));

        // a mapping changed after the first statement is only seen once the tables are forgotten
        $this->entityManager->getClassMetadata(Post::class)->setPrimaryTable(['schema' => 'blog']);
        $this->assertNull($auditor->inspect($connection, 'UPDATE blog.post SET title = ?'));

        $auditor->reset();
        $this->assertInstanceOf(DirectWrite::class, $auditor->inspect($connection, 'UPDATE blog.post SET title = ?'));
    }

    public function testNothingIsInspectedWhenDirectQueriesAreIgnored(): void
    {
        $provider = new DoctrineProvider($this->createProviderConfiguration(['entities' => [Post::class => ['enabled' => true]]]));
        $provider->registerAuditingService(new AuditingService('default', $this->entityManager));

        $this->assertNull((new DirectQueryAuditor($provider))->inspect($this->driverConnection(), 'UPDATE post SET title = ?'));
    }

    /**
     * The entities of a single table inheritance share their statements: the strongest of their modes applies.
     */
    public function testTheStrongestModeOfTheEntitiesOfATable(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Vehicle::class => ['enabled' => true],
            Car::class => ['enabled' => true, 'direct_queries' => Configuration::DIRECT_QUERIES_AUDIT],
            Bike::class => ['enabled' => true, 'direct_queries' => Configuration::DIRECT_QUERIES_IGNORE],
        ]);
        new SchemaTool($this->entityManager)->createSchema([$this->entityManager->getClassMetadata(Vehicle::class)]);
        $outcomes = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event) use (&$outcomes): void {
            $outcomes[] = $event->outcome;
        });

        $write = $this->inspect("UPDATE vehicle SET label = 'x'");
        $this->assertInstanceOf(DirectWrite::class, $write);
        new DirectQueryAuditor($this->provider)->run($write, static fn (): int => 0);

        $this->assertSame([DirectQueryOutcome::Audited], $outcomes);
    }

    public function testWhetherTheDirectQueriesAreWatched(): void
    {
        $configuration = $this->createProviderConfiguration(['entities' => [Post::class => ['enabled' => true]]]);
        $this->assertFalse($configuration->watchesDirectQueries());

        $configuration->setEntities([Post::class => ['enabled' => true, 'direct_queries' => Configuration::DIRECT_QUERIES_WARN]]);
        $this->assertTrue($configuration->watchesDirectQueries(), 'Read again once the entities change.');

        $configuration->setEntities([Post::class => ['enabled' => true, 'direct_queries' => Configuration::DIRECT_QUERIES_IGNORE]]);
        $this->assertFalse($configuration->watchesDirectQueries());
        $this->assertTrue($this->createProviderConfiguration(['direct_queries' => Configuration::DIRECT_QUERIES_AUDIT])->watchesDirectQueries());
    }

    public function testAnInvalidModeOfAnEntity(): void
    {
        $this->provider->getConfiguration()->setEntities([Post::class => ['enabled' => true, 'direct_queries' => 'log']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Entity "'.Post::class.'": "direct_queries" must be "ignore", "warn", "audit" or null, string given.');

        $this->provider->getConfiguration()->getDirectQueriesFor(Post::class);
    }

    private function inspect(string $sql): ?DirectWrite
    {
        return (new DirectQueryAuditor($this->provider))->inspect($this->driverConnection(), $sql);
    }

    private function driverConnection(): AuditorConnection
    {
        $connection = $this->entityManager->getConnection();
        $connection->getNativeConnection();
        $driverConnection = new \ReflectionProperty(Connection::class, '_conn')->getValue($connection);
        $this->assertInstanceOf(AuditorConnection::class, $driverConnection);

        return $driverConnection;
    }
}
