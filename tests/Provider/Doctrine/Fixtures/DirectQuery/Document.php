<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\DirectQuery;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An identifier column with uppercase letters, a binary column.
 */
#[ORM\Entity]
#[ORM\Table(name: 'dq_document')]
class Document
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(name: 'documentId', type: Types::INTEGER)]
    public ?int $documentId = null;

    #[ORM\Column(type: Types::STRING, length: 50)]
    public string $title = '';

    /** @var mixed a stream once read by Doctrine */
    #[ORM\Column(type: Types::BLOB, nullable: true)]
    public mixed $data = null;
}
