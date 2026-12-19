<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures;

/**
 * Statement class of a PDO connection that runs a hook before each statement whose SQL matches a pattern: another
 * process writing between two statements of the code under test. Installed with PDO::ATTR_STATEMENT_CLASS (see
 * StatementLog), removed with detach().
 */
final class HookedStatement extends \PDOStatement
{
    /**
     * @param \Closure(string): void $hook
     */
    private function __construct(private readonly string $pattern, private readonly \Closure $hook) {}

    /**
     * @param \Closure(string $sql): void $hook
     */
    public static function attach(\PDO $pdo, string $pattern, \Closure $hook): void
    {
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [self::class, [$pattern, $hook]]);
    }

    public static function detach(\PDO $pdo): void
    {
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
    }

    public function execute(?array $params = null): bool
    {
        if (1 === preg_match($this->pattern, $this->queryString)) {
            ($this->hook)($this->queryString);
        }

        return parent::execute($params);
    }
}
