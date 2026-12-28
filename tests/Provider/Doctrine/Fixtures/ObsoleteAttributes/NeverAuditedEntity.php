<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes;

use DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Entity without #[Auditable], former or not: its other attributes were never read.
 */
#[ORM\Entity]
#[ORM\Table(name: 'never_audited')]
class NeverAuditedEntity
{
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Ignore]
    public string $note = '';

    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;
}
