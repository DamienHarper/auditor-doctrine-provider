<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An element of a collection without orphanRemoval: replacing the collection deletes nothing.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_sticker')]
class Sticker
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Owner::class, inversedBy: 'stickers')]
        #[ORM\JoinColumn(nullable: true)]
        private ?Owner $owner,
    ) {
        $owner?->add('stickers', $this);
    }

    public function getId(): int
    {
        return $this->id;
    }
}
