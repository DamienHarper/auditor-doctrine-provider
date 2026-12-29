<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Diagnostic;

/**
 * @internal
 */
enum Severity
{
    /** Changes are not audited, or cannot be written. */
    case Error;

    /** Some changes are not audited, likely by mistake. */
    case Warning;

    /** Worth knowing: a choice of the configuration. */
    case Info;
}
