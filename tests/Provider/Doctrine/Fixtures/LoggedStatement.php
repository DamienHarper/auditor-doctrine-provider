<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures;

/**
 * Statement class of a PDO connection watched by a StatementLog: PDO builds one per prepare().
 */
final class LoggedStatement extends \PDOStatement
{
    private function __construct(private readonly StatementLog $log)
    {
        $this->log->prepared($this->queryString);
    }

    public function execute(?array $params = null): bool
    {
        $this->log->executed($this->queryString);

        return parent::execute($params);
    }
}
