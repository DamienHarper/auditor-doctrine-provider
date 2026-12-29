<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The root of a single table inheritance: the DELETE of the collection has a condition on the discriminator.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_pet')]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'kind', type: 'string')]
#[ORM\DiscriminatorMap(['pet' => Pet::class, 'cat' => Cat::class])]
class Pet
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Owner::class, inversedBy: 'pets')]
        #[ORM\JoinColumn(nullable: false)]
        private Owner $owner,
    ) {
        $owner->add('pets', $this);
    }

    public function getId(): int
    {
        return $this->id;
    }
}
