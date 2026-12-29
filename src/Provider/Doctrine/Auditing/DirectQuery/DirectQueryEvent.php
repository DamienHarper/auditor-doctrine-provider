<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use Doctrine\DBAL\Connection;

/**
 * Dispatched on the event dispatcher of the auditor once a direct UPDATE, DELETE or TRUNCATE statement on the table
 * of audited entities has run (`direct_queries: 'warn'` or `'audit'`): what became of it. A statement that fails, or
 * that is refused (`direct_queries_unsupported: 'throw'`), dispatches none.
 */
final readonly class DirectQueryEvent
{
    /**
     * @param Connection         $connection the connection that ran it
     * @param string             $sql        the statement, as run, with its literals
     * @param string             $table      the audited table it writes to (lowercase, without quotes)
     * @param list<class-string> $entities   the audited entities stored in the table
     * @param null|string        $reason     why it could not be audited (DirectQueryOutcome::NotAudited)
     * @param int                $changes    number of rows whose changes are recorded (DirectQueryOutcome::Audited):
     *                                       one entry each, written at commit
     */
    public function __construct(
        public Connection $connection,
        public string $sql,
        public string $table,
        public array $entities,
        public DirectQueryOutcome $outcome,
        public ?string $reason = null,
        public int $changes = 0,
    ) {}
}
