<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter\JsonFilterTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Restricts a query to the audit entries whose JSON column holds a given scalar value at a path.
 *
 * The value at the path is read as text with the JSON functions of the database (JSON_EXTRACT on MySQL and MariaDB,
 * #>> on PostgreSQL, json_extract on SQLite) and compared with the value as JSON writes it: a number as its JSON text,
 * a boolean as "true" or "false". So 42 and "42" both match the number 42 and the string "42". A missing key, a JSON
 * null and a null column only match IS NULL. The keys of the path address the members of objects (a key of digits reads
 * an element of an array on PostgreSQL only). When the database has no JSON support, the filter falls back to LIKE
 * patterns on the raw JSON text with a warning, or throws in strict mode.
 *
 * Supported operators: =, !=, <>, LIKE, NOT LIKE, IN, NOT IN, IS NULL, IS NOT NULL
 *
 * @example
 * new JsonFilter('extra_data', 'department', 'IT')
 * new JsonFilter('extra_data', 'user.role', 'admin')           // nested key
 * new JsonFilter('extra_data', 'department', 'IT%', 'LIKE')
 * new JsonFilter('extra_data', 'status', ['active', 'pending'], 'IN')
 * new JsonFilter('extra_data', 'department', 'IT', '=', true)  // throws when the database has no JSON support
 *
 * @see JsonFilterTest
 */
final readonly class JsonFilter implements PlatformAwareFilterInterface
{
    private const array VALID_OPERATORS = ['=', '!=', '<>', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'];

    private const array NULL_OPERATORS = ['IS NULL', 'IS NOT NULL'];

    private const array LIST_OPERATORS = ['IN', 'NOT IN'];

    private const string COLUMN_PATTERN = '/^[A-Za-z_]\w*$/';

    private const string MYSQL = 'mysql';

    private const string MARIADB = 'mariadb';

    private const string POSTGRESQL = 'postgresql';

    private const string SQLITE = 'sqlite';

    private string $operator;

    /**
     * Keys of the path, from the outermost.
     *
     * @var non-empty-list<non-empty-string>
     */
    private array $keys;

    /**
     * @param string $column   JSON column name (e.g. 'extra_data')
     * @param string $path     key of the value, nested keys separated by dots (e.g. 'department' or 'user.role')
     * @param mixed  $value    scalar to compare with, a list of scalars for IN and NOT IN, ignored by IS NULL and IS
     *                         NOT NULL
     * @param string $operator comparison operator
     * @param bool   $strict   throw when the database has no JSON support, instead of falling back to LIKE patterns
     *
     * @throws InvalidArgumentException if the column, the path, the operator or the value is not valid
     */
    public function __construct(
        private string $column,
        private string $path,
        private mixed $value = null,
        string $operator = '=',
        private bool $strict = false,
    ) {
        if (1 !== preg_match(self::COLUMN_PATTERN, $this->column)) {
            throw new InvalidArgumentException(\sprintf('Invalid column name "%s".', $this->column));
        }

        $keys = explode('.', $this->path);
        foreach ($keys as $key) {
            if ('' === $key || str_contains($key, '"') || str_contains($key, '\\')) {
                throw new InvalidArgumentException(\sprintf('Invalid JSON path "%s": keys separated by dots, without double quotes nor backslashes.', $this->path));
            }
        }

        /** @var non-empty-list<non-empty-string> $keys */
        $this->keys = $keys;

        $this->operator = mb_strtoupper(mb_trim($operator));
        if (!\in_array($this->operator, self::VALID_OPERATORS, true)) {
            throw new InvalidArgumentException(\sprintf(
                'Invalid operator "%s". Allowed operators: %s',
                $operator,
                implode(', ', self::VALID_OPERATORS)
            ));
        }

        if (\in_array($this->operator, self::NULL_OPERATORS, true)) {
            return;
        }

        if (\in_array($this->operator, self::LIST_OPERATORS, true)) {
            if (!\is_array($this->value) || [] === $this->value) {
                throw new InvalidArgumentException(\sprintf('Operator "%s" requires a non-empty array value.', $operator));
            }

            foreach ($this->value as $item) {
                $this->text($item, $operator);
            }

            return;
        }

        if (\is_array($this->value)) {
            throw new InvalidArgumentException(\sprintf(
                'Operator "%s" does not accept array values. Use IN or NOT IN instead.',
                $operator
            ));
        }

        $this->text($this->value, $operator);
    }

    public function getName(): string
    {
        return 'json';
    }

    /**
     * @throws InvalidArgumentException always: the SQL depends on the database of the query
     */
    #[\Deprecated(message: 'Use getSQLWithConnection() instead')]
    public function getSQL(): array
    {
        throw new InvalidArgumentException(
            'JsonFilter requires a database connection. Use getSQLWithConnection() instead.'
        );
    }

    /**
     * @throws InvalidArgumentException in strict mode, if the database has no JSON support
     */
    public function getSQLWithConnection(Connection $connection): array
    {
        $platform = $this->platform($connection);
        if (null === $platform || !JsonPlatformHelper::isJsonSearchSupported($connection)) {
            return $this->unsupported($connection);
        }

        [$text, $params] = $this->textSql($platform);

        return match ($this->operator) {
            // the text is null when the column is
            'IS NULL' => ['sql' => \sprintf('%s IS NULL', $text), 'params' => $params],
            'IS NOT NULL' => ['sql' => \sprintf('%s IS NOT NULL', $text), 'params' => $params],
            default => [
                'sql' => \sprintf(\in_array($this->operator, self::LIST_OPERATORS, true) ? '%s %s (:json_value)' : '%s %s :json_value', $text, $this->operator),
                'params' => [...$params, 'json_value' => $this->comparedValue()],
            ],
        };
    }

    private function platform(Connection $connection): ?string
    {
        $platform = $connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof MariaDBPlatform => self::MARIADB,
            $platform instanceof MySQLPlatform => self::MYSQL,
            $platform instanceof PostgreSQLPlatform => self::POSTGRESQL,
            $platform instanceof SQLitePlatform => self::SQLITE,
            default => null,
        };
    }

    /**
     * SQL of the value at the path as text (null for a missing key or a JSON null), and its parameters.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function textSql(string $platform): array
    {
        if (self::POSTGRESQL === $platform) {
            $params = [];
            $keys = [];
            foreach ($this->keys as $i => $key) {
                $params['json_path_'.$i] = $key;
                $keys[] = \sprintf('CAST(:json_path_%d AS TEXT)', $i);
            }

            // the keys are bound one by one: no array literal to escape
            return [\sprintf('(CAST(%s AS jsonb) #>> ARRAY[%s])', $this->column, implode(', ', $keys)), $params];
        }

        // MariaDB matches the keys of a text column as they are written: escaped by json_encode() (slashes, non-ASCII
        // characters)
        $quote = self::MARIADB === $platform
            ? static fn (string $key): string => json_encode($key, JSON_THROW_ON_ERROR)
            : static fn (string $key): string => '"'.$key.'"';
        $params = ['json_path' => '$'.implode('', array_map(static fn (string $key): string => '.'.$quote($key), $this->keys))];

        if (self::SQLITE === $platform) {
            // json_extract() returns typed values: booleans as 1 and 0, numbers as numbers
            return [\sprintf(
                "(CASE json_type(%1\$s, :json_path) WHEN 'true' THEN 'true' WHEN 'false' THEN 'false' ELSE CAST(json_extract(%1\$s, :json_path) AS TEXT) END)",
                $this->column,
            ), $params];
        }

        // MySQL and MariaDB: JSON_UNQUOTE() turns a JSON null into the text "null"
        return [\sprintf(
            "(CASE JSON_TYPE(JSON_EXTRACT(%1\$s, :json_path)) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(%1\$s, :json_path)) END)",
            $this->column,
        ), $params];
    }

    /**
     * @return list<string>|string
     */
    private function comparedValue(): array|string
    {
        if (\is_array($this->value)) {
            return array_values(array_map(fn (mixed $item): string => $this->text($item, $this->operator), $this->value));
        }

        return $this->text($this->value, $this->operator);
    }

    /**
     * @return array{sql: string, params: array<string, string>}
     *
     * @throws InvalidArgumentException in strict mode
     */
    private function unsupported(Connection $connection): array
    {
        $minVersions = JsonPlatformHelper::getMinimumVersions();
        $message = \sprintf(
            'JSON search is not supported on this %s version. Minimum required versions: MySQL %s, MariaDB %s, PostgreSQL %s, SQLite %s.',
            JsonPlatformHelper::getPlatformName($connection),
            $minVersions['mysql'],
            $minVersions['mariadb'],
            $minVersions['postgresql'],
            $minVersions['sqlite']
        );

        if ($this->strict) {
            throw new InvalidArgumentException($message.' Strict mode is enabled, fallback to LIKE is disabled.');
        }

        trigger_error($message.' Falling back to LIKE pattern matching which may produce inaccurate results.', E_USER_WARNING);

        return $this->fallbackSql();
    }

    /**
     * LIKE patterns on the raw JSON text, for the databases without JSON support: they look for the last key of the
     * path anywhere in the document, and suppose the JSON written by the provider (json_encode(), no spaces). Like the
     * native SQL, a missing key or a JSON null only matches IS NULL; but a JSON null under the same last key anywhere
     * in the document leaves the row out of the negative operators.
     *
     * @return array{sql: string, params: array<string, string>}
     */
    private function fallbackSql(): array
    {
        // the key and the values as the provider writes them: json_encode() escapes the slashes and the non-ASCII
        // characters
        $key = $this->escapeLike(json_encode($this->keys[\count($this->keys) - 1], JSON_THROW_ON_ERROR)).':';
        $like = \sprintf("%s LIKE :%%s ESCAPE '!'", $this->column);
        $notLike = \sprintf("%s NOT LIKE :%%s ESCAPE '!'", $this->column);

        // the key holds a value that is not null: the negative operators match nothing else, like the native SQL
        $present = \sprintf('%s AND %s', \sprintf($like, 'json_key'), \sprintf($notLike, 'json_null'));
        $presentParams = ['json_key' => '%'.$key.'%', 'json_null' => '%'.$key.'null%'];

        if ('IS NULL' === $this->operator) {
            return ['sql' => \sprintf('(%s IS NULL OR %s OR %s)', $this->column, \sprintf($notLike, 'json_key'), \sprintf($like, 'json_null')), 'params' => $presentParams];
        }

        if ('IS NOT NULL' === $this->operator) {
            return ['sql' => '('.$present.')', 'params' => $presentParams];
        }

        if (\in_array($this->operator, ['LIKE', 'NOT LIKE'], true)) {
            // the pattern of the caller as a string value of the key, its % and _ kept as wildcards
            $pattern = str_replace('!', '!!', mb_substr(json_encode($this->text($this->value, $this->operator), JSON_THROW_ON_ERROR), 1, -1));
            $params = ['json_like' => '%'.$key.'"'.$pattern.'"%'];

            return 'LIKE' === $this->operator
                ? ['sql' => \sprintf($like, 'json_like'), 'params' => $params]
                : ['sql' => \sprintf('(%s AND %s)', $present, \sprintf($notLike, 'json_like')), 'params' => [...$params, ...$presentParams]];
        }

        $positive = \in_array($this->operator, ['=', 'IN'], true);
        $sqls = [];
        $params = [];
        foreach (\is_array($this->value) ? array_values($this->value) : [$this->value] as $i => $item) {
            $params['json_like_'.$i] = '%'.$key.$this->escapeLike(json_encode($this->scalar($item), JSON_THROW_ON_ERROR)).'%';
            $sqls[] = \sprintf($positive ? $like : $notLike, 'json_like_'.$i);
        }

        return $positive
            ? ['sql' => '('.implode(' OR ', $sqls).')', 'params' => $params]
            : ['sql' => '('.$present.' AND '.implode(' AND ', $sqls).')', 'params' => [...$params, ...$presentParams]];
    }

    /**
     * Text of a value as the JSON functions read it: a boolean as "true" or "false", a number as its JSON text.
     *
     * @throws InvalidArgumentException if the value is not a scalar nor a Stringable
     */
    private function text(mixed $value, string $operator): string
    {
        $value = $this->scalar($value, $operator);

        // booleans and numbers as the provider writes them: true, false, 1.0 written 1
        return \is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * @throws InvalidArgumentException if the value is not a scalar nor a Stringable
     */
    private function scalar(mixed $value, string $operator = ''): bool|float|int|string
    {
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (\is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException(\sprintf('Operator "%s" requires finite numbers.', $operator));
        }

        if (!\is_scalar($value)) {
            throw new InvalidArgumentException(\sprintf(
                'Operator "%s" requires a scalar or Stringable value, %s given. Use IS NULL or IS NOT NULL to look for null values.',
                $operator,
                get_debug_type($value)
            ));
        }

        return $value;
    }

    private function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }
}
