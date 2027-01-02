<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\Attribute;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Auditing\Attribute\ObsoleteAttributeFinderTest;

/**
 * Finds the entities still marked with the attributes of the previous versions, whose classes are gone. PHP ignores an
 * attribute whose class does not exist: such an entity is no longer audited (Auditable), its ignored fields are audited
 * (Ignore) or its entries readable by all (Security), without an error.
 *
 * @see ObsoleteAttributeFinderTest
 */
final readonly class ObsoleteAttributeFinder
{
    /** Namespaces of the former attributes: auditor up to 3.x, then auditor 4.x and this provider 1.x. */
    private const array NAMESPACES = [
        'DH\Auditor\Provider\Doctrine\Auditing\Annotation\\',
        'DH\Auditor\Provider\Doctrine\Auditing\Attribute\\',
    ];

    public function __construct(private DoctrineProvider $provider) {}

    /**
     * Only reports what changes the audit: the former Auditable of an entity that nothing else audits, the former Ignore
     * and Security of an audited entity (as AttributeLoader, which only reads them on an Auditable entity). An attribute
     * next to its replacement, or whose former class still exists (alias or subclass of the replacement declared by the
     * application), is not reported.
     *
     * @return array<string, list<string>> former attributes (FQCN) keyed by entity
     */
    public function find(): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $audited = $configuration->getEntities();
        $obsolete = [];

        /** @var AuditingService $auditingService */
        foreach ($this->provider->getAuditingServices() as $auditingService) {
            foreach ($auditingService->getEntityManager()->getMetadataFactory()->getAllMetadata() as $metadata) {
                $attributes = $this->findInEntity($metadata->getReflectionClass(), isset($audited[$metadata->getName()]));
                if ([] !== $attributes) {
                    $obsolete[$metadata->getName()] = $attributes;
                }
            }
        }

        ksort($obsolete);

        return $obsolete;
    }

    /**
     * @param \ReflectionClass<object> $reflection
     *
     * @return list<string>
     */
    private function findInEntity(\ReflectionClass $reflection, bool $audited): array
    {
        $formerAuditable = $this->findOnElement($reflection, Auditable::class);
        if ([] === $formerAuditable && [] === $reflection->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF)) {
            return []; // never audited by attributes: the other ones are not read
        }

        $found = [
            ...($audited ? [] : $formerAuditable),
            ...$this->findOnElement($reflection, Security::class),
        ];

        // Ignore is also read on the parent classes
        for ($class = $reflection; false !== $class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                $found = [...$found, ...$this->findOnElement($property, Ignore::class)];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionProperty $element
     * @param class-string                                 $replacement
     *
     * @return list<string>
     */
    private function findOnElement(\ReflectionClass|\ReflectionProperty $element, string $replacement): array
    {
        if ([] !== $element->getAttributes($replacement, \ReflectionAttribute::IS_INSTANCEOF)) {
            return [];
        }

        $shortName = mb_substr($replacement, (int) mb_strrpos($replacement, '\\') + 1);
        $names = \array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->getName(), $element->getAttributes());

        return array_values(array_intersect(
            \array_map(static fn (string $namespace): string => $namespace.$shortName, self::NAMESPACES),
            $names,
        ));
    }
}
