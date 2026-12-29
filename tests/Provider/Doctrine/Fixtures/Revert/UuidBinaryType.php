<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use Symfony\Component\Uid\Uuid;

/**
 * Behaves as the "uuid_binary" type of ramsey/uuid-doctrine: a text is a value to write, never a value read.
 */
final class UuidBinaryType extends Type
{
    public const string NAME = 'uuid_binary';

    public static function register(): void
    {
        if (!Type::hasType(self::NAME)) {
            Type::addType(self::NAME, self::class);
        }
    }

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getBinaryTypeDeclarationSQL(['length' => 16, 'fixed' => true]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Uuid
    {
        $value = \is_resource($value) ? stream_get_contents($value) : $value;
        if (null === $value || $value instanceof Uuid) {
            return $value;
        }

        return \is_string($value) && 16 === mb_strlen($value, '8bit') ? Uuid::fromBinary($value) : throw new ConversionException('Not the bytes of a UUID.');
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $value instanceof Uuid || \is_string($value) ? Uuid::fromString((string) $value)->toBinary() : null;
    }

    public function getBindingType(): ParameterType
    {
        return ParameterType::BINARY;
    }
}
