<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The root of a class table inheritance: the ORM deletes the elements of the collection from each of its tables.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_vehicle')]
#[ORM\InheritanceType('JOINED')]
#[ORM\DiscriminatorColumn(name: 'kind', type: 'string')]
#[ORM\DiscriminatorMap(['vehicle' => Vehicle::class, 'car' => Car::class])]
class Vehicle
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Owner::class, inversedBy: 'vehicles')]
        #[ORM\JoinColumn(nullable: false)]
        private Owner $owner,
    ) {
        $owner->add('vehicles', $this);
    }
}
