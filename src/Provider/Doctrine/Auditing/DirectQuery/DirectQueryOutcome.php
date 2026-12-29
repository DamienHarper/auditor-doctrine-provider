<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

/**
 * What became of a direct statement on the table of audited entities, once it has run.
 */
enum DirectQueryOutcome: string
{
    /** `direct_queries: 'warn'`: a warning was logged, its changes are not audited. */
    case Reported = 'reported';

    /** `direct_queries: 'audit'`: its changes are recorded, their entries written when the transaction is committed. */
    case Audited = 'audited';

    /** `direct_queries: 'audit'` with `direct_queries_unsupported: 'log'`: it could not be audited and ran without. */
    case NotAudited = 'not_audited';
}
