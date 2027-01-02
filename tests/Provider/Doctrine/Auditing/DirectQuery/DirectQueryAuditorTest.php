<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorMiddleware;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditor;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * @internal
 */
#[Small]
final class DirectQueryAuditorTest extends TestCase
{
    use BlogSchemaSetupTrait;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logs = [];

    public function testADqlUpdateIsReported(): void
    {
        $this->entityManager()->createQuery('UPDATE '.Post::class.' p SET p.title = :title WHERE p.id = :id')
            ->setParameter('title', 'Changed')
            ->setParameter('id', 1)
            ->execute()
        ;

        $this->assertCount(1, $this->logs);
        [$level, $message, $context] = $this->logs[0];
        $this->assertSame('warning', $level);
        $this->assertSame('A direct {type} statement on "{table}" changed rows of {entities} outside of a flush: its changes are not audited.', $message);
        $this->assertSame('UPDATE', $context['type']);
        $this->assertSame('post', $context['table']);
        $this->assertSame(Post::class, $context['entities']);
        $this->assertSame(1, $context['rows']);
        $this->assertStringStartsWith('UPDATE post SET', $context['sql']);
    }

    /**
     * The warning comes once the statement has run, with the number of rows it changed.
     */
    public function testAStatementThatChangesNoRowIsNotReported(): void
    {
        $events = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $connection = $this->entityManager()->getConnection();

        $connection->executeStatement("UPDATE post SET title = 'x' WHERE id = 999");
        $this->entityManager()->createQuery('DELETE FROM '.Comment::class.' c WHERE c.id = 999')->execute();
        $this->assertSame([], $this->logs);
        $this->assertCount(2, $events, 'The listeners are told of every statement.');

        $connection->executeStatement("UPDATE post SET title = 'x'");
        $this->assertSame([(int) $connection->fetchOne('SELECT COUNT(*) FROM post')], \array_map(static fn (array $log): mixed => $log[2]['rows'], $this->logs));
    }

    /**
     * A statement that fails is not reported.
     */
    public function testAFailedStatementIsNotReported(): void
    {
        try {
            $this->entityManager()->getConnection()->executeStatement('UPDATE post SET missing = 1');
            $this->fail('The statement fails.');
        } catch (Exception) {
        }

        $this->assertSame([], $this->logs);
    }

    /**
     * SQLite counts no row for a statement with a RETURNING clause: the number is unknown, and the statement reported.
     */
    public function testAStatementWithAReturningClause(): void
    {
        $connection = $this->entityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->markTestSkipped('No UPDATE … RETURNING on MySQL and MariaDB.');
        }

        $connection->executeQuery("UPDATE post SET title = 'x' WHERE id = 1 RETURNING id")->fetchAllAssociative();

