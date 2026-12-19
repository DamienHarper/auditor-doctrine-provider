<?php

declare(strict_types=1);

/*
 * Writes audited entities to the database of DATABASE_URL (a server, or an SQLite file), with the integrity option on, for ConcurrentWritesTest:
 * several of these processes run at once on the same chained audit tables.
 *
 * Usage: php concurrent-writer.php <iterations> <batch size> <seed>
 */

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorMiddleware;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\User\User;
use Doctrine\DBAL\Configuration as DBALConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Symfony\Component\EventDispatcher\EventDispatcher;

require __DIR__.'/../../../../../vendor/autoload.php';

[, $iterations, $batchSize, $seed] = $argv + [null, '20', '0', '1'];
mt_srand((int) $seed);

$url = getenv('DATABASE_URL');
if (!is_string($url) || '' === $url) {
    fwrite(STDERR, "DATABASE_URL is required.\n");

    exit(1);
}

$params = new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite'])->parse($url);
$dbalConfiguration = new DBALConfiguration();
$dbalConfiguration->setMiddlewares([new AuditorMiddleware()]);
$connection = DriverManager::getConnection($params, $dbalConfiguration);
if (!$connection->getDatabasePlatform() instanceof SQLitePlatform && str_contains((string) $connection->fetchOne('SELECT VERSION()'), 'MariaDB')) {
    // MariaDB 11.6+ (innodb_snapshot_isolation) refuses, in REPEATABLE READ, a locking read of a row changed since the
    // snapshot of the transaction: chained tables need READ COMMITTED there, as on PostgreSQL
    $connection->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);
}

$ormConfiguration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../Entity/Standard/Blog'], true);
$ormConfiguration->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
$ormConfiguration->enableNativeLazyObjects(true);
$em = new EntityManager($connection, $ormConfiguration);

$auditor = new Auditor(new AuditorConfiguration(['timezone' => 'UTC', 'enabled' => true]), new EventDispatcher());
$provider = new DoctrineProvider(new Configuration(['integrity' => true, 'batch_size' => is_numeric($batchSize) ? (int) $batchSize : $batchSize]));
$auditor->registerProvider($provider);
$provider->registerStorageService(new StorageService('default', $em));
$provider->registerAuditingService(new AuditingService('default', $em));
$provider->getConfiguration()->setEntities([Author::class => ['enabled' => true], Post::class => ['enabled' => true]]);
$auditor->getConfiguration()->setUserProvider(static fn (): User => new User($seed, 'writer'.$seed));

for ($i = 0; $i < (int) $iterations; ++$i) {
    $author = new Author()->setFullname('Writer '.$seed.' #'.$i)->setEmail('writer'.$seed.'@example.com');
    $post = new Post()->setTitle('Post '.$seed.' #'.$i)->setBody('Body')->setCreatedAt(new DateTimeImmutable());

    // the tables are written in either order, in one flush or in two flushes of one transaction
    $entities = 0 === mt_rand(0, 1) ? [$author, $post] : [$post, $author];
    if (0 === mt_rand(0, 1)) {
        foreach ($entities as $entity) {
            $em->persist($entity);
        }

        $em->flush();
    } else {
        $em->wrapInTransaction(static function () use ($em, $entities): void {
            // a read first, as most transactions do: on MariaDB, it opens the snapshot the locking reads are checked against
            // (not on SQLite, where a transaction that reads before it writes fails when another one writes meanwhile)
            if (!$em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
                $em->getConnection()->fetchOne('SELECT COUNT(*) FROM author');
            }
            foreach ($entities as $entity) {
                $em->persist($entity);
                $em->flush();
            }
        });
    }

    $em->clear();
}
