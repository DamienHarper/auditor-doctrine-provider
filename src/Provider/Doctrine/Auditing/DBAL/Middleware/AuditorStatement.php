<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryAuditor;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectWrite;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

/**
 * A prepared UPDATE or DELETE statement on the table of audited entities, run outside of a flush: the values bound to
 * it are kept, and each execution goes through the auditor of the direct queries.
 *
 * @internal
 */
final class AuditorStatement extends AbstractStatementMiddleware
{
    /** @var array<int|string, mixed> */
    private array $parameters = [];

    /** @var array<int|string, ParameterType> */
    private array $types = [];

    public function __construct(
        Statement $wrappedStatement,
        private readonly DirectQueryAuditor $auditor,
        private readonly DirectWrite $write,
    ) {
        parent::__construct($wrappedStatement);
    }

    #[\Override]
    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $name = \is_string($param) ? mb_ltrim($param, ':') : $param;
        $this->parameters[$name] = $value;
        $this->types[$name] = $type;

        parent::bindValue($param, $value, $type);
    }

    #[\Override]
    public function execute(): Result
    {
        return $this->auditor->run($this->write, parent::execute(...), $this->parameters, $this->types);
    }
}
