<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes;

use DH\Auditor\Provider\Doctrine\Auditing\Attribute\Ignore;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\MappedSuperclass]
abstract class FormerIgnoreParent
{
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Ignore]
    private string $token = '';
}
