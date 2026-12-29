<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Revert;

use Doctrine\ORM\Id\AbstractIdGenerator;
use Doctrine\ORM\Id\AssignedGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Has Doctrine write the identifiers given to new entities, instead of generating them, until restore(): the metadata
 * may be shared with the entity manager of the application.
 *
 * @internal
 */
final class AssignedIdentifiers
{
    /** @var array<int, array{ClassMetadata<object>, AbstractIdGenerator, ClassMetadata::GENERATOR_TYPE_*}> */
    private array $replaced = [];

    /**
     * @param ClassMetadata<object> $meta
     */
    public function assign(ClassMetadata $meta): void
    {
        if (!$meta->isIdentifierNatural()) {
            $this->replaced[spl_object_id($meta)] = [$meta, $meta->idGenerator, $meta->generatorType];
            $meta->setIdGenerator(new AssignedGenerator());
            $meta->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_NONE);
        }
    }

    public function restore(): void
    {
        foreach ($this->replaced as [$meta, $generator, $type]) {
            $meta->setIdGenerator($generator);
            $meta->setIdGeneratorType($type);
        }

        $this->replaced = [];
    }
}
