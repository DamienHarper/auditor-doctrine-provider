<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic\MappedSuperclass;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Its attribute is not inherited.
 */
#[Auditable]
#[ORM\MappedSuperclass]
abstract class Document
{
    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    public ?int $id = null;

    #[ORM\Embedded]
    public Period $period;
}
