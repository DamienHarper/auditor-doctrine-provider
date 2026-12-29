<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Event;

use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\DefaultSchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * A flush that fails once the auditor has read its changes, but before its database transaction begins: there is no
 * rollback, and the entity manager stays open. Its audit entries must not be written with the next commit.
 *
 * @internal
 */
#[Small]
final class FailedFlushTest extends TestCase
{
    use DefaultSchemaSetupTrait;

    public function testTheEntriesOfAFailedFlushAreNotWrittenWithTheNextFlush(): void
    {
        $em = $this->entityManager();
        $this->failNextFlush($em);

        $em->persist($this->author('Never saved'));
        $this->flushFails($em);
        $em->clear();

        $em->persist($this->author('Saved'));
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    public function testAFailedFlushRunAgainIsAuditedOnce(): void
    {
        $em = $this->entityManager();
        $this->failNextFlush($em);

        $em->persist($this->author('Saved'));
        $this->flushFails($em);
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    /**
     * Gedmo dispatches postSoftDelete before the onFlush listener of the auditor: dropping the entries of the failed
     * flush must not drop the ones of the current flush.
     */
    public function testASoftDeleteFollowingAFailedFlushIsAudited(): void
    {
        $em = $this->entityManager();
        $post = new Post()->setTitle('First post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
        $em->persist($post);
        $em->flush();

        $this->failNextFlush($em);
        $author = $this->author('Never saved');
        $em->persist($author);
        $this->flushFails($em);
        $em->detach($author);

        $em->remove($post);
        $em->flush();

        $this->assertSame([], $this->auditedAuthors());
        $this->assertCount(1, new Reader($this->provider)->createQuery(Post::class, ['type' => 'remove'])->execute());
    }

    /**
     * The auditor itself fails while it reads the changes: no flusher is registered yet.
     */
    public function testTheEntriesOfAFlushTheAuditorFailedToReadAreNotWritten(): void
    {
        $em = $this->entityManager();
        $this->provider->getConfiguration()->setRootResolver(static function (object $entity): array {
            if ($entity instanceof Author && 'Never saved' === $entity->getFullname()) {
                throw new \RuntimeException('flush failed');
            }

            return [];
        });

        $em->persist($this->author('Never saved'));
        $this->flushFails($em);
        $em->clear();

        $em->persist($this->author('Saved'));
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    /**
     * A worker resets the services between two messages, and the next one may commit without any flush.
     */
    public function testTheEntriesOfAFailedFlushAreNotWrittenAfterAReset(): void
    {
        $em = $this->entityManager();
        $this->failNextFlush($em);

        $em->persist($this->author('Never saved'));
        $this->flushFails($em);

        $this->provider->reset();
        $em->getConnection()->transactional(static function (): void {});

        $this->assertSame([], $this->auditedAuthors());
    }

    /**
     * DBAL still counts the transaction that failed to begin as active when the worker resets the services, until the
     * connection is closed to connect again.
     */
    public function testTheEntriesOfAFlushWhoseTransactionFailedToBeginAreNotWritten(): void
    {
        $em = $this->entityManager();
        $connection = $em->getConnection();
        $nestingLevel = new \ReflectionProperty(Connection::class, 'transactionNestingLevel');
        $this->failNextFlush($em);

        $em->persist($this->author('Never saved'));
        $this->flushFails($em);
        $em->clear();
        $nestingLevel->setValue($connection, 1);
        $this->provider->reset();
        $nestingLevel->setValue($connection, 0);

        $em->persist($this->author('Saved'));
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    /**
     * The soft delete is only known from its postSoftDelete event, dispatched before the flush of the listener.
     */
    public function testAFlushCalledByAnOnFlushListenerKeepsTheEntriesOfTheOuterFlush(): void
    {
        $em = $this->entityManager();
        $post = new Post()->setTitle('First post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
        $em->persist($post);
        $em->flush();

        $author = $this->author('Saved');
        $em->getEventManager()->addEventListener(Events::onFlush, new class($author) {
            private bool $flushed = false;

            public function __construct(private readonly Author $author) {}

            public function onFlush(OnFlushEventArgs $args): void
            {
                if (!$this->flushed) {
                    $this->flushed = true;
                    $args->getObjectManager()->persist($this->author);
                    $args->getObjectManager()->flush();
                }
            }
        });

        $em->remove($post);
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
        $this->assertCount(1, new Reader($this->provider)->createQuery(Post::class, ['type' => 'remove'])->execute());
    }

    public function testAResetKeepsTheEntriesOfAnOuterTransaction(): void
    {
        $em = $this->entityManager();

        $em->getConnection()->beginTransaction();
        $em->persist($this->author('Saved'));
        $em->flush();
        $this->provider->reset();
        $em->getConnection()->commit();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    public function testAResetKeepsTheEntriesOfTheTransactionInProgress(): void
    {
        $em = $this->entityManager();
        $em->getEventManager()->addEventListener(Events::postPersist, new readonly class($this->provider) {
            public function __construct(private DoctrineProvider $provider) {}

            public function postPersist(): void
            {
                $this->provider->reset();
            }
        });

        $em->persist($this->author('Saved'));
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    /**
     * Closing the connection ends its transaction without any rollback.
     */
    public function testTheEntriesOfATransactionWhoseConnectionIsClosedAreNotWritten(): void
    {
        $em = $this->entityManager();

        $connection = $em->getConnection();
        $native = $connection->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $native);

        $connection->beginTransaction();
        $em->persist($this->author('Never saved'));
        $em->flush();
        $connection->close();
        $em->clear();
        // as the server does; an object that still holds the PDO connection would keep the locks of the transaction
        $native->rollBack();

        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // an in-memory database is gone with its connection; without any commit, which would write the entries
            $this->setupEntitySchemas();
            foreach (new SchemaManager($this->provider)->getUpdateAuditSchemaSql() as $queries) {
                foreach ($queries as $query) {
                    $connection->executeStatement($query);
                }
            }
        }

        $em->persist($this->author('Saved'));
        $em->flush();

        $this->assertSame(['Saved'], $this->auditedAuthors());
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
    }

    private function author(string $fullname): Author
    {
        return new Author()->setFullname($fullname)->setEmail('author@example.com');
    }

    /**
     * Adds an onFlush listener after the one of the auditor, which throws once.
     */
    private function failNextFlush(EntityManagerInterface $em): void
    {
        $em->getEventManager()->addEventListener(Events::onFlush, new class {
            private bool $failed = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('flush failed');
                }
            }
        });
    }

    private function flushFails(EntityManagerInterface $em): void
    {
        try {
            $em->flush();
            $this->fail('The flush must fail.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('flush failed', $runtimeException->getMessage());
        }

        $this->assertTrue($em->isOpen());
        $this->assertFalse($em->getConnection()->isTransactionActive());
    }

    /**
     * @return list<mixed>
     */
    private function auditedAuthors(): array
    {
        $names = [];
        foreach (new Reader($this->provider)->createQuery(Author::class)->execute() as $entry) {
            $names[] = $entry->getDiffs()['fullname']['new'] ?? null;
        }

        return $names;
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
        ]);
    }
}
