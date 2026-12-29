<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\ORM\Mapping as ORM;

/**
 * The part of an owner, identified by it (derived identity): the auditor cannot read rows by such an identifier.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_part')]
class Part
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Owner::class, inversedBy: 'parts')]
        #[ORM\JoinColumn(nullable: false)]
        private Owner $owner,
    ) {
        $owner->add('parts', $this);
    }
}
