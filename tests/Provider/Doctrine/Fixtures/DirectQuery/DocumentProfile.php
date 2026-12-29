<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\DirectQuery;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An identifier that is an association (derived identity).
 */
#[ORM\Entity]
#[ORM\Table(name: 'dq_document_profile')]
class DocumentProfile
{
    #[ORM\Column(type: Types::STRING, length: 50, nullable: true)]
    public ?string $bio = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne(targetEntity: Document::class)]
        #[ORM\JoinColumn(name: 'document_id', referencedColumnName: 'documentId')]
        public Document $document,
    ) {}
}
