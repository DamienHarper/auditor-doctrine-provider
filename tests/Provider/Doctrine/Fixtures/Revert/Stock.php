<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use Doctrine\ORM\Mapping as ORM;

/**
 * Not audited: its key is made of an association and an enumeration.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_stock')]
class Stock
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        public Product $product,
        #[ORM\Id]
        #[ORM\Column(length: 20)]
        public ProductStatus $status,
    ) {}
}
