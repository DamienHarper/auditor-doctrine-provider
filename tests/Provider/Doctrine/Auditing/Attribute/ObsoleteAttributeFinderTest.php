<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\Attribute;

use DH\Auditor\Provider\Doctrine\Auditing\Attribute\ObsoleteAttributeFinder;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerAnnotationEntity;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\ObsoleteAttributes\FormerIgnoreEntity;
use DH\Auditor\Tests\Provider\Doctrine\Traits\DoctrineProviderTrait;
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
     * BothAttributesEntity, which has the former attribute and its replacement, is audited: it is left out.
     */
    public function testFormerAttributesAreFound(): void
    {
        $provider = $this->createDoctrineProvider();
        $provider->registerAuditingService(new AuditingService('obsolete', $this->createEntityManager([
            __DIR__.'/../../Fixtures/ObsoleteAttributes',
        ], 'obsolete', ['driver' => 'pdo_sqlite', 'memory' => true])));

        $this->assertSame([
            FormerAnnotationEntity::class => [
                'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Auditable',
                'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Security',
                'DH\Auditor\Provider\Doctrine\Auditing\Annotation\Ignore',
            ],
            FormerIgnoreEntity::class => [
                'DH\Auditor\Provider\Doctrine\Auditing\Attribute\Ignore',
            ],
        ], new ObsoleteAttributeFinder($provider)->find());
    }
}
