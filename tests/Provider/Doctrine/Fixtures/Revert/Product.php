<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;

/**
 * A field of each kind.
 */
#[ORM\Entity]
#[ORM\Table(name: 'revert_product')]
#[Auditable]
class Product
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public ?int $id = null;

    #[ORM\Column(length: 20, enumType: ProductStatus::class)]
    public ProductStatus $status = ProductStatus::Draft;

    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    public string $price = '0.00';

    #[ORM\Column]
    public float $weight = 0.0;

    #[ORM\Column]
    public bool $available = false;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    public ?int $views = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $releasedOn = null;

    /** @var null|array<string, mixed> */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    public ?array $options = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::SIMPLE_ARRAY, nullable: true)]
    public array $codes = [];

    #[ORM\Embedded]
    public Size $size;

    #[ORM\Column(nullable: true)]
    #[Mask]
    public ?string $secret = null;

    #[ORM\Column(nullable: true)]
    #[Ignore]
    public ?string $note = null;

    #[ORM\Column(type: Types::BINARY, length: 16, nullable: true)]
    public mixed $hash = null;

    #[ORM\Column(type: NonceType::NAME, nullable: true)]
    public ?string $token = 'none';

    #[ORM\Column(length: 20, unique: true, nullable: true)]
    public ?string $sku = null;

    #[ORM\Column(length: 4, nullable: true)]
    #[Mask]
    public ?string $pin = '0000';

    #[ORM\Column(length: 2, nullable: true)]
    public ?string $origin = 'FR';

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $soldAt = null;

    /** Written by the Gedmo listener in the tests that register it, by the tests themselves otherwise. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Gedmo\Timestampable(on: 'update')]
    public ?\DateTimeImmutable $updatedAt = null;

    /** Written by the Gedmo listener in the test that registers it. */
    #[ORM\Column(nullable: true)]
    #[Gedmo\Blameable(on: 'update')]
    public ?string $updatedBy = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    public int $version = 1;

    public function __construct()
    {
        $this->size = new Size();
    }
}
