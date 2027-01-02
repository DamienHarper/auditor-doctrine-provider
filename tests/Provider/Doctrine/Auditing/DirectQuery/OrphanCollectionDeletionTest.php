<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorConnection;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorDriver;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectWrite;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\Bundle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\BundleCover;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\BundleItem;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\InverseSideDeletion\BundleTag;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Badge;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Car;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Cat;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Note;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Owner;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Part;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Pet;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Sticker;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\OrphanCollection\Vehicle;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Revert\UuidBinaryType;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\StatementLog;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The elements of a replaced collection with orphanRemoval, which the ORM deletes by one DELETE … WHERE <foreign key>
 * = ? without removing them from the unit of work, get the remove entries of the flush.
 *
 * @internal
 */
#[Small]
final class OrphanCollectionDeletionTest extends TestCase
{
    use SchemaSetupTrait;

    private const string ITEM_AUDIT = 'inverse_side_deletion_bundle_item_audit';

    /** @var list<array{string, array<string, mixed>}> */
    private array $logs = [];

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var array<class-string, array<string, mixed>> */
    private array $entities = [
        Bundle::class => ['enabled' => true],
        BundleItem::class => ['enabled' => true],
        BundleCover::class => ['enabled' => true],
        BundleTag::class => ['enabled' => true],
        Owner::class => ['enabled' => true],
        Part::class => ['enabled' => true],
        Note::class => ['enabled' => true],
        Badge::class => ['enabled' => true],
        Pet::class => ['enabled' => true],
        Cat::class => ['enabled' => true],
        Vehicle::class => ['enabled' => true],
        Car::class => ['enabled' => true],
    ];

    public function testTheElementsOfAReplacedCollectionGetARemoveEntry(): void
    {
        [$bundle, $items] = $this->bundleWith('first', 'second');

        $this->replaceItems($bundle);
        $this->entityManager()->flush();

        $removals = $this->removals();
        $this->assertSame($this->sorted($items), $this->sorted(array_column($removals, 'object_id')));
        foreach ($removals as $removal) {
            $this->assertArrayNotHasKey('direct', $removal['diffs'], 'The entries are those of the flush.');
            $this->assertSame(BundleItem::class, $removal['diffs']['source']['class']);
        }

        $this->assertSame([], $this->logs, 'Nothing is reported: direct queries are ignored by default.');
        $this->assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM inverse_side_deletion_bundle_item'));
    }

    public function testTheElementsOfACollectionNotLoadedAreReadFromTheDatabase(): void
    {
        [$bundle, $items] = $this->bundleWith('first', 'second', 'third');
        $entityManager = $this->entityManager();
        $entityManager->clear();

        $bundle = $entityManager->find(Bundle::class, $bundle->getId());
        $this->assertInstanceOf(Bundle::class, $bundle);
        $this->replaceItems($bundle);
        $entityManager->flush();

        $this->assertSame($this->sorted($items), $this->sorted(array_column($this->removals(), 'object_id')));
    }

    public function testAnElementTheFlushRemovesItselfHasOneEntry(): void
    {
        foreach ([false, true] as $inATransaction) {
            [$bundle, $items] = $this->bundleWith('first', 'second');
            $entityManager = $this->entityManager();
            $first = $entityManager->find(BundleItem::class, (int) $items[0]);
            $this->assertInstanceOf(BundleItem::class, $first);
            $connection = $entityManager->getConnection();
            if ($inATransaction) {
                $connection->beginTransaction();
            }

            $this->replaceItems($bundle);
            $entityManager->remove($first);
            $entityManager->flush();
            if ($inATransaction) {
                $this->assertNull($this->driver()->getCollectionDeletions(), 'Not after the flush, inside the transaction.');
                $connection->commit();
            }

            $this->assertSame($this->sorted($items), $this->sorted(array_column($this->removals(), 'object_id')), $inATransaction ? 'In a transaction' : 'Alone');
            $this->rebuild([]);
        }
    }

