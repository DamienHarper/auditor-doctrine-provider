<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\ValueSide;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Root\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Root\Owner;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The "fieldValues" criterion on a to-one association to an entity whose identifier is not "id".
 *
 * @internal
 */
#[Small]
final class FieldValueAssociationTest extends TestCase
{
    use ReaderTrait;
    use SchemaSetupTrait;

    public function testTheTargetIsComparedWithItsIdentifier(): void
    {
        $entityManager = $this->entityManager();
        $car = new Car('car', new Owner('ACME', 'Acme'));
        $entityManager->persist($car->owner);
        $entityManager->persist($car);
        $entityManager->flush();

        $car->owner = new Owner('GLOBEX', 'Globex');
        $entityManager->persist($car->owner);
        $entityManager->flush();

        $this->assertSame(['insert'], $this->types(new FieldValue('owner', 'ACME')), 'The owner is identified by its code.');
        $this->assertSame(['update'], $this->types(new FieldValue('owner', 'ACME', ValueSide::Old)));
        $this->assertSame(['update'], $this->types(new FieldValue('owner', 'GLOBEX')));
        $this->assertSame([], $this->types(new FieldValue('owner', 'Acme')), 'Not by its label.');
    }

    /**
     * @return list<string>
     */
    private function types(FieldValue $value): array
    {
        return \array_map(static fn (Entry $entry): string => $entry->type, $this->createReader()->find(new EntryCriteria(entities: [Car::class], fieldValues: [$value]))->entries);
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Car::class)->getEntityManager();
    }

    private function createAndInitDoctrineProvider(): void
    {
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration());

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/Root',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));

        $auditor->registerProvider($this->provider);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([Car::class => ['enabled' => true]]);
    }
}
