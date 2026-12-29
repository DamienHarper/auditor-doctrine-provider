<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Diagnostic\MappedSuperclass;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Quote extends Document {}
