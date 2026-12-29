<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

/**
 * Thrown before an UPDATE or DELETE statement whose changes cannot be audited runs (`direct_queries: 'audit'` with
 * `direct_queries_unsupported: 'throw'`): nothing has been written.
 */
final class UnauditableQueryException extends \RuntimeException
{
    /**
     * @param list<class-string> $entities audited entities stored in the table the statement writes to
     */
    public function __construct(
        public readonly string $table,
        public readonly array $entities,
        public readonly string $reason,
    ) {
        parent::__construct(\sprintf(
            'The changes of a direct statement on "%s" (%s) cannot be audited: %s. Run it with auditing disabled for these entities, or set "direct_queries_unsupported" to "log" to run such statements without audit.',
            $table,
            implode(', ', $entities),
            $reason,
        ));
    }
}
