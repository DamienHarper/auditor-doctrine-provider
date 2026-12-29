<?php

declare(strict_types=1);

/*
 * Writes audit entries with auditor-doctrine-provider 1.x, or auditor 3.x which had the provider built in (the
 * version installed in this directory), then saves every audit row as it is in the database. The 2.x test
 * (tests/MigrationE2E) migrates the same databases and compares the result with this snapshot.
 *
 * Usage: php tools/migration-e2e/v1/generate.php (settings: see tests/MigrationE2E/Fixtures/Environment.php)
 */

require __DIR__.'/vendor/autoload.php';

use Composer\InstalledVersions;
use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorMiddleware;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Provider\Service\StorageServiceInterface;
use DH\Auditor\Tests\MigrationE2E\Fixtures\Blame;
use DH\Auditor\Tests\MigrationE2E\Fixtures\Environment;
use DH\Auditor\Tests\MigrationE2E\Fixtures\Scenario;
use DH\Auditor\Tests\MigrationE2E\Fixtures\Type\MoneyType;
use DH\Auditor\User\User;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\EventDispatcher\EventDispatcher;

MoneyType::register();

/**
 * Connects to a storage and drops every table left by a previous run.
 */
function connect(string $storage): Connection
{
    $params = Environment::connectionParameters($storage);
    if ('pdo_sqlite' === $params['driver'] && is_file($params['path'])) {
        unlink($params['path']);
    }

    $configuration = new DbalConfiguration();
    $configuration->setMiddlewares([new AuditorMiddleware()]);
    $connection = DriverManager::getConnection($params, $configuration);

    foreach ($connection->createSchemaManager()->introspectSchema()->toDropSql($connection->getDatabasePlatform()) as $sql) {
        $connection->executeStatement($sql);
    }

    return $connection;
}

function entityManager(Connection $connection): EntityManagerInterface
{
    $configuration = method_exists(ORMSetup::class, 'createAttributeMetadataConfig')
        ? ORMSetup::createAttributeMetadataConfig([Environment::entityPath()], true)
        : ORMSetup::createAttributeMetadataConfiguration([Environment::entityPath()], true);
    $configuration->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
    $configuration->enableNativeLazyObjects(true);

    return new EntityManager($connection, $configuration);
}

$entityManagers = [
    Environment::PRIMARY => entityManager(connect(Environment::PRIMARY)),
    Environment::SECONDARY => entityManager(connect(Environment::SECONDARY)),
];

$auditor = new Auditor(new AuditorConfiguration(['timezone' => 'UTC', 'enabled' => true]), new EventDispatcher());
$auditor->getConfiguration()
    ->setUserProvider(static fn (): ?User => null === Blame::$user ? null : new User(Blame::$user[0], Blame::$user[1]))
    ->setSecurityProvider(static fn (): array => [Blame::$ip, Blame::$firewall])
;

// auditor 3.x has no extra data: neither a provider nor the column
$hasExtraData = method_exists($auditor->getConfiguration(), 'setExtraDataProvider');
if ($hasExtraData) {
    $auditor->getConfiguration()->setExtraDataProvider(static fn (): ?array => Blame::$extraData);
}

$provider = new DoctrineProvider(new Configuration([
    'table_prefix' => '',
    'table_suffix' => '_audit',
    'ignored_columns' => [],
    'entities' => Environment::entities(),
    'viewer' => false,
]));
$provider->registerStorageService(new StorageService(Environment::PRIMARY, $entityManagers[Environment::PRIMARY]));
$provider->registerStorageService(new StorageService(Environment::SECONDARY, $entityManagers[Environment::SECONDARY]));
$provider->registerAuditingService(new AuditingService('default', $entityManagers[Environment::PRIMARY]));
$auditor->registerProvider($provider);
$provider->getConfiguration()->setStorageMapper(
    static fn (string $entity, array $storageServices): StorageServiceInterface => $storageServices[
        \in_array($entity, Environment::secondaryEntities(), true) ? Environment::SECONDARY : Environment::PRIMARY
    ]
);

$primary = $entityManagers[Environment::PRIMARY];
new SchemaTool($primary)->createSchema($primary->getMetadataFactory()->getAllMetadata());
new SchemaManager($provider)->updateAuditSchema();

new Scenario($primary)->run();

// Entries written before auditor 3.2.0, still in the tables of long-lived installations: a JSON field got a field
// diff holding the whole old and new values, not a deep diff.
$preJsonDeepDiffRow = static fn (string $type, string $objectId, array $diffs): array => [
    'type' => $type,
    'object_id' => $objectId,
    'discriminator' => null,
    'transaction_hash' => sha1('before auditor 3.2.0'),
    'diffs' => json_encode($diffs, JSON_THROW_ON_ERROR),
    'extra_data' => null,
    'blame_id' => '1',
    'blame_user' => 'dark.vador',
    'blame_user_fqdn' => User::class,
    'blame_user_firewall' => 'main',
    'ip' => '10.0.0.1',
    'created_at' => '2024-06-01 12:00:00',
];
foreach ([
    $preJsonDeepDiffRow('update', '2', [
        'fullname' => ['old' => 'Leia', 'new' => 'Leia Organa'],
        'settings' => ['old' => ['theme' => 'dark', 'notifications' => ['email' => true]], 'new' => ['theme' => 'light', 'notifications' => ['email' => false]]],
    ]),
    $preJsonDeepDiffRow('update', '2', ['settings' => ['old' => [], 'new' => ['first' => 'key']]]),
    $preJsonDeepDiffRow('update', '2', ['settings' => ['old' => [1, 2], 'new' => [1, 2, 3]]]),
] as $row) {
    $primary->getConnection()->insert('e2e_author_audit', $hasExtraData ? $row : array_diff_key($row, ['extra_data' => null]));
}

// Every audit row, as stored by 1.x (with a null extra_data when the column does not exist)
$package = InstalledVersions::isInstalled('damienharper/auditor-doctrine-provider') ? 'damienharper/auditor-doctrine-provider' : 'damienharper/auditor';
$snapshot = [
    'provider_version' => $package.' '.InstalledVersions::getPrettyVersion($package).' ('.InstalledVersions::getReference($package).')',
    'storages' => [],
];
foreach ($entityManagers as $storage => $entityManager) {
    $connection = $entityManager->getConnection();
    foreach ($connection->createSchemaManager()->introspectTableNames() as $name) {
        $table = $name->getUnqualifiedName()->getValue();
        if (!str_ends_with($table, '_audit')) {
            continue;
        }

        $snapshot['storages'][$storage][$table] = array_map(
            static fn (array $row): array => $row + ['extra_data' => null],
            $connection->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY id', $table)),
        );
    }
}

file_put_contents(Environment::snapshotPath(), json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

$counts = [];
foreach ($snapshot['storages'] as $storage => $tables) {
    foreach ($tables as $table => $rows) {
        $counts[] = \sprintf('%s.%s: %d', $storage, $table, \count($rows));
    }
}

echo $snapshot['provider_version'], "\n", implode("\n", $counts), "\n";
