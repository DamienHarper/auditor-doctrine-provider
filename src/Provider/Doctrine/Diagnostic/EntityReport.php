<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Diagnostic;

use DH\Auditor\Provider\Doctrine\Auditing\NotAuditedReason;

/**
 * What is audited of one entity.
 *
 * @internal
 */
final readonly class EntityReport
{
    /**
     * @param ?string                          $auditTable null when the entity has none
     * @param ?string                          $lastEntry  date of the last entry of the audit table, as stored; null without entry
     * @param array<string, ?NotAuditedReason> $fields     why each field is not audited (null when it is), by name
     */
    public function __construct(
        public string $entity,
        public ?NotAuditedReason $reason,
        public ?string $auditTable,
        public ?string $lastEntry,
        public array $fields,
    ) {}
}
