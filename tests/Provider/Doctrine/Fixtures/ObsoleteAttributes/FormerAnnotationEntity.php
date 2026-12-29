<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes;

use DH\Auditor\Provider\Doctrine\Auditing\Annotation as Audit;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entity of an application on auditor 3.x: the classes of these attributes are gone.
 */
#[ORM\Entity]
#[ORM\Table(name: 'former_annotation')]
#[Audit\Auditable]
#[Audit\Security(view: ['ROLE_ADMIN'])]
class FormerAnnotationEntity
{
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Audit\Ignore]
    public string $secret = '';

    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;
}
