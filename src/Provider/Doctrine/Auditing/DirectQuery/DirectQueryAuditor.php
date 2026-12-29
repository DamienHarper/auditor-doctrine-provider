<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorConnection;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditorTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Watches the UPDATE, DELETE and TRUNCATE statements run on the tables of the audited entities outside of a flush
 * ("direct queries": DQL, the query builder of DBAL, SQL run on the connection), which the unit of work never sees.
 *
 * With `direct_queries: 'warn'`, each such statement is reported by a warning on the logger of the provider, before
 * it runs.
 *
 * @internal
 *
 * @see DirectQueryAuditorTest
 */
final class DirectQueryAuditor
{
    /**
     * Per connection of the driver: the connection of its entity manager, and the audited entities by table.
     *
     * @var \WeakMap<AuditorConnection, array{string, ?Connection, array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}>}>
     */
    private \WeakMap $tables;

    public function __construct(private readonly DoctrineProvider $provider)
    {
        $this->tables = new \WeakMap();
    }

    /**
     * Whether direct queries are watched at all.
     */
    public function isEnabled(): bool
    {
        return Configuration::DIRECT_QUERIES_IGNORE !== $this->configuration()->getDirectQueries();
    }

    /**
     * The statement when it is an UPDATE, DELETE or TRUNCATE statement on the table of audited entities, null otherwise.
     */
    public function inspect(AuditorConnection $driverConnection, string $sql): ?DirectWrite
    {
        if (!$this->isEnabled()) {
            return null;
        }

        [$connection, $tables] = $this->tablesOf($driverConnection);
        if (!$connection instanceof Connection || [] === $tables) {
            return null;
        }

        $statement = SqlStatement::parse($sql, $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform);
        if (!$statement instanceof SqlStatement) {
            return null;
        }

        foreach ($statement->tables as $table) {
            if (!isset($tables[$table])) {
                continue;
            }

            [$entityManager, $classes] = $tables[$table];

            return new DirectWrite($statement, $sql, $connection, $table, $entityManager, $classes, $statement->unsupported);
        }

        return null;
    }

    /**
     * Runs the statement ($execute), reporting its changes first.
     *
     * @template T
     *
     * @param \Closure(): T                    $execute
     * @param array<int|string, mixed>         $parameters values bound to the statement, by position (from 1) or name
     * @param array<int|string, ParameterType> $types      their types
     *
     * @return T
     */
    public function run(DirectWrite $write, \Closure $execute, array $parameters = [], array $types = []): mixed
    {
        $entities = array_values(array_filter($write->entityNames(), $this->provider->isAudited(...)));
        if ([] === $entities || Configuration::DIRECT_QUERIES_WARN !== $this->configuration()->getDirectQueries()) {
            return $execute();
        }

        $this->provider->getLogger()->warning('A direct {type} statement on "{table}" changes {entities} outside of a flush: its changes are not audited.', [
            'type' => mb_strtoupper($write->statement->kind),
            'table' => $write->table,
            'entities' => implode(', ', $entities),
            'sql' => SqlStatement::redact($write->sql, $write->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform),
        ]);

        return $execute();
    }

    /**
     * Forgets the tables of the audited entities and the connections of the entity managers.
     */
    public function reset(): void
    {
        $this->tables = new \WeakMap();
    }

    /**
     * The connection of the auditing entity manager whose driver connection is $driverConnection, and the audited
     * entities of the auditing entity managers on that connection, by table.
     *
     * @return array{?Connection, array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}>}
     */
    private function tablesOf(AuditorConnection $driverConnection): array
    {
        $entities = array_keys($this->configuration()->getEntities());
        $services = $this->provider->getAuditingServices();

        // the audited entities and the auditing entity managers can change after the first statement
        $version = implode("\0", $entities)."\0".implode(',', array_map(spl_object_id(...), $services));
        if (isset($this->tables[$driverConnection]) && $this->tables[$driverConnection][0] === $version) {
            return [$this->tables[$driverConnection][1], $this->tables[$driverConnection][2]];
        }

        $connection = null;
        $tables = [];
        foreach ($services as $service) {
            \assert($service instanceof AuditingService);   // helps PHPStan
            $entityManager = $service->getEntityManager();
            $candidate = $entityManager->getConnection();

            // a connection not connected yet is not the one running the statement
            if (!$candidate->isConnected() || $candidate->getNativeConnection() !== $driverConnection->getNativeConnection()) {
                continue;
            }

            $connection = $candidate;
            foreach ($entities as $entity) {
                $this->addTables($tables, $entityManager, $entity);
            }
        }

        // the connection of an entity manager not connected yet when the statement runs is looked for again next time
        if ($connection instanceof Connection) {
            $this->tables[$driverConnection] = [$version, $connection, $tables];
        }

        return [$connection, $tables];
    }

    /**
     * @param array<string, array{EntityManagerInterface, list<ClassMetadata<object>>}> $tables
     */
    private function addTables(array &$tables, EntityManagerInterface $entityManager, string $entity): void
    {
        if (!class_exists($entity) || $entityManager->getMetadataFactory()->isTransient($entity)) {
            return;
        }

        $meta = $entityManager->getClassMetadata($entity);
        if ($meta->isMappedSuperclass || $meta->isEmbeddedClass) {
            return;
        }

        $names = [SqlStatement::normalize($meta->getTableName())];
        $schema = $meta->getSchemaName();
        if (null !== $schema && '' !== $schema) {
            $names[] = SqlStatement::normalize($schema.'.'.$meta->getTableName());
        }

        // the tables of the parents of a class table inheritance hold rows of the entity too
        if ($meta->isInheritanceTypeJoined()) {
            foreach ($meta->parentClasses as $parent) {
                $names[] = SqlStatement::normalize($entityManager->getClassMetadata($parent)->getTableName());
            }
        }

        foreach (array_unique($names) as $name) {
            $tables[$name] ??= [$entityManager, []];
            if ($tables[$name][0] !== $entityManager) {
                // the table is mapped by two entity managers of the same connection: the first one tells the entries
                continue;
            }

            // the entity mapping the table first, then the subclasses of a single table inheritance
            if ($meta->rootEntityName === $meta->name) {
                array_unshift($tables[$name][1], $meta);
            } else {
                $tables[$name][1][] = $meta;
            }
        }
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan

        return $configuration;
    }
}
