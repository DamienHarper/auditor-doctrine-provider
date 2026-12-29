<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'revert_box_item')]
#[Auditable]
class BoxItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public ?int $id = null;

    /** Mandatory for PHP, not for the database. */
    #[ORM\ManyToOne]
    public Box $holder;

    public function __construct(
        #[ORM\ManyToOne]
        public readonly ?Box $box = null,
    ) {}
}
