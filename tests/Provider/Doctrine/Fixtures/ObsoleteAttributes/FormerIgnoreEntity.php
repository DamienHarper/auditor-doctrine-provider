<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes;

use DH\Auditor\Attribute\Auditable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entity whose #[Auditable] was replaced, but not the #[Ignore] of its parent class: "token" is audited in clear.
 */
#[ORM\Entity]
#[ORM\Table(name: 'former_ignore')]
#[Auditable]
class FormerIgnoreEntity extends FormerIgnoreParent
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;
}