    public function testADirectDeleteOfAnEntityToRemoveIsAudited(): void
    {
        $this->rebuild(['direct_queries' => Configuration::DIRECT_QUERIES_AUDIT]);
        [, $items] = $this->bundleWith('first');
        $entityManager = $this->entityManager();
        $first = $entityManager->find(BundleItem::class, (int) $items[0]);
        $this->assertInstanceOf(BundleItem::class, $first);

        $entityManager->remove($first);
        $entityManager->createQuery('DELETE FROM '.BundleItem::class.' i WHERE i.id = :id')->setParameter('id', $items[0])->execute();

        $removals = $this->removals();
        $this->assertSame($items, array_column($removals, 'object_id'));
        $this->assertTrue($removals[0]['diffs']['direct'] ?? false, 'Not a collection of a flush.');

        // soft deleted by a flush of the transaction, then deleted by a direct query: two removals
        $owner = new Owner();
        $note = new Note($owner);
        $entityManager->persist($owner);
        $entityManager->flush();
        $connection = $entityManager->getConnection();
        $connection->beginTransaction();
        $entityManager->remove($note);
        $entityManager->flush();
        $entityManager->createQuery('DELETE FROM '.Note::class.' n WHERE n.id = :id')->setParameter('id', $note->getId())->execute();
        $connection->commit();

        $diffs = \array_map(static fn (string $diffs): mixed => json_decode($diffs, true)['direct'] ?? false, $connection->fetchFirstColumn("SELECT diffs FROM orphan_collection_note_audit WHERE type = 'remove' ORDER BY id"));
        $this->assertSame([false, true], $diffs);
    }

    public function testADirectDeleteOfAListenerOfAnEntityTheFlushRemoves(): void
    {
        $this->rebuild(['direct_queries' => Configuration::DIRECT_QUERIES_AUDIT]);
        [, $items] = $this->bundleWith('first');
        $entityManager = $this->entityManager();
        $first = $entityManager->find(BundleItem::class, (int) $items[0]);
        $this->assertInstanceOf(BundleItem::class, $first);
        $entityManager->getEventManager()->addEventListener(Events::onFlush, new readonly class($items[0]) {
            public function __construct(private string $id) {}

            public function onFlush(OnFlushEventArgs $args): void
            {
                $args->getObjectManager()->createQuery('DELETE FROM '.BundleItem::class.' i WHERE i.id = :id')->setParameter('id', $this->id)->execute();
            }
        });

        $entityManager->remove($first);
        $entityManager->flush();

        $this->assertSame([false, true], \array_map(static fn (array $row): bool => $row['diffs']['direct'] ?? false, $this->removals()), 'The removal of the flush, and the direct query that deleted the row.');
    }

    public function testOnlyACollectionWithOrphanRemovalOfAnAuditedEntityIsWatched(): void
    {
        $this->entities = array_diff_key($this->entities, [Pet::class => true]) + [Sticker::class => ['enabled' => true]];
        $this->rebuild([]);
        $entityManager = $this->entityManager();
        $owner = new Owner();
        new Pet($owner);
        new Sticker($owner);
        $owner->add('favourites', new Badge($owner));
        $entityManager->persist($owner);
        $entityManager->flush();
        $armed = $this->armedAtOnFlush();

        $owner->replace('stickers');
        $entityManager->flush();
        $owner->replace('favourites');
        $entityManager->flush();
        $owner->replace('pets');
        $entityManager->flush();

        $this->assertSame([false, false, true], $armed->getArrayCopy(), 'Without orphanRemoval, many-to-many, an audited subclass.');
    }

    public function testTheEntriesShareTheTransactionOfTheFlush(): void
    {
        [$bundle] = $this->bundleWith('first');
        $tag = new BundleTag();
        $this->entityManager()->persist($tag);

        $this->replaceItems($bundle);
        $bundle->addTag($tag);
        $this->entityManager()->flush();

        $removals = $this->removals();
        $this->assertCount(1, $removals);
        // the association of the tag, the last entry of the bundle
        $association = $this->entityManager()->getConnection()->fetchAssociative('SELECT type, transaction_id FROM inverse_side_deletion_bundle_audit ORDER BY id DESC');
        $this->assertSame(['type' => 'associate', 'transaction_id' => $removals[0]['transaction_id']], $association);
    }

