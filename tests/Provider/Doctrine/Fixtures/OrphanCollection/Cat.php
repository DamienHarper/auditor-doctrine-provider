<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class Cat extends Pet {}
