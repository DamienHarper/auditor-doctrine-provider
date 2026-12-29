<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable as FormerAuditable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entity made ready before the upgrade: audited by both versions.
 */
#[ORM\Entity]
#[ORM\Table(name: 'both_attributes')]
#[Auditable]
#[FormerAuditable]
class BothAttributesEntity
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;
}
