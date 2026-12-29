<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery\SqlStatementTest;

/**
 * An UPDATE, DELETE, TRUNCATE or INSERT statement, read far enough to tell the table it writes to, the condition that
 * selects its rows and the parameters of that condition (the columns and rows of an INSERT).
 *
 * This is not a SQL parser: the statement is cut into tokens (words, quoted names, string literals, comments,
 * parameters, punctuation), and only the clauses at the top level of the statement are looked at. The statements
 * Doctrine generates from DQL, `UPDATE <table> SET … WHERE …` and `DELETE FROM <table> WHERE …`, and most statements
 * written by hand have that shape. The others (several tables, `UPDATE … FROM`, `DELETE … USING`, a CTE, several
 * statements, TRUNCATE) are recognized and marked unsupported, with the tables they mention, so that the caller can
 * tell whether they touch an audited table.
 *
 * @internal
 *
 * @see SqlStatementTest
 */
final readonly class SqlStatement
{
    public const string UPDATE = 'update';

    public const string DELETE = 'delete';

    public const string INSERT = 'insert';

    /** Words that end the table reference of an UPDATE or DELETE statement, and are no alias. */
    private const array CLAUSE_WORDS = [
        'SET', 'WHERE', 'USING', 'ORDER', 'LIMIT', 'RETURNING', 'FROM', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'CROSS',
        'NATURAL', 'FULL', 'OUTER', 'STRAIGHT_JOIN', 'INDEXED', 'NOT', 'PARTITION', 'USE', 'FORCE', 'IGNORE', 'WITH',
    ];

    /** Modifiers between the first keyword and the table (MySQL, MariaDB, PostgreSQL, SQLite). */
    private const array MODIFIERS = ['LOW_PRIORITY', 'IGNORE', 'QUICK', 'ONLY'];

    /** Words followed by a table name in the statements that are not supported. */
    private const array TABLE_WORDS = ['UPDATE', 'FROM', 'JOIN', 'INTO', 'USING', 'TABLE', 'DELETE', 'TRUNCATE'];

    private const int WORD = 1;

    private const int NAME = 2;

    private const int STRING = 3;

    private const int POSITIONAL = 4;

    private const int NAMED = 5;

    private const int PUNCTUATION = 6;

    private const int NUMBER = 7;

    /**
     * @param self::DELETE|self::INSERT|self::UPDATE $kind
     * @param null|string                            $table            table written to, lowercase, without quotes, with its schema;
     *                                                                 null when the statement is not read far enough to know it
     * @param list<string>                           $tables           the tables the statement may write to (same form): $table, or
     *                                                                 every table mentioned by an unsupported statement that may
     *                                                                 write to several
     * @param string                                 $tableSql         the table as written in the statement
     * @param null|string                            $alias            its alias, as written
     * @param null|string                            $where            the condition of the WHERE clause, as written; null without one
     * @param list<int|string>                       $whereParameters  the parameters of that condition and of $tail: positions
     *                                                                 (counted from 1 in the whole statement) or names
     * @param null|string                            $tail             ORDER BY and LIMIT clauses (MySQL, MariaDB, SQLite), as written
     * @param list<string>                           $assignedColumns  columns set by an UPDATE, lowercase, without quotes
     * @param null|string                            $unsupported      why the rows of the statement cannot be read again, null
     *                                                                 when they can
     * @param bool                                   $returning        whether the statement ends with a RETURNING clause
     * @param null|list<string>                      $insertedColumns  columns listed by an INSERT, lowercase, without quotes; null
     *                                                                 when it lists none (every column, in the order of the table)
     * @param null|int                               $insertedRows     rows of an INSERT … VALUES; null for an INSERT … SELECT
     * @param bool                                   $ignoresConflicts whether an INSERT skips the rows that conflict (MySQL and
     *                                                                 MariaDB IGNORE, SQLite OR IGNORE, ON CONFLICT DO NOTHING)
     * @param null|int                               $insertEnd        byte offset where an INSERT ends: after its last token, its
     *                                                                 final `;` and the comments after it left out
     */
    private function __construct(
        public string $kind,
        public ?string $table,
        public array $tables,
        public string $tableSql = '',
        public ?string $alias = null,
        public ?string $where = null,
        public array $whereParameters = [],
        public ?string $tail = null,
        public array $assignedColumns = [],
        public ?string $unsupported = null,
        public bool $returning = false,
        public ?array $insertedColumns = null,
        public ?int $insertedRows = null,
        public bool $ignoresConflicts = false,
        public ?int $insertEnd = null,
    ) {}

    /**
     * Whether $sql may be an UPDATE, DELETE, TRUNCATE, INSERT or REPLACE statement, looking at its first word only
     * (after spaces and comments): the cheap test run before parse() on every statement.
     */
    public static function mayWrite(string $sql): bool
    {
        // UPDATE, DELETE, TRUNCATE, INSERT, REPLACE, or a CTE (WITH … UPDATE / DELETE / INSERT); not DROP, RELEASE…
        return 1 === preg_match('~^(?:\s++|--[^\n]*+\n?|/\*.*?\*/)*+(?:UPDATE|DELETE|TRUNCATE|WITH|INSERT|REPLACE)\b~is', $sql);
    }

    /**
     * Whether the first word of $sql (after spaces and comments) is one of $words.
     */
    public static function startsWith(string $sql, string ...$words): bool
    {
        return 1 === preg_match('~^(?:\s++|--[^\n]*+\n?|/\*.*?\*/)*+(?:'.implode('|', $words).')\b~is', $sql);
    }

    /**
     * Reads an UPDATE, DELETE, TRUNCATE, INSERT or REPLACE statement; null for any other statement.
     *
     * @param bool $backslashEscapes whether a backslash escapes a character in a string literal (MySQL, MariaDB)
     */
    public static function parse(string $sql, bool $backslashEscapes): ?self
    {
        $tokens = self::tokenize($sql, $backslashEscapes);
        if ([] === $tokens) {
            return null;
        }

        $first = self::word($tokens[0]);

        return match ($first) {
            'UPDATE' => self::parseUpdate($sql, $tokens),
            'DELETE' => self::parseDelete($sql, $tokens),
            'INSERT' => self::parseInsert($tokens, false),
            'REPLACE' => self::parseInsert($tokens, true),
            'TRUNCATE' => self::unsupported($tokens, self::DELETE, 'a TRUNCATE statement deletes every row without a condition'),
            'WITH' => self::parseWith($tokens),
            default => null,
        };
    }

    /**
     * $sql without its literals and comments, to be logged: each string literal and number becomes `?`, each comment
     * a space.
     */
    public static function redact(string $sql, bool $backslashEscapes): string
    {
        $redacted = '';
        $end = 0;
        foreach (self::tokenize($sql, $backslashEscapes) as [$type, $text, $start]) {
            $gap = mb_substr($sql, $end, $start - $end, '8bit');
            $redacted .= '' === mb_trim($gap) ? $gap : ' ';
            // MySQL and MariaDB read "…" as a string, unless their SQL mode has ANSI_QUOTES
            $isLiteral = self::STRING === $type || self::NUMBER === $type || ($backslashEscapes && self::NAME === $type && '"' === $text[0]);
            $redacted .= $isLiteral ? '?' : $text;
            $end = $start + mb_strlen($text, '8bit');
        }

        return $redacted;
    }

    /**
     * Lowercase, without quotes, with its schema when it has one.
     */
    public static function normalize(string $name): string
    {
        $parts = [];
        foreach (explode('.', $name) as $part) {
            $part = mb_trim($part);
            if (mb_strlen($part) >= 2 && \in_array($part[0], ['`', '"', '['], true)) {
                $part = mb_substr($part, 1, -1);
            }

            $parts[] = mb_strtolower($part);
        }

        return implode('.', $parts);
    }

    /**
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function parseUpdate(string $sql, array $tokens): self
    {
        $index = self::skipModifiers($tokens, 1);
        $refused = self::refusedModifier($tokens, 1, $index);
        [$table, $tableSql, $index] = self::tableName($tokens, $index);
        if (null === $table) {
            return self::unsupported($tokens, self::UPDATE, 'its table could not be read');
        }

        if (null !== $refused) {
            return self::unsupported($tokens, self::UPDATE, $refused, $table);
        }

        [$alias, $index] = self::alias($tokens, $index);
        if ('SET' !== self::word($tokens[$index] ?? null)) {
            return self::unsupported($tokens, self::UPDATE, 'it writes to several tables', $table);
        }

        $setStart = $index + 1;
        $whereIndex = null;
        $tailIndex = null;
        $end = \count($tokens);
        for ($i = $setStart; $i < $end; ++$i) {
            [$type, $text, , $depth] = $tokens[$i];
            if (0 !== $depth) {
                continue;
            }

            if (self::PUNCTUATION === $type && ';' === $text) {
                if ($i + 1 < $end) {
                    return self::unsupported($tokens, self::UPDATE, 'it holds several statements', $table);
                }

                $end = $i;

                break;
            }

            $word = self::word($tokens[$i]);
            // IS [NOT] DISTINCT FROM compares, it reads no table
            if ('FROM' === $word && 'DISTINCT' !== self::word($tokens[$i - 1] ?? null)) {
                return self::unsupported($tokens, self::UPDATE, 'it reads other tables (UPDATE … FROM)', $table, true);
            }

            if ('WHERE' === $word && null === $whereIndex && null === $tailIndex) {
                $whereIndex = $i;
            } elseif (('ORDER' === $word || 'LIMIT' === $word || 'RETURNING' === $word) && null === $tailIndex) {
                $tailIndex = $i;
            }
        }

        $assignmentsEnd = $whereIndex ?? $tailIndex ?? $end;
        $assignedColumns = self::assignedColumns(\array_slice($tokens, $setStart, $assignmentsEnd - $setStart));
        if (null === $assignedColumns) {
            return self::unsupported($tokens, self::UPDATE, 'its assignments could not be read', $table);
        }

        return self::withCondition($sql, $tokens, self::UPDATE, $table, $tableSql, $alias, $whereIndex, $tailIndex, $end, $assignedColumns);
    }

    /**
     * An INSERT … VALUES, INSERT … SELECT or INSERT … DEFAULT VALUES statement, or a REPLACE (unsupported).
     *
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function parseInsert(array $tokens, bool $isReplace): self
    {
        $index = 1;
        $conflict = null;
        $ignoresConflicts = false;
        while (true) {
            $word = self::word($tokens[$index] ?? null);
            if (\in_array($word, ['LOW_PRIORITY', 'DELAYED', 'HIGH_PRIORITY'], true)) {
                ++$index;
            } elseif ('IGNORE' === $word) {
                $ignoresConflicts = true;
                ++$index;
            } elseif ('OR' === $word && self::WORD === ($tokens[$index + 1][0] ?? null)) {
                // SQLite: INSERT OR IGNORE, OR REPLACE, OR ROLLBACK, OR ABORT, OR FAIL
                $conflict = self::word($tokens[$index + 1]);
                $index += 2;
            } else {
                break;
            }
        }

        if ('INTO' === self::word($tokens[$index] ?? null)) {
            ++$index;
        }

        [$table, $tableSql, $index] = self::tableName($tokens, $index);
        if (null === $table) {
            return self::unsupported($tokens, self::INSERT, 'its table could not be read');
        }

        if ($isReplace || 'REPLACE' === $conflict) {
            return self::unsupported($tokens, self::INSERT, 'it replaces the rows its rows conflict with (REPLACE), deleting them', $table, true);
        }

        if ('FAIL' === $conflict) {
            return self::unsupported($tokens, self::INSERT, 'INSERT OR FAIL (SQLite) keeps the rows inserted before an error', $table, true);
        }

        $ignoresConflicts = $ignoresConflicts || 'IGNORE' === $conflict;

        // PostgreSQL: INSERT INTO <table> AS <alias>
        if ('AS' === self::word($tokens[$index] ?? null)) {
            $index += 2;
        }

        // MySQL: INSERT INTO <table> PARTITION (<partitions>)
        if ('PARTITION' === self::word($tokens[$index] ?? null) && '(' === ($tokens[$index + 1][1] ?? null)) {
            $index = self::closing($tokens, $index + 1) + 1;
        }

        $columns = null;
        $isQuery = \in_array(self::word($tokens[$index + 1] ?? null), ['SELECT', 'WITH'], true);
        if (self::PUNCTUATION === ($tokens[$index][0] ?? null) && '(' === $tokens[$index][1] && !$isQuery) {
            $depth = $tokens[$index][3];
            $end = $index + 1;
            while (isset($tokens[$end]) && !(self::PUNCTUATION === $tokens[$end][0] && ')' === $tokens[$end][1] && $depth === $tokens[$end][3])) {
                ++$end;
            }

            $columns = self::columnList(\array_slice($tokens, $index + 1, $end - $index - 1));
            if (null === $columns) {
                return self::unsupported($tokens, self::INSERT, 'its columns could not be read', $table, true);
            }

            $index = $end + 1;
        }

        // PostgreSQL: OVERRIDING SYSTEM VALUE, OVERRIDING USER VALUE
        if ('OVERRIDING' === self::word($tokens[$index] ?? null) && 'VALUE' === self::word($tokens[$index + 2] ?? null)) {
            $index += 3;
        }

        $source = self::word($tokens[$index] ?? null);
        $rows = null;
        $end = \count($tokens);
        if ('VALUES' === $source || 'VALUE' === $source) {
            $rows = 0;
            for ($i = $index + 1; $i < $end; ++$i) {
                [$type, $text, , $depth] = $tokens[$i];
                if (0 !== $depth) {
                    continue;
                }

                if (self::PUNCTUATION === $type && '(' === $text) {
                    ++$rows;
                } elseif (self::WORD === $type && 'ROW' !== mb_strtoupper($text)) {
                    // the rows of VALUES … UNION SELECT, VALUES … LIMIT (PostgreSQL) are not known before it runs
                    if (!\in_array(mb_strtoupper($text), ['AS', 'ON', 'RETURNING'], true)) {
                        $rows = null;
                    }

                    break;
                } elseif (self::PUNCTUATION === $type && ';' === $text) {
                    break;
                }
            }
        } elseif ('DEFAULT' === $source && 'VALUES' === self::word($tokens[$index + 1] ?? null)) {
            $rows = 1;
            $columns = [];
        } elseif ('SET' === $source) {
            return self::unsupported($tokens, self::INSERT, 'its values could not be read (INSERT … SET)', $table, true);
        } elseif (!\in_array($source, ['SELECT', 'WITH', 'TABLE'], true) && (self::PUNCTUATION !== ($tokens[$index][0] ?? null) || '(' !== $tokens[$index][1])) {
            return self::unsupported($tokens, self::INSERT, 'its values could not be read', $table, true);
        }

        $returning = false;
        for ($i = $index; $i < $end; ++$i) {
            [$type, $text, , $depth] = $tokens[$i];
            if (0 !== $depth) {
                continue;
            }

            if (self::PUNCTUATION === $type && ';' === $text) {
                if ($i + 1 < $end) {
                    return self::unsupported($tokens, self::INSERT, 'it holds several statements', $table);
                }

                break;
            }

            $word = self::word($tokens[$i]);
            if ('ON' === $word && 'DUPLICATE' === self::word($tokens[$i + 1] ?? null)) {
                return self::unsupported($tokens, self::INSERT, 'it updates the rows its rows conflict with (ON DUPLICATE KEY UPDATE)', $table, true);
            }

            if ('ON' === $word && 'CONFLICT' === self::word($tokens[$i + 1] ?? null)) {
                $j = $i + 2;
                while ($j < $end && 'DO' !== self::word($tokens[$j])) {
                    ++$j;
                }

                if ('NOTHING' !== self::word($tokens[$j + 1] ?? null)) {
                    return self::unsupported($tokens, self::INSERT, 'it updates the rows its rows conflict with (ON CONFLICT DO UPDATE)', $table, true);
                }

                $ignoresConflicts = true;
                $i = $j + 1;
            } elseif ('RETURNING' === $word) {
                $returning = true;
            }
        }

        $last = $tokens[$end - 1];
        if (self::PUNCTUATION === $last[0] && ';' === $last[1] && $end > 1) {
            $last = $tokens[$end - 2];
        }

        return new self(self::INSERT, $table, [$table], $tableSql, returning: $returning, insertedColumns: $columns, insertedRows: $rows, ignoresConflicts: $ignoresConflicts, insertEnd: $last[2] + mb_strlen($last[1], '8bit'));
    }

    /**
     * The names of a list of columns (`a, "b", c`), lowercase, without quotes; null when it holds anything else.
     *
     * @param list<array{int, string, int, int}> $tokens
     *
     * @return null|list<string>
     */
    private static function columnList(array $tokens): ?array
    {
        $columns = [];
        foreach ($tokens as $i => [$type, $text]) {
            $isName = 0 === $i % 2;
            if ($isName && self::WORD !== $type && self::NAME !== $type) {
                return null;
            }

            if (!$isName && (self::PUNCTUATION !== $type || ',' !== $text)) {
                return null;
            }

            if ($isName) {
                $columns[] = self::normalize($text);
            }
        }

        return [] !== $tokens && 0 === \count($tokens) % 2 ? null : $columns;
    }

    /**
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function parseDelete(string $sql, array $tokens): self
    {
        $index = self::skipModifiers($tokens, 1);
        if ('FROM' !== self::word($tokens[$index] ?? null)) {
            return self::unsupported($tokens, self::DELETE, 'it deletes from several tables');
        }

        $from = $index + 1;
        $index = self::skipModifiers($tokens, $from);
        $refused = self::refusedModifier($tokens, $from, $index);
        [$table, $tableSql, $index] = self::tableName($tokens, $index);
        if (null === $table) {
            return self::unsupported($tokens, self::DELETE, 'its table could not be read');
        }

        if (null !== $refused) {
            return self::unsupported($tokens, self::DELETE, $refused, $table);
        }

        [$alias, $index] = self::alias($tokens, $index);
        $whereIndex = null;
        $tailIndex = null;
        $end = \count($tokens);
        for ($i = $index; $i < $end; ++$i) {
            [$type, $text, , $depth] = $tokens[$i];
            if (0 !== $depth) {
                continue;
            }

            if (self::PUNCTUATION === $type && ';' === $text) {
                if ($i + 1 < $end) {
                    return self::unsupported($tokens, self::DELETE, 'it holds several statements', $table);
                }

                $end = $i;

                break;
            }

            $word = self::word($tokens[$i]);
            if (null === $whereIndex && null === $tailIndex && $i === $index && 'WHERE' !== $word && 'ORDER' !== $word && 'LIMIT' !== $word && 'RETURNING' !== $word) {
                // USING, a join, another table after a comma
                return self::unsupported($tokens, self::DELETE, 'it reads other tables', $table, true);
            }

            if ('WHERE' === $word && null === $whereIndex && null === $tailIndex) {
                $whereIndex = $i;
            } elseif (('ORDER' === $word || 'LIMIT' === $word || 'RETURNING' === $word) && null === $tailIndex) {
                $tailIndex = $i;
            }
        }

        return self::withCondition($sql, $tokens, self::DELETE, $table, $tableSql, $alias, $whereIndex, $tailIndex, $end, []);
    }

    /**
     * A CTE followed by an UPDATE or DELETE statement.
     *
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function parseWith(array $tokens): ?self
    {
        // the UPDATE or DELETE statement after the CTE (at the top level), or a data-modifying statement inside it
        // (PostgreSQL: first word of a parenthesis), not the locking clause of a SELECT (FOR UPDATE, FOR NO KEY UPDATE)
        foreach ($tokens as $i => $token) {
            $word = self::word($token);
            if ('UPDATE' !== $word && 'DELETE' !== $word && 'INSERT' !== $word) {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;
            $isStatement = null !== $previous && self::PUNCTUATION === $previous[0] && '(' === $previous[1]
                || 0 === $token[3] && !\in_array(self::word($previous), ['FOR', 'KEY', 'ON'], true);
            if ($isStatement) {
                return self::unsupported($tokens, match ($word) {
                    'UPDATE' => self::UPDATE,
                    'DELETE' => self::DELETE,
                    default => self::INSERT,
                }, 'it starts with a CTE (WITH …)');
            }
        }

        return null;
    }

    /**
     * @param list<array{int, string, int, int}>     $tokens
     * @param self::DELETE|self::INSERT|self::UPDATE $kind
     * @param list<string>                           $assignedColumns
     */
    private static function withCondition(string $sql, array $tokens, string $kind, string $table, string $tableSql, ?string $alias, ?int $whereIndex, ?int $tailIndex, int $end, array $assignedColumns): self
    {
        $where = null;
        if (null !== $whereIndex) {
            $whereEnd = $tailIndex ?? $end;
            if ($whereIndex + 1 >= $whereEnd) {
                return self::unsupported($tokens, $kind, 'its WHERE clause is empty', $table);
            }

            $where = self::slice($sql, $tokens, $whereIndex + 1, $whereEnd);
        }

        $tail = null;
        $tailEnd = $end;
        if (null !== $tailIndex) {
            // RETURNING changes nothing to the rows: only ORDER BY and LIMIT are kept
            for ($i = $tailIndex; $i < $end; ++$i) {
                if ('RETURNING' === self::word($tokens[$i]) && 0 === $tokens[$i][3]) {
                    $tailEnd = $i;

                    break;
                }
            }

            if ($tailIndex < $tailEnd) {
                $tail = self::slice($sql, $tokens, $tailIndex, $tailEnd);
            }
        }

        // parameters of the condition and of the tail, in the order of the statement (not those of RETURNING)
        $returning = $tailEnd < $end;
        $end = $tailEnd;
        $parameters = [];
        $position = 0;
        $from = $whereIndex ?? $tailIndex ?? $end;
        foreach ($tokens as $i => [$type, $text]) {
            if (self::POSITIONAL === $type) {
                ++$position;
                if ($i > $from && $i < $end) {
                    $parameters[] = $position;
                }
            } elseif (self::NAMED === $type && $i > $from && $i < $end) {
                $parameters[] = mb_substr($text, 1);
            }
        }

        return new self($kind, $table, [$table], $tableSql, $alias, $where, $parameters, $tail, $assignedColumns, returning: $returning);
    }

    /**
     * @param list<array{int, string, int, int}>     $tokens
     * @param self::DELETE|self::INSERT|self::UPDATE $kind
     * @param bool                                   $writesTableOnly whether the statement writes to $table only, reading
     *                                                                the others (UPDATE … FROM, DELETE … USING)
     */
    private static function unsupported(array $tokens, string $kind, string $reason, ?string $table = null, bool $writesTableOnly = false): self
    {
        if ($writesTableOnly && null !== $table) {
            return new self($kind, $table, [$table], unsupported: $reason);
        }

        $tables = null === $table ? [] : [$table];
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (!\in_array(self::word($tokens[$i]), self::TABLE_WORDS, true)) {
                continue;
            }

            $next = self::skipModifiers($tokens, $i + 1);
            if ('TABLE' === self::word($tokens[$next] ?? null) || 'FROM' === self::word($tokens[$next] ?? null)) {
                $next = self::skipModifiers($tokens, $next + 1);
            }

            [$name] = self::tableName($tokens, $next);
            if (null !== $name) {
                $tables[] = $name;
            }

            // the other tables of a list (DELETE t1, t2 FROM …, FROM t1, t2)
            for ($j = $next; $j < $count; ++$j) {
                if (self::PUNCTUATION !== $tokens[$j][0] || ',' !== $tokens[$j][1] || $tokens[$j][3] !== $tokens[$i][3]) {
                    if (self::WORD === $tokens[$j][0] && \in_array(mb_strtoupper($tokens[$j][1]), ['SET', 'WHERE', 'ON', 'VALUES', 'SELECT'], true)) {
                        break;
                    }

                    continue;
                }

                [$name] = self::tableName($tokens, $j + 1);
                if (null !== $name) {
                    $tables[] = $name;
                }
            }
        }

        return new self($kind, $table, array_values(array_unique($tables)), unsupported: $reason);
    }

    /**
     * Columns on the left of the assignments of an UPDATE, null when one is not a plain column (a row of columns).
     *
     * @param list<array{int, string, int, int}> $tokens
     *
     * @return null|list<string>
     */
    private static function assignedColumns(array $tokens): ?array
    {
        $columns = [];
        $expectColumn = true;
        $baseDepth = $tokens[0][3] ?? 0;
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            [$type, $text, , $depth] = $tokens[$i];
            if ($depth !== $baseDepth) {
                continue;
            }

            if ($expectColumn) {
                if (self::WORD !== $type && self::NAME !== $type) {
                    return null;
                }

                $name = $text;
                while (self::PUNCTUATION === ($tokens[$i + 1][0] ?? null) && '.' === $tokens[$i + 1][1] && \in_array($tokens[$i + 2][0] ?? null, [self::WORD, self::NAME], true)) {
                    $name = $tokens[$i + 2][1];
                    $i += 2;
                }

                $columns[] = self::normalize($name);
                $expectColumn = false;
            } elseif (self::PUNCTUATION === $type && ',' === $text) {
                $expectColumn = true;
            }
        }

        return [] === $columns ? null : $columns;
    }

    /**
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function skipModifiers(array $tokens, int $index): int
    {
        while (true) {
            $word = self::word($tokens[$index] ?? null);
            if (\in_array($word, self::MODIFIERS, true)) {
                ++$index;

                continue;
            }

            // SQLite: UPDATE OR REPLACE, OR IGNORE…
            if ('OR' === $word && self::WORD === ($tokens[$index + 1][0] ?? null)) {
                $index += 2;

                continue;
            }

            return $index;
        }
    }

    /**
     * Why a modifier read between $from and $to makes the changes of the statement differ from the rows read with its
     * condition, null when none does.
     *
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function refusedModifier(array $tokens, int $from, int $to): ?string
    {
        for ($i = $from; $i < $to; ++$i) {
            $word = self::word($tokens[$i]);
            if ('ONLY' === $word) {
                return 'it names ONLY (PostgreSQL): the rows of the inheriting tables would be read with its condition';
            }

            $conflict = 'OR' === $word ? self::word($tokens[$i + 1] ?? null) : null;
            if ('REPLACE' === $conflict) {
                return 'UPDATE OR REPLACE (SQLite) deletes the rows its changes conflict with';
            }

            if ('FAIL' === $conflict) {
                return 'UPDATE OR FAIL (SQLite) keeps the changes made before an error';
            }
        }

        return null;
    }

    /**
     * @param list<array{int, string, int, int}> $tokens
     *
     * @return array{?string, string, int} normalized name, name as written, index of the next token
     */
    private static function tableName(array $tokens, int $index): array
    {
        $token = $tokens[$index] ?? null;
        if (null === $token || (self::WORD !== $token[0] && self::NAME !== $token[0]) || (self::WORD === $token[0] && \in_array(mb_strtoupper($token[1]), self::CLAUSE_WORDS, true))) {
            return [null, '', $index];
        }

        $written = $token[1];
        ++$index;
        while (self::PUNCTUATION === ($tokens[$index][0] ?? null) && '.' === $tokens[$index][1] && \in_array($tokens[$index + 1][0] ?? null, [self::WORD, self::NAME], true)) {
            $written .= '.'.$tokens[$index + 1][1];
            $index += 2;
        }

        return [self::normalize($written), $written, $index];
    }

    /**
     * @param list<array{int, string, int, int}> $tokens
     *
     * @return array{?string, int} alias as written, index of the next token
     */
    private static function alias(array $tokens, int $index): array
    {
        if ('AS' === self::word($tokens[$index] ?? null)) {
            $token = $tokens[$index + 1] ?? null;

            return null === $token || (self::WORD !== $token[0] && self::NAME !== $token[0]) ? [null, $index] : [$token[1], $index + 2];
        }

        $token = $tokens[$index] ?? null;
        if (null !== $token && (self::NAME === $token[0] || (self::WORD === $token[0] && !\in_array(mb_strtoupper($token[1]), self::CLAUSE_WORDS, true)))) {
            return [$token[1], $index + 1];
        }

        return [null, $index];
    }

    /**
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function slice(string $sql, array $tokens, int $from, int $to): string
    {
        $start = $tokens[$from][2];
        $last = $tokens[$to - 1];

        return mb_trim(mb_substr($sql, $start, $last[2] + mb_strlen($last[1], '8bit') - $start, '8bit'));
    }

    /**
     * @param null|array{int, string, int, int} $token
     */
    private static function word(?array $token): ?string
    {
        return null !== $token && self::WORD === $token[0] ? mb_strtoupper($token[1]) : null;
    }

    /**
     * Index of the parenthesis closing the one at $open (the last token when it is not closed).
     *
     * @param list<array{int, string, int, int}> $tokens
     */
    private static function closing(array $tokens, int $open): int
    {
        $depth = $tokens[$open][3];
        $count = \count($tokens);
        for ($i = $open + 1; $i < $count; ++$i) {
            if (self::PUNCTUATION === $tokens[$i][0] && ')' === $tokens[$i][1] && $depth === $tokens[$i][3]) {
                return $i;
            }
        }

        return $count - 1;
    }

    /**
     * Tokens other than spaces and comments: type, text, byte offset, depth of parentheses.
     *
     * @return list<array{int, string, int, int}>
     */
    private static function tokenize(string $sql, bool $backslashEscapes): array
    {
        // PostgreSQL has other strings: E'it\'s' and $tag$it's$tag$
        $string = $backslashEscapes
            ? "'(?:[^'\\\\]|\\\\.|'')*+'"
            : "[eE]'(?:[^'\\\\]|\\\\.|'')*+'|'(?:[^']|'')*+'|\\$(?<tag>[A-Za-z_]\\w*+|)\\$.*?\\$\\k<tag>\\$";
        $quoted = $backslashEscapes ? '"(?:[^"\\\]|\\\.|"")*+"' : '"(?:[^"]|"")*+"';
        $comment = '--[^\r\n]*+|/\*.*?\*/'.($backslashEscapes ? '|#[^\r\n]*+' : '');
        // a string or a name left open at the end of the statement is read to the end, as the database would refuse it;
        // read byte by byte: a literal may hold binary data, or text that is not UTF-8
        $pattern = '~\G(?:(?<space>\s++)|(?<comment>'.$comment.')|(?<string>'.$string."|'.*+)"
            .'|(?<name>'.$quoted.'|`(?:[^`]|``)*+`|\[[^\]]*+\]|"[^"]*+$|`[^`]*+$)'
            .'|(?<number>(?:0[xX][0-9A-Fa-f_]++|0[bB][01_]++|(?:\d[\d_]*+(?:\.\d*+)?|\.\d++)(?:[eE][+-]?\d++)?)(?![\w$\x80-\xff]))'
            .'|(?<positional>\?\?|\?)|(?<named>::|:[A-Za-z_]\w*+)|(?<word>[\w\x80-\xff][\w$\x80-\xff]*+)|(?<other>.))~s';

        $tokens = [];
        $offset = 0;
        $depth = 0;
        $length = mb_strlen($sql, '8bit');
        while ($offset < $length && 1 === preg_match($pattern, $sql, $matches, PREG_UNMATCHED_AS_NULL, $offset)) {
            $text = $matches[0];
            $offset += mb_strlen($text, '8bit');
            if (null !== $matches['space'] || null !== $matches['comment']) {
                continue;
            }

            $start = $offset - mb_strlen($text, '8bit');
            $type = match (true) {
                null !== $matches['string'] => self::STRING,
                null !== $matches['name'] => self::NAME,
                null !== $matches['number'] => self::NUMBER,
                null !== $matches['positional'] => '?' === $text ? self::POSITIONAL : self::PUNCTUATION,
                null !== $matches['named'] => '::' === $text ? self::PUNCTUATION : self::NAMED,
                null !== $matches['word'] => self::WORD,
                default => self::PUNCTUATION,
            };

            if (self::PUNCTUATION === $type && ')' === $text) {
                $depth = max(0, $depth - 1);
            }

            $tokens[] = [$type, $text, $start, $depth];
            if (self::PUNCTUATION === $type && '(' === $text) {
                ++$depth;
            }
        }

        return $tokens;
    }
}
