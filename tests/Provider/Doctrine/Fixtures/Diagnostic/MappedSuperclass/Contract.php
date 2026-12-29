<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic\MappedSuperclass;

use DH\Auditor\Attribute\Auditable;
use Doctrine\ORM\Mapping as ORM;

#[Auditable]
#[ORM\Entity]
class Contract extends Document {}
