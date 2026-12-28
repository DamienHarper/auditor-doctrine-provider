<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\Attribute;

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

    private const string REPLACEMENT_NAMESPACE = 'DH\Auditor\Attribute\\';

    private const array NAMES = ['Auditable', 'Ignore', 'Security'];

    public function __construct(private DoctrineProvider $provider) {}

    /**
     * An attribute that stands next to its replacement (code made ready for both versions) is not reported.
     *
     * @return array<string, list<string>> former attributes (FQCN) keyed by entity
     */
    public function find(): array
    {
        $obsolete = [];

        /** @var AuditingService $auditingService */
        foreach ($this->provider->getAuditingServices() as $auditingService) {
            foreach ($auditingService->getEntityManager()->getMetadataFactory()->getAllMetadata() as $metadata) {
                if ($metadata->isMappedSuperclass) {
                    continue; // read with the entities that extend it
                }

                $attributes = $this->findInClass($metadata->getReflectionClass());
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
    private function findInClass(\ReflectionClass $reflection): array
    {
        $found = [];

        // Auditable and Security are read on the entity itself, Ignore on its parent classes too
        for ($class = $reflection; false !== $class; $class = $class->getParentClass()) {
            $elements = $class === $reflection ? [$class, ...$class->getProperties()] : $class->getProperties();
            foreach ($elements as $element) {
                $found = [...$found, ...$this->findOnElement($element)];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionProperty $element
     *
     * @return list<string>
     */
    private function findOnElement(\ReflectionClass|\ReflectionProperty $element): array
    {
        $names = array_map(static fn (\ReflectionAttribute $attribute): string => $attribute->getName(), $element->getAttributes());

        $found = [];
        foreach (self::NAMESPACES as $namespace) {
            foreach (self::NAMES as $name) {
                if (\in_array($namespace.$name, $names, true) && !\in_array(self::REPLACEMENT_NAMESPACE.$name, $names, true)) {
                    $found[] = $namespace.$name;
                }
            }
        }

        return $found;
    }
}
