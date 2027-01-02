<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Reader\ValueSide;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter\FieldValueFilterTest;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Restricts a query to the audit entries (schema v2) that changed a field from or to a value.
 *
 * The old or new value of the field in the `changes` of the diff is read as text and compared with the value as JSON
 * writes it: 42 and "42" match the number 42 and the string "42", true matches the boolean true and the number 1 (the
 * raw value of a boolean column), false the boolean false and 0. A value labelled with #[DiffLabel]
 * (`{"value": …, "label": …}`) is compared with its raw value, a to-one association (`{"id": …, "class": …}`) with the
 * id of the object. A masked field only matches its masked value.
 *
 * The audit table must have the schema v2 structure; requires native JSON support (see
 * JsonPlatformHelper::isJsonSearchSupported()).
 *
 * @see FieldValueFilterTest
 */
final readonly class FieldValueFilter implements PlatformAwareFilterInterface
{
    /**
     * A field name without double quotes nor backslashes: a member of the JSON path between double quotes (a dotted
     * name stays one member), or a key bound as a parameter on PostgreSQL.
     */
    private const string FIELD_PATTERN = '/^[^"\\\]+$/u';

    /**
     * Where the compared value can be: the value itself, the raw value of a labelled value, the id of an association.
     */
    private const array MEMBERS = [null, 'value', 'id'];

    /**
     * @throws InvalidArgumentException if the field name is empty or holds double quotes or backslashes, or the value is NAN or INF
     */
    public function __construct(
        private string $field,
        private bool|float|int|string $value,
        private ValueSide $side = ValueSide::New,
    ) {
        if (1 !== preg_match(self::FIELD_PATTERN, $field)) {
            throw new InvalidArgumentException(\sprintf('Invalid field name "%s": it cannot be empty nor hold double quotes or backslashes.', $field));
        }

        if (\is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('The value of a field cannot be NAN nor INF.');
        }
    }

    public function getName(): string
    {
        return Query::DIFFS;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getValue(): bool|float|int|string
    {
        return $this->value;
    }

    public function getSide(): ValueSide
    {
        return $this->side;
    }

    /**
     * @throws InvalidArgumentException Always throws as this filter requires a connection
     */
    #[\Deprecated(message: 'Use getSQLWithConnection() instead')]
    public function getSQL(): array
    {
        throw new InvalidArgumentException('FieldValueFilter requires a database connection. Use getSQLWithConnection() instead.');
    }

    /**
     * @throws InvalidArgumentException If the database platform has no native JSON support
     */
    public function getSQLWithConnection(Connection $connection): array
    {
        if (!JsonPlatformHelper::isJsonSearchSupported($connection)) {
            throw new InvalidArgumentException(\sprintf('Filtering on the value of a field requires native JSON support, which this %s version lacks.', JsonPlatformHelper::getPlatformName($connection)));
        }

        $platform = $connection->getDatabasePlatform();
        // the field name is a member between double quotes: a dotted name stays whole;
        // MariaDB matches the keys of a text column as they are written, escaped by json_encode() (non-ASCII letters)
        $field = $platform instanceof MariaDBPlatform ? json_encode($this->field, JSON_THROW_ON_ERROR) : '"'.$this->field.'"';

        // several filters can share a query: the names of the parameters hold the field, the side and the value
        $param = 'field_value_'.hash('xxh32', $this->field."\0".$this->side->value."\0".get_debug_type($this->value)."\0".$this->text());
        $params = [$param => $this->text()];
        // a boolean is also matched as the number its column stores (0 or 1): the raw old value of some providers
        $compared = \is_bool($this->value) ? \sprintf('IN (:%1$s, :%1$s_raw)', $param) : '= :'.$param;
        if (\is_bool($this->value)) {
            $params[$param.'_raw'] = $this->value ? '1' : '0';
        }

        $texts = [];
        foreach (self::MEMBERS as $index => $member) {
            $keys = ['changes', $this->field, $this->side->value];
            if (null !== $member) {
                $keys[] = $member;
            }

            if ($platform instanceof PostgreSQLPlatform) {
                // the keys are bound as text: an embeddable field name holds dots, which a path string would split
                $names = [];
                foreach ($keys as $position => $key) {
                    $name = \sprintf('%s_k%d_%d', $param, $index, $position);
                    $params[$name] = $key;
                    $names[] = \sprintf('CAST(:%s AS TEXT)', $name);
                }

                $texts[] = \sprintf('(CAST(diffs AS jsonb) #>> ARRAY[%s])', implode(', ', $names));

                continue;
            }

            $path = \sprintf('%s_p%d', $param, $index);
            $params[$path] = '$.changes.'.$field.'.'.$this->side->value.(null === $member ? '' : '.'.$member);
            $texts[] = match (true) {
                $platform instanceof AbstractMySQLPlatform => \sprintf("(CASE JSON_TYPE(JSON_EXTRACT(diffs, :%1\$s)) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(diffs, :%1\$s)) END)", $path),
                // json_extract() gives 1 and 0 for the booleans
                $platform instanceof SQLitePlatform => \sprintf("(CASE json_type(diffs, :%1\$s) WHEN 'true' THEN 'true' WHEN 'false' THEN 'false' ELSE CAST(json_extract(diffs, :%1\$s) AS TEXT) END)", $path),
                default => throw new InvalidArgumentException(\sprintf('Filtering on the value of a field is not supported on %s.', JsonPlatformHelper::getPlatformName($connection))),
            };
        }

        // an association to an entity whose identifier is not "id" is summarized under the name of its identifier,
        // given by "pkName" ({"uuid": …, "pkName": "uuid"}; "a-b" for a composite key)
        $base = \sprintf('%s_p0', $param);
        $texts[] = match (true) {
            $platform instanceof PostgreSQLPlatform => \sprintf(
                "((CAST(diffs AS jsonb) #> ARRAY[%1\$s]) ->> ((CAST(diffs AS jsonb) #> ARRAY[%1\$s]) ->> 'pkName'))",
                implode(', ', \array_map(static fn (int $position): string => \sprintf('CAST(:%s_k0_%d AS TEXT)', $param, $position), [0, 1, 2])),
            ),
            $platform instanceof AbstractMySQLPlatform => \sprintf("JSON_UNQUOTE(JSON_EXTRACT(diffs, CONCAT(:%1\$s, '.', JSON_QUOTE(JSON_UNQUOTE(JSON_EXTRACT(diffs, CONCAT(:%1\$s, '.pkName')))))))", $base),
            default => \sprintf("CAST(json_extract(diffs, :%1\$s || '.\"' || json_extract(diffs, :%1\$s || '.pkName') || '\"') AS TEXT)", $base),
        };

        $sql = \sprintf(
            '(schema_version >= 2 AND (%s))',
            implode(' OR ', \array_map(static fn (string $text): string => $text.' '.$compared, $texts)),
        );

        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * The value as JSON writes it, without the quotes of a string.
     */
    private function text(): string
    {
        return match (true) {
            \is_bool($this->value) => $this->value ? 'true' : 'false',
            \is_float($this->value) => json_encode($this->value, JSON_THROW_ON_ERROR),
            default => (string) $this->value,
        };
    }
}
