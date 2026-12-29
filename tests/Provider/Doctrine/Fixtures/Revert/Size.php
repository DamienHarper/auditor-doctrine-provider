<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
class Size
{
    #[ORM\Column(nullable: true)]
    public ?int $width = null;

    #[ORM\Column(nullable: true)]
    public ?int $height = null;
}
