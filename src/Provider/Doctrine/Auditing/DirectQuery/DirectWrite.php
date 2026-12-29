<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorConnection;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * An UPDATE, DELETE, TRUNCATE or INSERT statement run outside of a flush on the table of audited entities.
 *
 * @internal
 */
final readonly class DirectWrite
{
    /**
     * @param string                      $sql              the statement, as run
     * @param Connection                  $connection       the connection of the entity manager running it
     * @param string                      $table            the audited table it writes to (lowercase, without quotes)
     * @param list<ClassMetadata<object>> $classes          the audited entities stored in the table (an entity and the
     *                                                      subclasses of a single table inheritance), the first one
     *                                                      mapping the table
     * @param null|string                 $unsupported      why the changes of the statement cannot be audited, null when
     *                                                      they can
     * @param null|AuditorDriver          $driver           the driver of the connection running it
     * @param null|string                 $runSql           the statement run in its place: an INSERT with a RETURNING clause
     *                                                      of the auditor, which reads the rows inserted
     * @param null|AuditorConnection      $driverConnection the connection of the driver running it
     */
    public function __construct(
        public SqlStatement $statement,
        public string $sql,
        public Connection $connection,
        public string $table,
        public EntityManagerInterface $entityManager,
        public array $classes,
        public ?string $unsupported,
        public ?AuditorDriver $driver = null,
        public ?string $runSql = null,
        public ?AuditorConnection $driverConnection = null,
    ) {}

    /**
     * Names of the audited entities stored in the table.
     *
     * @return list<class-string>
     */
    public function entityNames(): array
    {
        return array_map(static fn (ClassMetadata $meta): string => $meta->getName(), $this->classes);
    }
}
