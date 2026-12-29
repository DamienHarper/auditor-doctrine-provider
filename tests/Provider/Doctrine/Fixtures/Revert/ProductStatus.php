<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

enum ProductStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
