<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing;

/**
 * Why the changes of an entity, or of one of its fields, are not audited (see DoctrineProvider::getNotAuditedReason()).
 */
enum NotAuditedReason: string
{
    case AuditorDisabled = 'auditor_disabled';
    case ProviderDisabled = 'provider_disabled';
    case EntityNotAuditable = 'entity_not_auditable';
    case EntityDisabled = 'entity_disabled';
    case FieldIgnoredGlobally = 'field_ignored_globally';
    case FieldIgnored = 'field_ignored';
    case FieldNotListed = 'field_not_listed';
    case FieldIgnoredByResolver = 'field_ignored_by_resolver';

    /**
     * What to tell a developer, in English.
     */
    public function describe(): string
    {
        return match ($this) {
            self::AuditorDisabled => 'auditing is disabled by the "enabled" option of the auditor configuration',
            self::ProviderDisabled => 'auditing is disabled for the Doctrine provider (Auditor::disableAuditing())',
            self::EntityNotAuditable => 'the entity has no #[Auditable] attribute and is not listed in the "entities" option',
            self::EntityDisabled => 'auditing is disabled for the entity (#[Auditable(enabled: false)], its "enabled" option or disableAuditFor())',
            self::FieldIgnoredGlobally => 'the field is listed in the global "ignored_columns" option',
            self::FieldIgnored => 'the field has an #[Ignore] attribute or is listed in the "ignored_columns" of the entity',
            self::FieldNotListed => 'the entity has an "audited_columns" list and the field is not part of it',
            self::FieldIgnoredByResolver => 'the "ignored_columns_resolver" ignores the field for this object',
        };
    }
}
