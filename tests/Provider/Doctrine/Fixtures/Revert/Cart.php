<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Refers to its lines, which refer to it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_cart')]
#[Auditable]
class Cart
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    public ?CartLine $main = null;

    #[ORM\ManyToOne]
    public ?CartLine $last = null;
}
