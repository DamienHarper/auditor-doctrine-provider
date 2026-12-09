<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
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
final class JsonFilterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    /**
     * Extra data of the authors created by createAuthors(), by name.
     */
    private const array EXTRA_DATA = [
        'it' => ['department' => 'IT', 'level' => 3, 'admin' => true, 'user' => ['role' => 'admin'], 'ratio' => 1.5, 'path' => 'a/b', 'name' => 'Émile', 'note' => null, 'tags' => ['a', 'b'], 'codes' => ['7' => 'x'], 'clé/1' => 'v'],
        'sales' => ['department' => 'Sales', 'level' => '3', 'admin' => false, 'user' => ['role' => 'user'], 'note' => 'x'],
        'percent' => ['department' => 'I%'],
        'thirty' => ['level' => 30],
        'none' => null,
    ];

    /**
     * Names of the authors created by createAuthors(), by id: the blog schema has authors of its own.
     *
     * @var array<string, string>
     */
    private array $names = [];

    public function testNameIsAlwaysJson(): void
    {
        $this->assertSame(Query::JSON, new JsonFilter('extra_data', 'department', 'IT')->getName());
    }

    #[IgnoreDeprecations]
    public function testGetSqlNeedsTheConnection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a database connection');

        new JsonFilter('extra_data', 'department', 'IT')->getSQL();
    }

    #[DataProvider('provideInvalidArgumentsCases')]
    public function testInvalidArguments(string $column, string $path, mixed $value, string $operator = '='): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JsonFilter($column, $path, $value, $operator);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: mixed, 3?: string}>
     */
    public static function provideInvalidArgumentsCases(): iterable
    {
        yield 'column with SQL' => ['extra_data OR 1 = 1', 'department', 'IT'];

        yield 'empty column' => ['', 'department', 'IT'];

        yield 'empty path' => ['extra_data', '', 'IT'];

        yield 'empty key' => ['extra_data', 'user..role', 'admin'];

        yield 'double quote in a key' => ['extra_data', 'de"pt', 'IT'];

        yield 'backslash in a key' => ['extra_data', 'de\pt', 'IT'];

        yield 'unknown operator' => ['extra_data', 'department', 'IT', 'BETWEEN'];

        yield 'IN without array' => ['extra_data', 'department', 'IT', 'IN'];

        yield 'bracket in a key' => ['extra_data', 'tags[0]', 'a'];

        yield 'closing bracket in a key' => ['extra_data', 'tags]', 'a'];

        yield 'column with two dots' => ['a.b.extra_data', 'department', 'IT'];

        yield 'IN with an array item' => ['extra_data', 'department', [['IT']], 'IN'];

        yield 'array with =' => ['extra_data', 'department', ['IT']];

        yield 'object with !=' => ['extra_data', 'department', new \stdClass(), '!='];

        yield 'infinite number' => ['extra_data', 'level', INF];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideDeprecatedValuesMatchAsInSqlCases')]
    #[IgnoreDeprecations]
    public function testDeprecatedValuesMatchAsInSql(\Closure $filter, string $deprecation, array $expected): void
    {
        $this->createAuthors();

        $this->expectUserDeprecationMessage($deprecation);

        $this->assertSame($expected, $this->matching($filter()));
    }

    /**
     * @return iterable<string, array{0: \Closure(): JsonFilter, 1: string, 2: list<string>}>
     */
    public static function provideDeprecatedValuesMatchAsInSqlCases(): iterable
    {
        $null = static fn (string $operator): string => \sprintf('Since damienharper/auditor-doctrine-provider 2.1: a null value with the "%s" operator of JsonFilter is deprecated and will throw an exception in 3.0; it matches nothing. Use IS NULL or IS NOT NULL instead.', $operator);
        $nullItems = static fn (string $operator): string => \sprintf('Since damienharper/auditor-doctrine-provider 2.1: null items in the list of the "%s" operator of JsonFilter are deprecated and will throw an exception in 3.0; they match nothing. Use IS NULL to look for null values.', $operator);
        $empty = static fn (string $operator): string => \sprintf('Since damienharper/auditor-doctrine-provider 2.1: an empty list with the "%s" operator of JsonFilter is deprecated and will throw an exception in 3.0; it matches nothing.', $operator);

        yield 'null with =' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'note'), $null('='), []];

        yield 'null with !=' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'note', null, '!='), $null('!='), []];

        yield 'null with LIKE' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'note', null, 'like'), $null('LIKE'), []];

        yield 'null item with IN' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'department', ['IT', null], 'IN'), $nullItems('IN'), ['it']];

        yield 'only null items with IN' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'note', [null], 'IN'), $nullItems('IN'), []];

        yield 'null item with NOT IN' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'department', ['IT', null], 'NOT IN'), $nullItems('NOT IN'), []];

        yield 'empty list with IN' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'department', [], 'IN'), $empty('IN'), []];

        yield 'empty list with NOT IN' => [static fn (): JsonFilter => new JsonFilter('extra_data', 'department', [], 'NOT IN'), $empty('NOT IN'), []];
    }

    public function testAColumnQualifiedByAnAlias(): void
    {
        $this->assertSame(
            "(CASE json_type(at.extra_data, :json_path) WHEN 'true' THEN 'true' WHEN 'false' THEN 'false' ELSE CAST(json_extract(at.extra_data, :json_path) AS TEXT) END) = :json_value",
            new JsonFilter('at.extra_data', 'department', 'IT')->getSQLWithConnection($this->stubConnection(new SQLitePlatform(), '3.45.1'))['sql'],
        );
    }

    public function testAnArrayNeedsIn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use IN or NOT IN instead.');

        new JsonFilter('extra_data', 'department', ['IT'], 'LIKE');
    }

    public function testOperatorsAreCaseAndSpaceInsensitive(): void
    {
        $this->createAuthors();

        $this->assertSame(['sales'], $this->matching(new JsonFilter('extra_data', 'department', ['Sales'], ' in ')));
        $this->assertSame(['it', 'percent', 'sales'], $this->matching(new JsonFilter('extra_data', 'department', null, 'is not null')));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideMatchesCases')]
    public function testMatches(JsonFilter $filter, array $expected): void
    {
        $this->createAuthors();

        $this->assertSame($expected, $this->matching($filter));
    }

    /**
     * @return iterable<string, array{0: JsonFilter, 1: list<string>}>
     */
    public static function provideMatchesCases(): iterable
    {
        yield '= string' => [new JsonFilter('extra_data', 'department', 'IT'), ['it']];

        yield '= wildcard taken literally' => [new JsonFilter('extra_data', 'department', 'I%'), ['percent']];

        yield '= number matches the number and the string' => [new JsonFilter('extra_data', 'level', 3), ['it', 'sales']];

        yield '!= number' => [new JsonFilter('extra_data', 'level', 3, '!='), ['thirty']];

        yield '= numeric string matches the number and the string' => [new JsonFilter('extra_data', 'level', '3'), ['it', 'sales']];

        yield '= float' => [new JsonFilter('extra_data', 'ratio', 1.5), ['it']];

        yield '= true' => [new JsonFilter('extra_data', 'admin', true), ['it']];

        yield '= false' => [new JsonFilter('extra_data', 'admin', false), ['sales']];

        yield '= nested key' => [new JsonFilter('extra_data', 'user.role', 'admin'), ['it']];

        yield '= with a slash' => [new JsonFilter('extra_data', 'path', 'a/b'), ['it']];

        yield '= with an accent' => [new JsonFilter('extra_data', 'name', 'Émile'), ['it']];

        yield '= Stringable' => [new JsonFilter('extra_data', 'department', new class implements \Stringable {
            public function __toString(): string
            {
                return 'Sales';
            }
        }), ['sales']];

        yield '= on a JSON null' => [new JsonFilter('extra_data', 'note', 'null'), []];

        yield '!= leaves out the missing keys' => [new JsonFilter('extra_data', 'department', 'IT', '!='), ['percent', 'sales']];

        yield '<>' => [new JsonFilter('extra_data', 'admin', true, '<>'), ['sales']];

        yield 'LIKE' => [new JsonFilter('extra_data', 'department', 'I%', 'LIKE'), ['it', 'percent']];

        yield 'NOT LIKE' => [new JsonFilter('extra_data', 'department', 'I%', 'NOT LIKE'), ['sales']];

        yield 'NOT LIKE leaves out the missing keys' => [new JsonFilter('extra_data', 'path', 'z%', 'NOT LIKE'), ['it']];

        yield '!= leaves out the missing keys and the JSON nulls' => [new JsonFilter('extra_data', 'note', 'y', '!='), ['sales']];

        yield 'NOT IN leaves out the missing keys and the JSON nulls' => [new JsonFilter('extra_data', 'note', ['y'], 'NOT IN'), ['sales']];

        yield 'NOT LIKE leaves out the JSON nulls' => [new JsonFilter('extra_data', 'note', 'y%', 'NOT LIKE'), ['sales']];

        yield 'key with a slash and an accent' => [new JsonFilter('extra_data', 'clé/1', 'w', '!='), ['it']];

        yield 'LIKE with a slash' => [new JsonFilter('extra_data', 'path', 'a/%', 'LIKE'), ['it']];

        yield 'LIKE with an accent' => [new JsonFilter('extra_data', 'name', 'É%', 'LIKE'), ['it']];

        yield 'IN' => [new JsonFilter('extra_data', 'department', ['IT', 'Sales'], 'IN'), ['it', 'sales']];

        yield 'IN with keys' => [new JsonFilter('extra_data', 'user.role', ['a' => 'user', 'b' => 'guest'], 'IN'), ['sales']];

        yield 'NOT IN' => [new JsonFilter('extra_data', 'department', ['IT'], 'NOT IN'), ['percent', 'sales']];

        yield 'IS NULL: JSON null, missing key, null column' => [new JsonFilter('extra_data', 'note', operator: 'IS NULL'), ['it', 'none', 'percent', 'thirty']];

        yield 'IS NOT NULL' => [new JsonFilter('extra_data', 'note', operator: 'IS NOT NULL'), ['sales']];

        yield 'IS NOT NULL of a nested key' => [new JsonFilter('extra_data', 'user.role', operator: 'IS NOT NULL'), ['it', 'sales']];
    }

    public function testKeysOfDigits(): void
    {
        $this->createAuthors();

        // a member of an object everywhere
        $this->assertSame(['it'], $this->matching(new JsonFilter('extra_data', 'codes.7', 'x')));

        // an element of an array on PostgreSQL only
        $this->assertSame($this->connection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? ['it'] : [], $this->matching(new JsonFilter('extra_data', 'tags.0', 'a')));
    }

    public function testSeveralFiltersOfAQuery(): void
    {
        $this->createAuthors();

        $this->assertSame(['it'], $this->matching(new JsonFilter('extra_data', 'level', 3), new JsonFilter('extra_data', 'admin', true)));
        $this->assertSame([], $this->matching(new JsonFilter('extra_data', 'department', 'IT'), new JsonFilter('extra_data', 'department', 'Sales')));
    }

    public function testReadScope(): void
    {
        $this->createAuthors();
        $this->provider->getConfiguration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new JsonFilter('extra_data', 'department', 'Sales'));
        });

        $this->assertSame(['sales'], $this->matching());
        $this->assertSame([], $this->matching(new JsonFilter('extra_data', 'department', 'IT')));
    }

    public function testPlatformSql(): void
    {
        $this->assertSame(
            ['sql' => '(CAST(extra_data AS jsonb) #>> ARRAY[CAST(:json_path_0 AS TEXT), CAST(:json_path_1 AS TEXT)]) = :json_value', 'params' => ['json_path_0' => 'user', 'json_path_1' => 'role', 'json_value' => 'admin']],
            new JsonFilter('extra_data', 'user.role', 'admin')->getSQLWithConnection($this->stubConnection(new PostgreSQLPlatform(), '15.4')),
        );

        $this->assertSame(
            ['sql' => "(CASE JSON_TYPE(JSON_EXTRACT(extra_data, :json_path)) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(extra_data, :json_path)) END) IN (:json_value)", 'params' => ['json_path' => '$."user"."cl\u00e9\/1"', 'json_value' => ['1', 'true']]],
            new JsonFilter('extra_data', 'user.clé/1', [1, true], 'IN')->getSQLWithConnection($this->stubConnection(new MariaDBPlatform(), '5.5.5-10.11.2-MariaDB')),
        );

        $this->assertSame(
            ['sql' => "(CASE json_type(extra_data, :json_path) WHEN 'true' THEN 'true' WHEN 'false' THEN 'false' ELSE CAST(json_extract(extra_data, :json_path) AS TEXT) END) IS NULL", 'params' => ['json_path' => '$."user"."clé/1"']],
            new JsonFilter('extra_data', 'user.clé/1', operator: 'IS NULL')->getSQLWithConnection($this->stubConnection(new SQLitePlatform(), '3.45.1')),
        );
    }

    /**
     * The LIKE patterns of a database without JSON support, run on the JSON text written by the provider.
     *
     * @param list<string> $expected
     */
    #[DataProvider('provideFallbackCases')]
    public function testFallback(JsonFilter $filter, array $expected): void
    {
        $platform = $this->connection()->getDatabasePlatform();
        if (!$platform instanceof SQLitePlatform && !$platform instanceof MariaDBPlatform) {
            $this->markTestSkipped('The JSON columns of MySQL and PostgreSQL do not keep the text written by the provider.');
        }

        $this->createAuthors();

        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $data = $filter->getSQLWithConnection($this->stubConnection(new SQLServerPlatform(), '16.0'));
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Falling back to LIKE pattern matching', $errors[0]);

        $matching = [];
        foreach ($this->connection()->fetchFirstColumn(\sprintf('SELECT object_id FROM author_audit WHERE %s', $data['sql']), $data['params']) as $id) {
            if (isset($this->names[$id])) {
                $matching[] = $this->names[$id];
            }
        }

        sort($matching);

        $this->assertSame($expected, $matching);
    }

    /**
     * @return iterable<string, array{0: JsonFilter, 1: list<string>}>
     */
    public static function provideFallbackCases(): iterable
    {
        yield '= string' => [new JsonFilter('extra_data', 'department', 'IT'), ['it']];

        yield '= wildcard taken literally' => [new JsonFilter('extra_data', 'department', 'I%'), ['percent']];

        yield '= number, typed, not a longer number' => [new JsonFilter('extra_data', 'level', 3), ['it']];

        yield '!= number, typed, not a longer number' => [new JsonFilter('extra_data', 'level', 3, '!='), ['sales', 'thirty']];

        yield 'IN with a number' => [new JsonFilter('extra_data', 'level', [30, 'x'], 'IN'), ['thirty']];

        yield '= wildcards and brackets taken literally' => [new JsonFilter('extra_data', 'department', 'I[%]'), []];

        yield '= true' => [new JsonFilter('extra_data', 'admin', true), ['it']];

        yield '= with a slash' => [new JsonFilter('extra_data', 'path', 'a/b'), ['it']];

        yield '= with an accent' => [new JsonFilter('extra_data', 'name', 'Émile'), ['it']];

        yield '!=' => [new JsonFilter('extra_data', 'department', 'IT', '!='), ['percent', 'sales']];

        yield 'LIKE, on the value of the key' => [new JsonFilter('extra_data', 'department', 'Sal%', 'LIKE'), ['sales']];

        yield 'LIKE, on the whole value' => [new JsonFilter('extra_data', 'department', 'Sal', 'LIKE'), []];

        yield 'LIKE, not on another key' => [new JsonFilter('extra_data', 'name', 'Sal%', 'LIKE'), []];

        yield 'NOT LIKE' => [new JsonFilter('extra_data', 'department', 'I%', 'NOT LIKE'), ['sales']];

        yield 'NOT LIKE leaves out the missing keys' => [new JsonFilter('extra_data', 'path', 'z%', 'NOT LIKE'), ['it']];

        yield '!= leaves out the missing keys and the JSON nulls' => [new JsonFilter('extra_data', 'note', 'y', '!='), ['sales']];

        yield 'NOT IN leaves out the missing keys and the JSON nulls' => [new JsonFilter('extra_data', 'note', ['y'], 'NOT IN'), ['sales']];

        yield 'NOT LIKE leaves out the JSON nulls' => [new JsonFilter('extra_data', 'note', 'y%', 'NOT LIKE'), ['sales']];

        yield 'key with a slash and an accent' => [new JsonFilter('extra_data', 'clé/1', 'w', '!='), ['it']];

        yield 'LIKE with a slash' => [new JsonFilter('extra_data', 'path', 'a/%', 'LIKE'), ['it']];

        yield 'LIKE with an accent' => [new JsonFilter('extra_data', 'name', 'É%', 'LIKE'), ['it']];

        yield 'IN' => [new JsonFilter('extra_data', 'department', ['IT', 'Sales'], 'IN'), ['it', 'sales']];

        yield 'NOT IN' => [new JsonFilter('extra_data', 'department', ['IT', 'I%'], 'NOT IN'), ['sales']];

        yield 'IS NULL' => [new JsonFilter('extra_data', 'note', operator: 'IS NULL'), ['it', 'none', 'percent', 'thirty']];

        yield 'IS NOT NULL' => [new JsonFilter('extra_data', 'note', operator: 'IS NOT NULL'), ['sales']];

        yield 'IS NOT NULL of a nested key, by its last key' => [new JsonFilter('extra_data', 'user.role', operator: 'IS NOT NULL'), ['it', 'sales']];
    }

    public function testTheFallbackEscapesTheBracketsOfSqlServer(): void
    {
        $data = @new JsonFilter('extra_data', 'code', 'a[1]', '!=')->getSQLWithConnection($this->stubConnection(new SQLServerPlatform(), '16.0'));
        $this->assertSame('%"code":"a![1]"%', $data['params']['json_like_0']);

        $data = @new JsonFilter('extra_data', 'code', 'a[%', 'LIKE')->getSQLWithConnection($this->stubConnection(new SQLServerPlatform(), '16.0'));
        $this->assertSame('%"code":"a![%"%', $data['params']['json_like']);

        // only there: other databases (Oracle) refuse the escape character before a character that is not special
        $data = @new JsonFilter('extra_data', 'code', 'a[1]', '!=')->getSQLWithConnection($this->stubConnection(new OraclePlatform(), '19.0'));
        $this->assertSame('%"code":"a[1]"%', $data['params']['json_like_0']);

        $data = @new JsonFilter('extra_data', 'code', 'a[%', 'LIKE')->getSQLWithConnection($this->stubConnection(new OraclePlatform(), '19.0'));
        $this->assertSame('%"code":"a[%"%', $data['params']['json_like']);
    }

    public function testStrictModeRefusesTheFallback(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Strict mode is enabled');

        new JsonFilter('extra_data', 'department', 'IT', '=', true)->getSQLWithConnection($this->stubConnection(new SQLServerPlatform(), '16.0'));
    }

    public function testAVersionWithoutJsonSupportFallsBack(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON search is not supported on this SQLite version.');

        new JsonFilter('extra_data', 'department', 'IT', '=', true)->getSQLWithConnection($this->stubConnection(new SQLitePlatform(), '3.37.2'));
    }

    public function testAnUnknownPlatformFallsBackWhenItsVersionCannotBeRead(): void
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('getAttribute')->willReturn(null);

        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new SQLServerPlatform());
        $connection->method('getNativeConnection')->willReturn($pdo);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Strict mode is enabled');

        new JsonFilter('extra_data', 'department', 'IT', '=', true)->getSQLWithConnection($connection);
    }

    private function stubConnection(object $platform, string $version): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('getNativeConnection')->willReturn(null);
        $connection->method('getServerVersion')->willReturn($version);

        return $connection;
    }

    private function connection(): Connection
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager()->getConnection();
    }

    private function createAuthors(): void
    {
        $extraData = null;
        $this->provider->getAuditor()->getConfiguration()->setExtraDataProvider(static function () use (&$extraData): ?array {
            return $extraData;
        });

        $entityManager = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
        foreach (self::EXTRA_DATA as $name => $data) {
            // the extra data is read once per flush
            $extraData = $data;
            $author = new Author();
            $author->setFullname($name)->setEmail($name.'@example.com');
            $entityManager->persist($author);
            $entityManager->flush();
            $this->names[(string) $author->getId()] = $name;
        }
    }

    /**
     * Names of the authors whose audit entry matches the filters, sorted.
     *
     * @return list<string>
     */
    private function matching(JsonFilter ...$filters): array
    {
        $query = new Reader($this->provider)->createQuery(Author::class, ['page_size' => null]);
        foreach ($filters as $filter) {
            $query->addFilter($filter);
        }

        $names = [];
        foreach ($query->execute() as $entry) {
            if (isset($this->names[$entry->objectId])) {
                $names[] = $this->names[$entry->objectId];
            }
        }

        sort($names);

        return $names;
    }
}
