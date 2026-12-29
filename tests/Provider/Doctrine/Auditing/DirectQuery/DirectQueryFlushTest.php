<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\Bundle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\BundleCover;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\BundleItem;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\BundleTag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Statements of a flush that the unit of work does not audit, reported as direct queries.
 *
 * @internal
 */
#[Small]
final class DirectQueryFlushTest extends TestCase
{
    use SchemaSetupTrait;

    /** @var list<array<string, mixed>> */
    private array $logs = [];

    public function testTheStatementsOfEntitiesAndJoinTablesAreNotReported(): void
    {
        $entityManager = $this->provider->getAuditingServiceForEntity(Bundle::class)->getEntityManager();
        $bundle = new Bundle('bundle');
        $item = new BundleItem($bundle, 'item');
        $tag = new BundleTag();
        $bundle->addTag($tag);
        $entityManager->persist($bundle);
        $entityManager->persist($tag);
        $entityManager->flush();

        $bundle->removeItem($item);
        $bundle->replaceTagsWithEmptyCollection();
        $entityManager->flush();

        $entityManager->remove($bundle);
        $entityManager->flush();

        $this->assertSame([], $this->logs);
    }

    public function testTheDeletionOfAReplacedCollectionWithOrphanRemovalIsReported(): void
    {
        $entityManager = $this->provider->getAuditingServiceForEntity(Bundle::class)->getEntityManager();
        $bundle = new Bundle('bundle');
        new BundleItem($bundle, 'item');
        $entityManager->persist($bundle);
        $entityManager->flush();

        // the items are deleted by one DELETE … WHERE bundle_id = ?, without a removal the unit of work would audit
        \Closure::bind(static function (Bundle $bundle): void {
            $bundle->items = new ArrayCollection();
        }, null, Bundle::class)($bundle);
        $entityManager->flush();

        $this->assertCount(1, $this->logs);
        $this->assertSame('inverse_side_deletion_bundle_item', $this->logs[0]['table']);
        $this->assertSame(BundleItem::class, $this->logs[0]['entities']);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration([
            'direct_queries' => Configuration::DIRECT_QUERIES_WARN,
        ]));

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/InverseSideDeletion',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));
        $auditor->registerProvider($this->provider);

        $this->provider->setLogger(new class($this->logs) extends AbstractLogger {
            /**
             * @param list<array<string, mixed>> $logs
             */
            public function __construct(private array &$logs) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = $context;
            }
        });
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Bundle::class => ['enabled' => true],
            BundleItem::class => ['enabled' => true],
            BundleCover::class => ['enabled' => true],
            BundleTag::class => ['enabled' => true],
        ]);
    }
}
