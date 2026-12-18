<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures;

/**
 * Counts the statements prepared and executed on a PDO connection, by verb and table.
 *
 * Installed on the native PDO connection of a pdo_* driver with PDO::ATTR_STATEMENT_CLASS (see LoggedStatement), below
 * DBAL and its middlewares: it sees the statements of the ORM and of the provider alike, on every platform. A statement
 * run by exec() (DBAL's executeStatement() without parameters) is not seen.
 */
final class StatementLog
{
    private const string PATTERN = '/^\s*(SELECT\b.*?\bFROM|INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM)\s+[`"]?(\w+)/is';

    /**
     * @var array<string, array{prepared: int, executed: int}>
     */
    private array $statements = [];

    /**
     * Keys of the statements executed, in order.
     *
     * @var list<string>
     */
    private array $executions = [];

    public static function attach(\PDO $pdo): self
    {
        $log = new self();
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [LoggedStatement::class, [$log]]);

        return $log;
    }

    public static function detach(\PDO $pdo): void
    {
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
    }

    public function prepared(string $sql): void
    {
        ++$this->entry($sql)['prepared'];
    }

    public function executed(string $sql): void
    {
        ++$this->entry($sql)['executed'];
        $this->executions[] = self::key($sql);
    }

    public function clear(): void
    {
        $this->statements = [];
        $this->executions = [];
    }

    /**
     * Position of the first execution of a statement ("SELECT post_audit"…), null when it was not executed.
     */
    public function firstExecution(string $key): ?int
    {
        $position = array_search($key, $this->executions, true);

        return false === $position ? null : $position;
    }

    /**
     * Statements by key ("INSERT posts_audit", "SELECT tags"…), sorted by key.
     *
     * @param null|\Closure(string $verb, string $table): bool $filter keeps the keys it accepts
     *
     * @return array<string, array{prepared: int, executed: int}>
     */
    public function counts(?\Closure $filter = null): array
    {
        $counts = [];
        foreach ($this->statements as $key => $count) {
            [$verb, $table] = explode(' ', $key, 2);
            if (!$filter instanceof \Closure || $filter($verb, $table)) {
                $counts[$key] = $count;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @return array{prepared: int, executed: int}
     */
    private function &entry(string $sql): array
    {
        $key = self::key($sql);
        $this->statements[$key] ??= ['prepared' => 0, 'executed' => 0];

        return $this->statements[$key];
    }

    private static function key(string $sql): string
    {
        return 1 === preg_match(self::PATTERN, $sql, $matches)
            ? mb_strtoupper(strtok($matches[1], " \t\n")).' '.mb_strtolower($matches[2])
            : 'OTHER '.mb_strtoupper((string) strtok(mb_ltrim($sql), " \t\n"));
    }
}
