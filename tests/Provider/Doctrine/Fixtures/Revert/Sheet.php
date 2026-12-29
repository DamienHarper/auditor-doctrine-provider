<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An identifier given by the application, a required association, and a required field that is not audited.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_sheet')]
#[Auditable]
class Sheet
{
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    public Product $product;

    #[ORM\Column]
    #[Ignore]
    public string $lang;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $uuid,
        Product $product,
        string $lang = 'en',
    ) {
        $this->product = $product;
        $this->lang = $lang;
    }
}
