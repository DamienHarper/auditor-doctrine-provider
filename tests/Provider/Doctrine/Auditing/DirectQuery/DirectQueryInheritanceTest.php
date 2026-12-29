<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Cat;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\Joined\Dog;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Bike;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Inheritance\SingleTable\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * `direct_queries: 'audit'` on the tables of an inheritance.
 *
 * @internal
 */
#[Small]
final class DirectQueryInheritanceTest extends TestCase
{
    use SchemaSetupTrait;

    public function testTheRowsOfASingleTableInheritanceAreAuditedAsTheirClass(): void
    {
        $entityManager = $this->entityManager();
        foreach ([new Car(), new Bike(), new Vehicle()] as $vehicle) {
            $entityManager->persist($vehicle->setLabel(new \ReflectionClass($vehicle)->getShortName())->setWheels(1));
        }

        $entityManager->flush();
        $connection = $entityManager->getConnection();
        $from = (int) $connection->fetchOne('SELECT MAX(id) FROM vehicle_audit');

        $connection->executeStatement('UPDATE vehicle SET wheels = 9');

        $entries = $connection->fetchAllAssociative('SELECT discriminator, diffs FROM vehicle_audit WHERE id > ? ORDER BY id', [$from]);
        $classes = array_column($entries, 'discriminator');
        sort($classes);
        $this->assertSame([Car::class, Vehicle::class], $classes, 'Bike is not audited.');
        foreach ($entries as $entry) {
            $diffs = json_decode((string) $entry['diffs'], true);
            $this->assertSame(['new' => 9, 'old' => 1], $diffs['changes']['wheels']);
            $this->assertSame($entry['discriminator'], $diffs['source']['class']);
        }
    }

    public function testTheTablesOfAClassTableInheritanceAreRefused(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new Cat()->setLabel('cat'));
        $entityManager->flush();

        $this->expectException(UnauditableQueryException::class);
        $this->expectExceptionMessage('class table inheritance');

        $entityManager->getConnection()->executeStatement("UPDATE animal SET label = 'x'");
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Vehicle::class)->getEntityManager();
    }

    private function createAndInitDoctrineProvider(): void
    {
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration([
            'direct_queries' => Configuration::DIRECT_QUERIES_AUDIT,
        ]));

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/Entity/Inheritance',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));

        $auditor->registerProvider($this->provider);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Vehicle::class => ['enabled' => true],
            Car::class => ['enabled' => true],
            Cat::class => ['enabled' => true],
            Dog::class => ['enabled' => true],
        ]);
    }
}
