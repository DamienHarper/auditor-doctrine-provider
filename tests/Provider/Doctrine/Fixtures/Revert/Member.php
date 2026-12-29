<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * The card it leaves is deleted by Doctrine.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_member')]
#[Auditable]
class Member
{
    #[ORM\Column(type: UuidBinaryType::NAME, nullable: true)]
    public ?Uuid $badge = null;

    /** @var Collection<int, Card> */
    #[ORM\ManyToMany(targetEntity: Card::class)]
    #[ORM\JoinTable(name: 'revert_member_spare')]
    public Collection $spares;

    /** @var Collection<int, Member> */
    #[ORM\ManyToMany(targetEntity: self::class)]
    #[ORM\JoinTable(name: 'revert_member_friend')]
    public Collection $friends;

    #[ORM\ManyToOne(targetEntity: self::class)]
    public ?self $sponsor = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UuidBinaryType::NAME)]
        public Uuid $id,
        #[ORM\OneToOne(cascade: ['persist'], orphanRemoval: true)]
        public ?Card $card = null,
    ) {
        $this->spares = new ArrayCollection();
        $this->friends = new ArrayCollection();
    }
}