        $this->assertSame([$platform instanceof SQLitePlatform ? null : 1], \array_map(static fn (array $log): mixed => $log[2]['rows'], $this->logs));
    }

    /**
     * A TRUNCATE does not tell the rows it deleted.
     */
    public function testATruncateIsReportedWithoutItsRows(): void
    {
        $connection = $this->entityManager()->getConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('SQLite has no TRUNCATE.');
        }

        $connection->executeStatement($connection->getDatabasePlatform()->getTruncateTableSQL($connection->quoteSingleIdentifier('comment')));

        $this->assertCount(1, $this->logs);
        $this->assertSame('DELETE', $this->logs[0][2]['type']);
        $this->assertNull($this->logs[0][2]['rows']);
    }

    public function testAnEventTellsTheStatementWasReported(): void
    {
        $events = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");

        $this->assertCount(1, $events);
        $this->assertSame(DirectQueryOutcome::Reported, $events[0]->outcome);
        $this->assertSame($connection, $events[0]->connection);
        $this->assertSame("UPDATE post SET title = 'x' WHERE id = 1", $events[0]->sql, 'The statement as run, with its literals.');
        $this->assertSame([Post::class], $events[0]->entities);
        $this->assertSame(0, $events[0]->changes);
    }

    public function testTheLiteralsOfTheStatementAreNotLogged(): void
    {
        $this->entityManager()->getConnection()->executeStatement("UPDATE author SET email = 'secret@example.com' WHERE id = 1");

        $this->assertSame('UPDATE author SET email = ? WHERE id = ?', $this->logs[0][2]['sql']);
    }

    public function testAnAuditingServiceRegisteredAfterTheFirstStatementIsTakenIntoAccount(): void
    {
        $service = $this->provider->getAuditingServiceForEntity(Post::class);

        $provider = new DoctrineProvider($this->createProviderConfiguration(['direct_queries' => Configuration::DIRECT_QUERIES_WARN]));
        $this->createAuditor()->registerProvider($provider);
        $provider->getConfiguration()->setEntities([Post::class => ['enabled' => true]]);
        $provider->setLogger($this->provider->getLogger());
        $this->auditorDriver()->watchDirectQueries($provider->getDirectQueryAuditor());

        $connection = $service->getEntityManager()->getConnection();
        $connection->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");
        $this->assertSame([], $this->logs, 'No auditing entity manager on the connection yet.');

        $provider->registerAuditingService($service);
        $connection->executeStatement("UPDATE post SET title = 'y' WHERE id = 1");
        $this->assertCount(1, $this->logs);
    }

    public function testADqlDeleteIsReported(): void
    {
        // the table name of Comment is quoted in its mapping
        $this->entityManager()->createQuery('DELETE FROM '.Comment::class.' c WHERE c.id = 1')->execute();

        $this->assertCount(1, $this->logs);
        $this->assertSame('DELETE', $this->logs[0][2]['type']);
        $this->assertSame('comment', $this->logs[0][2]['table']);
        $this->assertSame(Comment::class, $this->logs[0][2]['entities']);
    }

    public function testSqlRunOnTheConnectionIsReported(): void
    {
        $connection = $this->entityManager()->getConnection();
        $comment = $connection->quoteSingleIdentifier('comment');

        // prepared, with parameters
        $connection->executeStatement('DELETE FROM '.$comment.' WHERE id = ?', [1]);

        // run as is, without parameters (exec())
        $connection->executeStatement("UPDATE author SET fullname = 'x' WHERE id = 1");

        // run as a query (query())
        $connection->executeQuery("UPDATE author SET fullname = 'y' WHERE id = 1");

        // a statement whose condition is not read
        $connection->executeStatement('DELETE FROM '.$comment);

        $this->assertSame(['comment', 'author', 'author', 'comment'], \array_map(static fn (array $log): string => $log[2]['table'], $this->logs));
        $this->assertSame(Author::class, $this->logs[1][2]['entities']);
    }

    public function testTheStatementsOfAFlushAreNotReported(): void
    {
        $entityManager = $this->entityManager();
        $post = $entityManager->find(Post::class, 1);
        $this->assertInstanceOf(Post::class, $post);

        $post->setTitle('Changed by the unit of work');
        $entityManager->flush();

        $entityManager->remove($post);
        $entityManager->flush();

        $this->assertSame([], $this->logs);
    }

    public function testAnInsertIsReported(): void
    {
        $this->entityManager()->getConnection()->executeStatement("INSERT INTO tag (title) VALUES ('new'), ('newer')");

        $this->assertCount(1, $this->logs);
        $this->assertSame('INSERT', $this->logs[0][2]['type']);
        $this->assertSame(2, $this->logs[0][2]['rows']);
        $this->assertSame('INSERT INTO tag (title) VALUES (?), (?)', $this->logs[0][2]['sql']);
    }

    public function testOtherStatementsAreNotReported(): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->executeQuery('SELECT * FROM post');

        // the audit tables are no table of an audited entity
        $connection->executeStatement('DELETE FROM post_audit WHERE id = 0');

        $this->assertSame([], $this->logs);
    }

    public function testTheStatementsOfEntitiesNotAuditedAreNotReported(): void
    {
        $this->provider->getConfiguration()->disableAuditFor(Post::class);
        $this->entityManager()->getConnection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");
        $this->assertSame([], $this->logs, 'An entity whose auditing is disabled.');

        $this->provider->getConfiguration()->enableAuditFor(Post::class);
        $this->provider->getAuditor()->getConfiguration()->disable();
        $this->entityManager()->getConnection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 2");
        $this->assertSame([], $this->logs, 'Auditing disabled.');
    }

    public function testNothingIsWatchedWithTheDefaultMode(): void
    {
        $this->assertSame(Configuration::DIRECT_QUERIES_IGNORE, $this->createProviderConfiguration()->getDirectQueries());

        // a provider built again for the connection, with the default option, takes the watching over and looks no
        // further (its entities and their modes can change)
        $provider = new DoctrineProvider($this->createProviderConfiguration());
        $provider->registerAuditingService($this->provider->getAuditingServiceForEntity(Post::class));

        $this->entityManager()->getConnection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");

        $this->assertSame([], $this->logs);
        $this->assertSame($provider->getDirectQueryAuditor(), $this->auditorDriver()->getDirectQueryAuditor());
    }

    public function testTheLoaderRunsOnceAtTheFirstWritingStatement(): void
    {
        $calls = 0;
        $configuration = new DbalConfiguration();
        $configuration->setMiddlewares([new AuditorMiddleware(static function () use (&$calls): void {
            ++$calls;
        })]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        $connection->executeStatement('CREATE TABLE t (id INTEGER)');
        $connection->executeQuery('SELECT * FROM t');
        $this->assertSame(0, $calls, 'Only a statement that may write runs it.');

        $connection->executeStatement('UPDATE t SET id = 2');
        $connection->executeStatement('DELETE FROM t');
        $this->assertSame(1, $calls);
    }

    public function testTheLoaderIsForgottenOnceTheConnectionIsWatched(): void
    {
        $driver = new AuditorDriver($this->createStub(Driver::class), static function (): never {
            self::fail('The loader is not run once an auditor watches the connection.');
        });

        $auditor = new DirectQueryAuditor($this->provider);
        $driver->watchDirectQueries($auditor);

        $this->assertSame($auditor, $driver->getDirectQueryAuditor());
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'direct_queries' => Configuration::DIRECT_QUERIES_WARN,
        ]));

        $this->provider->setLogger(new class($this->logs) extends AbstractLogger {
            /**
             * @param list<array{string, string, array<string, mixed>}> $logs
             */
            public function __construct(private array &$logs) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        });
    }

    private function entityManager(): EntityManagerInterface
    {
        // the seeding runs no direct statement
        $this->assertSame([], $this->logs);

        return $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager();
    }

    private function auditorDriver(): AuditorDriver
    {
        $driver = $this->provider->getDoctrineSubscriber()->getWrappedDriver($this->entityManager()->getConnection()->getDriver());
        $this->assertInstanceOf(AuditorDriver::class, $driver);

        return $driver;
    }
}
