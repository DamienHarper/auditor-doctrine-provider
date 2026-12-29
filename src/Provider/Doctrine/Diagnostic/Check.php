<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Diagnostic;

/**
 * Something the Doctor looked at, with what it found: nothing when all is well.
 *
 * @internal
 */
final readonly class Check
{
    /**
     * @param list<Finding> $findings
     */
    public function __construct(
        public string $label,
        public array $findings,
    ) {}

    public function has(Severity $severity): bool
    {
        return array_any($this->findings, static fn (Finding $finding): bool => $severity === $finding->severity);
    }
}