    public function testNothingIsWrittenWhenTheTransactionIsRolledBack(): void
    {
        [$bundle] = $this->bundleWith('first');
        $connection = $this->entityManager()->getConnection();

        $connection->beginTransaction();
        $this->replaceItems($bundle);
        $this->entityManager()->flush();
        $connection->rollBack();

        $this->assertSame([], $this->removals());

        // the next commit does not write them either
        $this->entityManager()->persist(new BundleTag());
        $this->entityManager()->flush();
        $this->assertSame([], $this->removals());
    }

    public function testADirectDeleteAfterTheFlushIsStillIgnored(): void
    {
        [$bundle] = $this->bundleWith('first');
        $this->replaceItems($bundle);
        $this->entityManager()->flush();
        $this->assertCount(1, $this->removals());

        $other = new Bundle('other');
        new BundleItem($other, 'item');
        $this->entityManager()->persist($other);
        $this->entityManager()->flush();

        $this->entityManager()->createQuery('DELETE FROM '.BundleItem::class.' i')->execute();

        $this->assertCount(1, $this->removals(), 'Only the statement of the flush was expected.');
        $this->assertSame([], $this->logs);
    }

    public function testTheDirectQueriesModesDoNotMarkThem(): void
    {
        foreach ([[Configuration::DIRECT_QUERIES_WARN, Configuration::DIRECT_QUERIES_UNSUPPORTED_THROW], [Configuration::DIRECT_QUERIES_AUDIT, Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG]] as [$mode, $unsupported]) {
            $this->rebuild(['direct_queries' => $mode, 'direct_queries_unsupported' => $unsupported]);
            [$bundle, $items] = $this->bundleWith('first');
            $events = new \ArrayObject();
            $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event) use ($events): void {
                $events[] = $event;
            });

            $this->replaceItems($bundle);
            $this->entityManager()->flush();

