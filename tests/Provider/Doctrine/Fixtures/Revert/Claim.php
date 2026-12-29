<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use Doctrine\ORM\Mapping as ORM;

/**
 * Not audited: its key is an association to an entity whose key is an association too.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_claim')]
class Claim
{
    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne]
        #[ORM\JoinColumn(referencedColumnName: 'product_id', nullable: false)]
        public Warranty $warranty,
    ) {}
}
