<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Its identifier is the one of its product.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_warranty')]
#[Auditable]
class Warranty
{
    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Product $product,
        #[ORM\Column]
        public int $years = 1,
    ) {}
}
