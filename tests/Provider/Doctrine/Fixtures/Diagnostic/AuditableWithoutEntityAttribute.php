<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Mapped without the #[ORM\Entity] attribute, as an XML-mapped class is.
 */
#[Auditable]
class AuditableWithoutEntityAttribute
{
    public ?int $id = null;

    /**
     * @param ClassMetadata<self> $metadata
     */
    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
        $metadata->setPrimaryTable(['name' => 'auditable_without_entity_attribute']);
    }
}
