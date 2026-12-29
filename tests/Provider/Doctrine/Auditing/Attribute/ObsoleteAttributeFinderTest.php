<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\Attribute;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;
use DH\Auditor\Provider\Doctrine\Auditing\Attribute\ObsoleteAttributeFinder;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerAnnotationEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerIgnoreEntity;
use DH\Auditor\Tests\Provider\Doctrine\Traits\DoctrineProviderTrait;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ObsoleteAttributeFinderTest extends TestCase
{
    use DoctrineProviderTrait;

    public function testCurrentAttributesAreNotReported(): void
    {
        $this->assertSame([], new ObsoleteAttributeFinder($this->createDoctrineProvider())->find());
    }

    /**
     * Left out: BothAttributesEntity, which has the former attribute and its replacement, and NeverAuditedEntity, whose
     * former #[Ignore] was never read.
     */
    public function testFormerAttributesAreFound(): void
    {
        $this->assertSame([
            FormerAnnotationEntity::class => [
                'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable',
                'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Security',
                'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore',
            ],
            FormerIgnoreEntity::class => [
                'DH\Auditor\Provider\Doctrine\Auditing\Attribute\Ignore',
            ],
        ], new ObsoleteAttributeFinder($this->createProviderWithFormerAttributes())->find());
    }

    /**
     * The "entities" option audits the entity: its former #[Auditable] is harmless, but not the attributes read with it.
     */
    public function testFormerAuditableOfAConfiguredEntityIsNotReported(): void
    {
        $provider = $this->createProviderWithFormerAttributes();
        $provider->getConfiguration()->setEntities([FormerAnnotationEntity::class => ['enabled' => true]]);

        $this->assertSame([
            'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Security',
            'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore',
        ], new ObsoleteAttributeFinder($provider)->find()[FormerAnnotationEntity::class]);
    }

    /**
     * An application may keep the former class names alive: the attributes are then read as before.
     */
    #[RunInSeparateProcess]
    public function testAliasedFormerAttributeIsNotReported(): void
    {
        foreach (['Auditable' => Auditable::class, 'Ignore' => Ignore::class, 'Security' => Security::class] as $name => $class) {
            class_alias($class, 'DH\Auditor\Provider\Doctrine\Auditing\Annotation\\'.$name);
        }

        $this->assertSame([FormerIgnoreEntity::class], array_keys(new ObsoleteAttributeFinder($this->createProviderWithFormerAttributes())->find()));
    }

    private function createProviderWithFormerAttributes(): DoctrineProvider
    {
        $provider = $this->createDoctrineProvider();
        $provider->registerAuditingService(new AuditingService('obsolete', $this->createEntityManager([
            __DIR__.'/../../Fixtures/ObsoleteAttributes',
        ], 'obsolete', ['driver' => 'pdo_sqlite', 'memory' => true])));

        return $provider;
    }
}