            $removals = $this->removals();
            $this->assertSame($items, array_column($removals, 'object_id'), $mode);
            $this->assertArrayNotHasKey('direct', $removals[0]['diffs'], $mode);
            $this->assertSame([], $this->logs, $mode.': not a direct query any more.');
            $this->assertCount(0, $events, $mode.': no event of a direct query.');
        }
    }

    public function testAnElementNotAuditedGetsNoEntry(): void
    {
        $this->entities = [Bundle::class => ['enabled' => true], BundleTag::class => ['enabled' => true]];
        $this->rebuild([]);
        [$bundle] = $this->bundleWith('first');
        $armed = $this->armedAtOnFlush();

        $this->replaceItems($bundle);
        $this->entityManager()->flush();

        $this->assertSame([false], $armed->getArrayCopy(), 'The elements are not audited: nothing to watch.');
        $this->assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM inverse_side_deletion_bundle_item'));
        $this->assertSame([], $this->logs);
    }

    public function testTheFullSnapshotOfARemovalIsKept(): void
    {
        $this->rebuild(['full_snapshot_on_remove' => true]);
        [$bundle] = $this->bundleWith('first');

        $this->replaceItems($bundle);
        $this->entityManager()->flush();

        $changes = $this->removals()[0]['diffs']['changes'] ?? null;
        $this->assertIsArray($changes);
        $label = $changes['label'] ?? null;
        $this->assertIsArray($label);
        ksort($label);
        $this->assertSame(['new' => null, 'old' => 'first'], $label);
    }

    public function testElementsThatCannotBeReadAreLoggedNeverRefused(): void
    {
        foreach ([Configuration::DIRECT_QUERIES_IGNORE, Configuration::DIRECT_QUERIES_AUDIT] as $mode) {
            // throw is the default of direct_queries_unsupported: a flush still never fails for its collections
            $this->rebuild(['direct_queries' => $mode]);
            $entityManager = $this->entityManager();
            $owner = new Owner();
            new Part($owner);
            new Vehicle($owner);
            new Car($owner);
            $entityManager->persist($owner);
            $entityManager->flush();

            $owner->replace('parts');
            $owner->replace('vehicles');
            $entityManager->flush();

            $connection = $entityManager->getConnection();
            foreach (['orphan_collection_part', 'orphan_collection_vehicle', 'orphan_collection_car'] as $table) {
                $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table), $mode.': '.$table);
                $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM '.$table."_audit WHERE type = 'remove'"), $mode.': '.$table);
            }

            // the ORM deletes the elements of a class table inheritance from each of its tables: one warning per table
            $reasons = array_column(array_column($this->logs, 1), 'reason', 'table');
            ksort($reasons);
            $this->assertSame([
                'orphan_collection_car' => 'the entity uses class table inheritance (JOINED): its rows span several tables',
                'orphan_collection_part' => 'the identifier of the entity is an association (derived identity)',
                'orphan_collection_vehicle' => 'the entity uses class table inheritance (JOINED): its rows span several tables',
            ], $reasons, $mode);
            $this->assertStringContainsString('replaced collection with orphanRemoval', $this->logs[0][0]);
        }

        // an empty collection replaced deletes nothing: nothing to tell
        $this->logs = [];
        $empty = new Owner();
        $this->entityManager()->persist($empty);
        $this->entityManager()->flush();
        $empty->replace('parts');
        $this->entityManager()->flush();
        $this->assertSame([], $this->logs);
    }

    public function testTheElementsAreReadOnceWithoutRowLimit(): void
    {
        $this->rebuild(['direct_queries' => Configuration::DIRECT_QUERIES_AUDIT, 'direct_queries_max_rows' => 1]);
        [$bundle, $items] = $this->bundleWith('first', 'second');
        $pdo = $this->entityManager()->getConnection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $pdo);
        $log = StatementLog::attach($pdo);

        try {
            $this->replaceItems($bundle);
            $this->entityManager()->flush();
        } finally {
            StatementLog::detach($pdo);
        }

        $this->assertSame($this->sorted($items), $this->sorted(array_column($this->removals(), 'object_id')), 'direct_queries_max_rows does not apply.');
        $this->assertSame(['prepared' => 1, 'executed' => 1], $log->counts()['SELECT inverse_side_deletion_bundle_item'] ?? null, 'Read once: a DELETE that deleted every row read is not read again.');
    }

    public function testTheElementsOfAnEntityNotAuditedAreNotRead(): void
    {
        $this->entities[BundleItem::class] = ['enabled' => false];
        $this->rebuild([]);
        [$bundle] = $this->bundleWith('first');
        $owner = new Owner();
        new Part($owner);
        $this->entityManager()->persist($owner);
        $this->entityManager()->flush();
        $pdo = $this->entityManager()->getConnection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $pdo);
        $log = StatementLog::attach($pdo);

        try {
            // the parts make the flush watch its collection deletions
            $this->replaceItems($bundle);
            $owner->replace('parts');
            $this->entityManager()->flush();
        } finally {
            StatementLog::detach($pdo);
        }

        $this->assertNull($log->firstExecution('SELECT inverse_side_deletion_bundle_item'));
        $this->assertNotNull($log->firstExecution('DELETE inverse_side_deletion_bundle_item'));
    }

    /**
     * Elements added between the read and the DELETE (another transaction, under READ COMMITTED) were deleted without
     * being read: none of them gets an entry, and the flush is not refused.
     */
    public function testElementsThatStartMatchingAfterTheReadAreLogged(): void
    {
        [$bundle] = $this->bundleWith('first');
        $connection = $this->entityManager()->getConnection();
        $connection->getNativeConnection();
        $driverConnection = new \ReflectionProperty(Connection::class, '_conn')->getValue($connection);
        $this->assertInstanceOf(AuditorConnection::class, $driverConnection);
        $sql = 'DELETE FROM inverse_side_deletion_bundle_item WHERE bundle_id = ?';
        $write = $this->provider->getDirectQueryAuditor()->inspect($driverConnection, $sql, true)?->asCollectionDeletion($this->entityManager());
        $this->assertInstanceOf(DirectWrite::class, $write);

        $connection->beginTransaction();
        $deleted = $this->provider->getDirectQueryAuditor()->run($write, static function () use ($connection, $bundle, $sql): int {
            $connection->insert('inverse_side_deletion_bundle_item', ['bundle_id' => $bundle->getId(), 'label' => 'later']);

            return (int) $connection->executeStatement($sql, [$bundle->getId()]);
        }, [1 => $bundle->getId()]);
        $connection->commit();

        $this->assertSame(2, $deleted);
        $this->assertSame([(string) $bundle->getItems()->first()?->getId()], array_column($this->removals(), 'object_id'), 'The row read is deleted: it has its entry.');
        $this->assertCount(1, $this->logs);
        $this->assertSame('it changed 2 rows, 1 of them read before it ran: rows started matching its condition in between', $this->logs[0][1]['reason']);
        $this->assertSame(2, $this->logs[0][1]['rows']);
    }

    public function testOnlyAFlushThatDeletesSuchACollectionIsWatched(): void
    {
        [$bundle] = $this->bundleWith('first', 'second');
        $tag = new BundleTag();
        $bundle->addTag($tag);
        $this->entityManager()->persist($tag);
        $this->entityManager()->flush();
        $armed = $this->armedAtOnFlush();

        $bundle->replaceTagsWithEmptyCollection();
        $this->entityManager()->flush();
        $bundle->removeItem($bundle->getItems()->first() ?: throw new \LogicException());
        $this->entityManager()->flush();
        $this->replaceItems($bundle);
        $this->entityManager()->flush();

        $this->assertSame([false, false, true], $armed->getArrayCopy(), 'A join table, an orphan removed by the unit of work, a replaced collection.');
        $this->assertNull($this->driver()->getCollectionDeletions(), 'Not after the flush.');
    }

    public function testAFailedFlushIsNotWatchedAnyMore(): void
    {
        foreach ([false, true] as $inATransaction) {
            [$bundle, $items] = $this->bundleWith('first');
            $entityManager = $this->entityManager();
            $connection = $entityManager->getConnection();
            if ($inATransaction) {
                $connection->beginTransaction();
            }

            // the DELETE of the collection runs first, then a listener of the INSERT of the tag fails
            $this->replaceItems($bundle);
            $tag = new BundleTag();
            $bundle->addTag($tag);
            $entityManager->persist($tag);
            $listener = new class {
                public function postPersist(): never
                {
                    throw new \RuntimeException('postPersist');
                }
            };
            $entityManager->getEventManager()->addEventListener(Events::postPersist, $listener);

            try {
                $entityManager->flush();
                $this->fail('The flush fails.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('postPersist', $exception->getMessage());
                $this->assertNull($this->driver()->getCollectionDeletions(), 'Its transaction or savepoint was rolled back.');
            }

            $entityManager->getEventManager()->removeEventListener(Events::postPersist, $listener);

            if ($inATransaction) {
                $connection->commit();
            }

            $this->assertSame([], $this->removals());
            $this->assertSame($items, \array_map(\strval(...), $connection->fetchFirstColumn('SELECT id FROM inverse_side_deletion_bundle_item WHERE bundle_id = ?', [$bundle->getId()])), 'Rolled back.');
            $this->rebuild([]);
        }
    }

    public function testADeleteOfAListenerDuringSuchAFlushIsADirectQuery(): void
    {
        foreach ([Configuration::DIRECT_QUERIES_IGNORE, Configuration::DIRECT_QUERIES_WARN] as $mode) {
            $this->rebuild(['direct_queries' => $mode]);
            [$bundle, $items] = $this->bundleWith('first');
            [, $others] = $this->bundleWith('other');
            $entityManager = $this->entityManager();
            $listener = new readonly class($others[0]) {
                public function __construct(private string $id) {}

                public function onFlush(OnFlushEventArgs $args): void
                {
                    $args->getObjectManager()->createQuery('DELETE FROM '.BundleItem::class.' i WHERE i.id = :id')->setParameter('id', $this->id)->execute();
                }
            };
            $entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);

            $this->replaceItems($bundle);
            $entityManager->flush();
            $entityManager->getEventManager()->removeEventListener(Events::onFlush, $listener);

            $this->assertSame($items, array_column($this->removals(), 'object_id'), $mode.': the element of the collection only.');
            $this->assertCount(Configuration::DIRECT_QUERIES_WARN === $mode ? 1 : 0, $this->logs, $mode);
        }
    }

    public function testTheFlushOfAnotherEntityManagerOnTheConnection(): void
    {
        $other = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/InverseSideDeletion',
            __DIR__.'/../../Fixtures/OrphanCollection',
        ]);
        $this->provider->registerAuditingService(new AuditingService('other', $other));
        $this->entityManager()->getConnection()->getNativeConnection();
        $bundle = new Bundle('bundle');
        $first = new BundleItem($bundle, 'first');
        new BundleItem($bundle, 'second');
        $other->persist($bundle);
        $other->flush();

        $tag = new BundleTag();
        $other->persist($tag);
        $this->replaceItems($bundle);
        $bundle->addTag($tag);
        $other->remove($first);
        $other->flush();

        $removals = $this->removals();
        $this->assertCount(2, $removals, 'One entry each: the element removed explicitly is told apart in the unit of work of the flush.');
        $this->assertSame([$removals[0]['transaction_id']], array_values(array_unique([...array_column($removals, 'transaction_id'), ...$other->getConnection()->fetchFirstColumn("SELECT transaction_id FROM inverse_side_deletion_bundle_audit WHERE type = 'associate' ORDER BY id DESC LIMIT 1")])), 'The transaction of that flush.');
    }

    public function testAnIdentifierThatIsAnObject(): void
    {
        $entityManager = $this->entityManager();
        $owner = new Owner();
        $first = new Badge($owner);
        $second = new Badge($owner);
        $entityManager->persist($owner);
        $entityManager->flush();

        $owner->replace('badges');
        $entityManager->remove($first);
        $entityManager->flush();

        $removed = $entityManager->getConnection()->fetchFirstColumn("SELECT object_id FROM orphan_collection_badge_audit WHERE type = 'remove'");
        $this->assertSame($this->sorted([(string) $first->getId(), (string) $second->getId()]), $this->sorted(\array_map(\strval(...), $removed)));
    }

    public function testASoftDeletedElement(): void
    {
        $entityManager = $this->entityManager();
        $owner = new Owner();
        $first = new Note($owner);
        $second = new Note($owner);
        $entityManager->persist($owner);
        $entityManager->flush();

        // Gedmo turns the removal of the first one into an update, after which the DELETE of the collection deletes it
        $owner->replace('notes');
        $entityManager->remove($first);
        $entityManager->flush();

        $removed = $entityManager->getConnection()->fetchFirstColumn("SELECT object_id FROM orphan_collection_note_audit WHERE type = 'remove'");
        $this->assertSame($this->sorted([(string) $first->getId(), (string) $second->getId()]), $this->sorted(\array_map(\strval(...), $removed)));
    }

    public function testASingleTableInheritance(): void
    {
        foreach ([[Pet::class, Cat::class], [Cat::class]] as $audited) {
            $this->entities = array_diff_key($this->entities, [Pet::class => true, Cat::class => true]) + array_fill_keys($audited, ['enabled' => true]);
            $this->rebuild([]);
            $entityManager = $this->entityManager();
            $owner = new Owner();
            $pet = new Pet($owner);
            $cat = new Cat($owner);
            $entityManager->persist($owner);
            $entityManager->flush();

            $owner->replace('pets');
            $entityManager->flush();

            // the ORM deletes the rows of the discriminator value of the target class only (the cat stays): the entries
            // follow the DELETE, whose condition on the discriminator is read with the others
            $connection = $entityManager->getConnection();
            $this->assertSame([(string) $cat->getId()], \array_map(\strval(...), $connection->fetchFirstColumn('SELECT id FROM orphan_collection_pet')));
            $removed = $connection->fetchAllNumeric("SELECT object_id, discriminator FROM orphan_collection_pet_audit WHERE type = 'remove'");
            $expected = Pet::class === $audited[0] ? [[(string) $pet->getId(), Pet::class]] : [];
            $this->assertSame($expected, \array_map(static fn (array $row): array => \array_map(\strval(...), $row), $removed), 'Audited: '.implode(', ', $audited));
        }
    }

    public function testTheRootsOfTheElements(): void
    {
        $this->entities[BundleItem::class] = ['enabled' => true, 'roots' => ['bundle']];
        $this->rebuild([]);
        [$bundle, $items] = $this->bundleWith('first');

        $this->replaceItems($bundle);
        $this->entityManager()->flush();

        $roots = $this->entityManager()->getConnection()->fetchAllNumeric('SELECT a.root_id, a.object_id FROM audit_root a JOIN '.self::ITEM_AUDIT." e ON e.transaction_id = a.transaction_id AND e.object_id = a.object_id WHERE e.type = 'remove'");
        $this->assertSame([[(string) $bundle->getId(), $items[0]]], \array_map(static fn (array $row): array => \array_map(\strval(...), $row), $roots));
    }

    /**
     * A bundle saved with items, and the identifiers of the items.
     *
     * @return array{Bundle, list<string>}
     */
    private function bundleWith(string ...$labels): array
    {
        $bundle = new Bundle('bundle');
        $items = \array_map(static fn (string $label): BundleItem => new BundleItem($bundle, $label), $labels);
        $this->entityManager()->persist($bundle);
        $this->entityManager()->flush();

        return [$bundle, \array_map(static fn (BundleItem $item): string => (string) $item->getId(), $items)];
    }

    /**
     * Replaces the items of the bundle by an empty collection: the ORM deletes the former ones by one statement.
     */
    private function replaceItems(Bundle $bundle): void
    {
        \Closure::bind(static function (Bundle $bundle): void {
            $bundle->items = new ArrayCollection();
        }, null, Bundle::class)($bundle);
    }

    /**
     * The remove entries of the items, with their decoded diffs.
     *
     * @return list<array<string, mixed>>
     */
    private function removals(): array
    {
        $rows = $this->entityManager()->getConnection()->fetchAllAssociative('SELECT * FROM '.self::ITEM_AUDIT." WHERE type = 'remove' ORDER BY id");

        return \array_map(static function (array $row): array {
            $row['diffs'] = json_decode((string) $row['diffs'], true);
            $row['object_id'] = (string) $row['object_id'];

            return $row;
        }, $rows);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * Whether the driver expects the DELETE of a collection, at the onFlush of each flush from now on.
     *
     * @return \ArrayObject<int, bool>
     */
    private function armedAtOnFlush(): \ArrayObject
    {
        $armed = new \ArrayObject();
        $driver = $this->driver();
        // after the listener of the provider
        $this->entityManager()->getEventManager()->addEventListener([Events::onFlush], new readonly class($armed, $driver) {
            /**
             * @param \ArrayObject<int, bool> $armed
             */
            public function __construct(private \ArrayObject $armed, private AuditorDriver $driver) {}

            public function onFlush(): void
            {
                $this->armed[] = $this->driver->getCollectionDeletions() instanceof EntityManagerInterface;
            }
        });

        return $armed;
    }

    private function driver(): AuditorDriver
    {
        $driver = $this->provider->getDoctrineSubscriber()->getWrappedDriver($this->entityManager()->getConnection()->getDriver());
        $this->assertInstanceOf(AuditorDriver::class, $driver);

        return $driver;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Bundle::class)->getEntityManager();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function rebuild(array $options): void
    {
        $this->options = $options;
        $this->logs = [];
        $this->tearDown();
        $this->setUp();
    }

    private function createAndInitDoctrineProvider(): void
    {
        UuidBinaryType::register();
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration($this->options));

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/InverseSideDeletion',
            __DIR__.'/../../Fixtures/OrphanCollection',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));
        $auditor->registerProvider($this->provider);

        $this->provider->setLogger(new class($this->logs) extends AbstractLogger {
            /**
             * @param list<array{string, array<string, mixed>}> $logs
             */
            public function __construct(private array &$logs) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $message, $context];
            }
        });
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities($this->entities);
    }
}
