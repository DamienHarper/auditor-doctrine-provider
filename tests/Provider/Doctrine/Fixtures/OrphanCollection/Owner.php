<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An owner of collections with orphanRemoval, whose elements cannot all be read the same way.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_owner')]
class Owner
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;

    /**
     * @var Collection<int, Part>
     */
    #[ORM\OneToMany(targetEntity: Part::class, mappedBy: 'owner', cascade: ['persist'], orphanRemoval: true)]
    private Collection $parts;

    /**
     * @var Collection<int, Note>
     */
    #[ORM\OneToMany(targetEntity: Note::class, mappedBy: 'owner', cascade: ['persist'], orphanRemoval: true)]
    private Collection $notes;

    /**
     * @var Collection<int, Badge>
     */
    #[ORM\OneToMany(targetEntity: Badge::class, mappedBy: 'owner', cascade: ['persist'], orphanRemoval: true)]
    private Collection $badges;

    /**
     * @var Collection<int, Pet>
     */
    #[ORM\OneToMany(targetEntity: Pet::class, mappedBy: 'owner', cascade: ['persist'], orphanRemoval: true)]
    private Collection $pets;

    /**
     * @var Collection<int, Vehicle>
     */
    #[ORM\OneToMany(targetEntity: Vehicle::class, mappedBy: 'owner', cascade: ['persist'], orphanRemoval: true)]
    private Collection $vehicles;

    /**
     * @var Collection<int, Sticker>
     */
    #[ORM\OneToMany(targetEntity: Sticker::class, mappedBy: 'owner', cascade: ['persist'])]
    private Collection $stickers;

    /**
     * @var Collection<int, Badge>
     */
    #[ORM\ManyToMany(targetEntity: Badge::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\JoinTable(name: 'orphan_collection_owner_badge')]
    private Collection $favourites;

    public function __construct()
    {
        $this->stickers = new ArrayCollection();
        $this->favourites = new ArrayCollection();
        $this->parts = new ArrayCollection();
        $this->notes = new ArrayCollection();
        $this->badges = new ArrayCollection();
        $this->pets = new ArrayCollection();
        $this->vehicles = new ArrayCollection();
    }

    public function getId(): int
    {
        return $this->id;
    }

    /**
     * @param 'badges'|'favourites'|'notes'|'parts'|'pets'|'stickers'|'vehicles' $collection
     */
    public function add(string $collection, object $element): void
    {
        $this->{$collection}->add($element);
    }

    /**
     * Replaces a collection by an empty one: the ORM deletes the former elements by one statement.
     *
     * @param 'badges'|'favourites'|'notes'|'parts'|'pets'|'stickers'|'vehicles' $collection
     */
    public function replace(string $collection): void
    {
        $this->{$collection} = new ArrayCollection();
    }
}
