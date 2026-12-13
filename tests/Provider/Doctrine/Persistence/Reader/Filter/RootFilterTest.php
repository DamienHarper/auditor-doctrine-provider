<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RootFilterTest extends TestCase
{
    #[DataProvider('provideSqlComparesRowValuesCases')]
    public function testSqlComparesRowValues(AbstractPlatform $platform, string $serverVersion = '3.46.1'): void
    {
        $query = new Query('post_audit', $this->connection($platform, $serverVersion), 'UTC')->setRootIndexTable('audit_root');
        $filter = new RootFilter('App\Author', 7, ['author']);

        $this->assertSame(Query::ROOT, $filter->getName());
        $this->assertSame('7', $filter->getRootId());

        $data = $filter->getSQLForQuery($query);
        $this->assertMatchesRegularExpression(
            '/^\(at\.object_id, at\.transaction_id\) IN \(SELECT r\.object_id, r\.transaction_id FROM audit_root r WHERE r\.root_class = :(root_\w+)_class AND r\.root_id = :\1_id AND r\.audit_table = :\1_table AND r\.root_path IN \(:\1_paths\)\)$/',
            $data['sql'],
        );
        $this->assertSame(['App\Author', '7', 'post_audit', ['author']], array_values($data['params']));

        $this->assertRootPathSql($filter->getRootPathSQL($query)['sql']);
    }

    /**
     * @return iterable<string, array{0: AbstractPlatform, 1?: string}>
     */
    public static function provideSqlComparesRowValuesCases(): iterable
    {
        yield 'SQLite' => [new SQLitePlatform()];

        yield 'SQLite 3.15' => [new SQLitePlatform(), '3.15.0'];

        yield 'MySQL' => [new MySQLPlatform()];

        yield 'MariaDB' => [new MariaDBPlatform()];

        yield 'PostgreSQL' => [new PostgreSQLPlatform()];
    }

    #[DataProvider('provideSqlFallsBackToExistsElsewhereCases')]
    public function testSqlFallsBackToExistsElsewhere(AbstractPlatform $platform, string $serverVersion): void
    {
        $query = new Query('post_audit', $this->connection($platform, $serverVersion), 'UTC')->setRootIndexTable('audit_root');
        $filter = new RootFilter('App\Author', 7);

        $data = $filter->getSQLForQuery($query);
        $this->assertMatchesRegularExpression(
            '/^EXISTS \(SELECT 1 FROM audit_root r WHERE r\.root_class = :(root_\w+)_class AND r\.root_id = :\1_id AND r\.audit_table = :\1_table AND r\.object_id = at\.object_id AND r\.transaction_id = at\.transaction_id\)$/',
            $data['sql'],
        );
        $this->assertSame(['App\Author', '7', 'post_audit'], array_values($data['params']));

        $this->assertRootPathSql($filter->getRootPathSQL($query)['sql']);
    }

    /**
     * @return iterable<string, array{AbstractPlatform, string}>
     */
    public static function provideSqlFallsBackToExistsElsewhereCases(): iterable
    {
        yield 'SQL Server' => [new SQLServerPlatform(), '16.0'];

        yield 'SQLite before 3.15' => [new SQLitePlatform(), '3.14.2'];
    }

    public function testTheRootIndexTableMustBeSet(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RootFilter('App\Author', 7)->getSQLForQuery(new Query('post_audit', $this->createStub(Connection::class), 'UTC'));
    }

    #[IgnoreDeprecations]
    public function testGetSqlNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RootFilter('App\Author', 7)->getSQL();
    }

    private function assertRootPathSql(string $sql): void
    {
        $this->assertMatchesRegularExpression(
            '/^\(SELECT MIN\(r\.root_path\) FROM audit_root r WHERE r\.root_class = :(root_path_\w+)_class AND r\.root_id = :\1_id AND r\.audit_table = :\1_table( AND r\.root_path IN \(:\1_paths\))? AND r\.object_id = at\.object_id AND r\.transaction_id = at\.transaction_id\)$/',
            $sql,
        );
    }

    private function connection(AbstractPlatform $platform, string $serverVersion): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getServerVersion')->willReturn($serverVersion);

        return $connection;
    }
}
