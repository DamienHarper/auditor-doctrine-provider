<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'revert_card')]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[Auditable]
class Card
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    public ?Member $holder = null;

    public function __construct(
        #[ORM\Column]
        public string $number,
    ) {}
}
