<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware;

use Doctrine\DBAL\Driver as BaseDriver;
use Doctrine\DBAL\Driver\Middleware as MiddlewareInterface;

final readonly class AuditorMiddleware implements MiddlewareInterface
{
    /**
     * @param null|\Closure(): mixed $directQueryLoader called once per driver, at the first statement that may be an
     *                                                  UPDATE or a DELETE (`direct_queries` option), while no provider
     *                                                  watches the connection: a dependency injection container builds
     *                                                  the provider there, which then watches the connection
     */
    public function __construct(private ?\Closure $directQueryLoader = null) {}

    public function wrap(BaseDriver $driver): BaseDriver
    {
        return new AuditorDriver($driver, $this->directQueryLoader);
    }
}
