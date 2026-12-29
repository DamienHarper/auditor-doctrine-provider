<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

/**
 * A soft-deleteable element: Gedmo turns its removal into an update, which the provider audits as a removal.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orphan_collection_note')]
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt', timeAware: false, hardDelete: false)]
class Note
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private int $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Owner::class, inversedBy: 'notes')]
        #[ORM\JoinColumn(nullable: false)]
        private Owner $owner,
    ) {
        $owner->add('notes', $this);
    }

    public function getId(): int
    {
        return $this->id;
    }
}
