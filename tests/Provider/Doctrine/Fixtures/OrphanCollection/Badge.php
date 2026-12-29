<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\UuidBinaryType;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * An element identified by a UUID stored as bytes: an identifier that is an object, whose database value differs.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_badge')]
class Badge
{
    #[ORM\Id]
    #[ORM\Column(type: UuidBinaryType::NAME)]
    private Uuid $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Owner::class, inversedBy: 'badges')]
        #[ORM\JoinColumn(nullable: false)]
        private Owner $owner,
    ) {
        $this->id = Uuid::v7();
        $owner->add('badges', $this);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }
}
