<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * `direct_queries: 'audit'`.
 *
 * @internal
 */
#[Small]
final class DirectQueryAuditTest extends TestCase
{
    use BlogSchemaSetupTrait;

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $logs = [];

    /** @var null|array<string, int> last id of each audit table after the seeding */
    private ?array $seeded = null;

    /** @var list<string> root paths of Post */
    private array $postRoots = [];

    /** @var array<class-string, string> "direct_queries" option of the entities */
    private array $entityModes = [];

    public function testADqlUpdateIsAudited(): void
    {
        $this->entityManager()->createQuery('UPDATE '.Post::class.' p SET p.title = :title WHERE p.id = :id')
            ->setParameter('title', 'Changed')
            ->setParameter('id', 1)
            ->execute()
        ;

        $entries = $this->newEntries('post_audit');
        $this->assertCount(1, $entries);
        $this->assertSame('update', $entries[0]['type']);
        $this->assertSame('1', (string) $entries[0]['object_id']);
        $this->assertTrue($entries[0]['diffs']['direct']);
        $this->assertSame(['new' => 'Changed', 'old' => 'First post'], $entries[0]['diffs']['changes']['title']);
        $this->assertSame(Post::class, $entries[0]['diffs']['source']['class']);
        $this->assertSame('Changed', $entries[0]['diffs']['source']['label'], 'The label is the one of the new state.');
        $this->assertSame('1.2.3.4', $entries[0]['blame']['ip'], 'The blame is the one of a flush.');
    }

    public function testEachRowChangedGetsAnEntry(): void
    {
        $this->connection()->executeStatement("UPDATE post SET body = 'Same body for all' WHERE id IN (?, ?, ?)", [1, 2, 3]);

        $entries = $this->newEntries('post_audit');
        $this->assertCount(3, $entries);
        $this->assertSame(['1', '2', '3'], $this->sorted(array_map(static fn (array $entry): string => (string) $entry['object_id'], $entries)));
        $this->assertCount(1, array_unique(array_column($entries, 'transaction_id')), 'One transaction.');
    }

    public function testRowsLeftUnchangedGetNoEntry(): void
    {
        $title = $this->connection()->fetchOne('SELECT title FROM post WHERE id = 1');
        $this->connection()->executeStatement('UPDATE post SET title = ? WHERE id = 1', [$title]);
        $this->connection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 0");

        $this->assertSame([], $this->newEntries('post_audit'));
    }

    public function testADeleteIsAudited(): void
    {
        $comment = $this->connection()->quoteSingleIdentifier('comment');
        $this->connection()->executeStatement('DELETE FROM '.$comment.' WHERE id = ?', [1]);

        $entries = $this->newEntries('comment_audit');
        $this->assertCount(1, $entries);
        $this->assertSame('remove', $entries[0]['type']);
        $this->assertSame('1', (string) $entries[0]['object_id']);
        $this->assertTrue($entries[0]['diffs']['direct']);
        $this->assertSame(Comment::class, $entries[0]['diffs']['source']['class']);
        $this->assertFalse($this->connection()->fetchOne('SELECT id FROM '.$comment.' WHERE id = 1'));
    }

    public function testAChangedAssociationIsAudited(): void
    {
        $this->connection()->executeStatement('UPDATE post SET author_id = ? WHERE id = 1', [2]);

        $entries = $this->newEntries('post_audit');
        $this->assertCount(1, $entries);
        $author = $entries[0]['diffs']['changes']['author'];
        $this->assertSame(Author::class, $author['old']['class']);
        $this->assertSame(1, (int) $author['old']['id']);
        $this->assertSame(2, (int) $author['new']['id']);
        $this->assertSame('Chuck Norris', $author['new']['label']);
    }

    public function testAChangedRootIndexesTheEntryUnderBothRoots(): void
    {
        $this->postRoots = ['author'];
        $this->rebuild([]);
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM audit_root');

        $connection->executeStatement('UPDATE post SET author_id = ? WHERE id = 1', [2]);

        $roots = array_map(intval(...), $connection->fetchFirstColumn("SELECT root_id FROM audit_root WHERE audit_table = 'post_audit' ORDER BY root_id"));
        $this->assertSame([1, 2], $roots, 'The former author keeps the entry in its history.');
    }

    public function testALabelResolverThatFindsNoRowFallsBack(): void
    {
        $this->rebuild(['entity_label_resolver' => static function (object $entity): ?string {
            if ($entity instanceof Author) {
                throw EntityNotFoundException::fromClassNameAndIdentifier(Author::class, ['1']);
            }

            return null;
        }]);

        $this->connection()->executeStatement('UPDATE post SET author_id = ? WHERE id = 1', [2]);

        $author = $this->newEntries('post_audit')[0]['diffs']['changes']['author'];
        $this->assertSame('John Doe', $author['old']['label'], 'The string representation of the entity is used, the commit does not fail.');
    }

    public function testTheEntriesOfARolledBackTransactionAreNotWritten(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->executeStatement("UPDATE post SET title = 'rolled back' WHERE id = 1");
        $connection->rollBack();

        $this->assertSame([], $this->newEntries('post_audit'));
        $this->assertSame('First post', $connection->fetchOne('SELECT title FROM post WHERE id = 1'));
    }

    public function testATransactionWhoseChangesCouldNotBeRecordedCannotBeCommitted(): void
    {
        $fail = false;
        $this->rebuild(['root_resolver' => static function (object $entity) use (&$fail): array {
            if ($fail) {
                throw new \RuntimeException('No root.');
            }

            return [];
        }]);
        $connection = $this->connection();
        $connection->beginTransaction();
        $fail = true;

        try {
            $connection->executeStatement("UPDATE post SET title = 'unaudited' WHERE id = 1");
            $this->fail('The failure of the audit is reported.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('No root.', $runtimeException->getMessage());
        }

        try {
            $connection->commit();
            $this->fail('The transaction cannot be committed.');
        } catch (CommitFailedRollbackOnly) {
            $connection->rollBack();
        }

        $this->assertNotSame('unaudited', $connection->fetchOne('SELECT title FROM post WHERE id = 1'));
        $this->assertSame([], $this->newEntries('post_audit'));
    }

    public function testTheEntriesOfASavepointRolledBackAreNotWritten(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->executeStatement("UPDATE post SET title = 'kept' WHERE id = 1");
        $connection->beginTransaction();
        $connection->executeStatement("UPDATE post SET title = 'rolled back' WHERE id = 2");
        $connection->rollBack();
        $connection->commit();

        $entries = $this->newEntries('post_audit');
        $this->assertCount(1, $entries);
        $this->assertSame('1', (string) $entries[0]['object_id']);
    }

    public function testAFlushAndADirectQueryShareTheTransaction(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->wrapInTransaction(static function (EntityManagerInterface $entityManager): void {
            $post = $entityManager->find(Post::class, 2);
            self::assertInstanceOf(Post::class, $post);
            $post->setTitle('By the unit of work');
            $entityManager->flush();

            $entityManager->getConnection()->executeStatement("UPDATE post SET title = 'Direct' WHERE id = 1");
        });

        $entries = $this->newEntries('post_audit');
        $this->assertCount(2, $entries);
        $this->assertCount(1, array_unique(array_column($entries, 'transaction_id')));
        $this->assertSame([false, true], $this->sorted(array_map(static fn (array $entry): bool => $entry['diffs']['direct'] ?? false, $entries)));
    }

    /**
     * Run by an onFlush listener without a transaction: the flush has not begun its own, which the changes join.
     */
    public function testADirectQueryOfAnOnFlushListenerJoinsTheFlush(): void
    {
        $entityManager = $this->entityManager();
        $listener = new readonly class($entityManager->getConnection()) {
            public function __construct(private Connection $connection) {}

            public function onFlush(): void
            {
                $this->connection->executeStatement("UPDATE post SET title = 'By the listener' WHERE id = 1");
            }
        };
        $entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);
        $post = new Post()->setTitle('By the unit of work')->setBody('body')->setCreatedAt(new \DateTimeImmutable());
        $entityManager->persist($post);
        $entityManager->flush();
        $entityManager->getEventManager()->removeEventListener(Events::onFlush, $listener);

        $entries = $this->newEntries('post_audit');
        $this->assertSame(['insert', 'update'], $this->sorted(array_column($entries, 'type')), 'The entry of the flush is written after its INSERT.');
        $this->assertSame([(string) $post->getId(), '1'], array_map(strval(...), array_column($entries, 'object_id')));
        $this->assertCount(1, array_unique(array_column($entries, 'transaction_id')));
    }

    /**
     * The option of an entity overrides that of the provider: only the statement on its table is audited.
     */
    public function testAnEntityAuditedWhileTheProviderIgnores(): void
    {
        $this->entityModes = [Post::class => Configuration::DIRECT_QUERIES_AUDIT];
        $this->rebuild(['direct_queries' => Configuration::DIRECT_QUERIES_IGNORE]);

        $this->connection()->executeStatement("UPDATE author SET fullname = 'x' WHERE id = 1");
        $this->connection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");
        $this->connection()->executeStatement("UPDATE author SET fullname = 'y' WHERE id = 1");

        $this->assertCount(1, $this->newEntries('post_audit'));
        $this->assertSame([], $this->newEntries('author_audit'));
        $this->assertSame([], $this->logs);
    }

    public function testAnEntityIgnoredOrWarnedWhileTheProviderAudits(): void
    {
        $this->entityModes = [Author::class => Configuration::DIRECT_QUERIES_WARN, Comment::class => Configuration::DIRECT_QUERIES_IGNORE];
        $this->rebuild([]);
        $comment = $this->connection()->quoteSingleIdentifier('comment');

        $this->connection()->executeStatement("UPDATE author SET fullname = 'x' WHERE id = 1");
        $this->connection()->executeStatement('DELETE FROM '.$comment.' WHERE id = 1');
        $this->connection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");

        $this->assertSame([], $this->newEntries('author_audit'));
        $this->assertSame([], $this->newEntries('comment_audit'));
        $this->assertCount(1, $this->newEntries('post_audit'));
        $this->assertSame(['author'], array_map(static fn (array $log): mixed => $log[1]['table'], $this->logs), 'Only the statement on the table of the warned entity is reported.');
    }

    /**
     * A statement on several tables is refused for the first one that is not ignored.
     */
    public function testAStatementOnSeveralTablesWhoseFirstIsIgnored(): void
    {
        $this->entityModes = [Author::class => Configuration::DIRECT_QUERIES_IGNORE];
        $this->rebuild([]);

        try {
            $this->connection()->executeStatement('DELETE FROM author WHERE id = 999; DELETE FROM post WHERE id = 999');
            $this->fail('The statement is refused.');
        } catch (UnauditableQueryException $exception) {
            $this->assertSame('post', $exception->table);
        }
    }

    public function testAStatementOverTheLimitIsRefused(): void
    {
        $this->rebuild(['direct_queries_max_rows' => 2]);

        try {
            $this->connection()->executeStatement("UPDATE post SET title = 'x'");
            $this->fail('The statement is refused.');
        } catch (UnauditableQueryException $exception) {
            $this->assertSame('post', $exception->table);
            $this->assertSame([Post::class], $exception->entities);
            $this->assertStringContainsString('more than 2 rows', $exception->getMessage());
        }

        $this->assertSame([], $this->newEntries('post_audit'));
        $this->assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM post WHERE title = 'x'"), 'Nothing is written.');
    }

    public function testAStatementOverTheLimitRunsWithoutAuditWithLog(): void
    {
        $this->rebuild(['direct_queries_max_rows' => 2, 'direct_queries_unsupported' => Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG]);

        $this->connection()->executeStatement("UPDATE post SET title = 'x'");

        $this->assertSame([], $this->newEntries('post_audit'));
        $this->assertGreaterThan(2, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM post WHERE title = 'x'"));
        $this->assertCount(1, $this->logs);
        $this->assertStringContainsString('could not be audited', $this->logs[0][0]);
        $this->assertStringContainsString('more than 2 rows', $this->logs[0][1]['reason']);
        $this->assertSame((int) $this->connection()->fetchOne('SELECT COUNT(*) FROM post'), $this->logs[0][1]['rows']);
    }

    /**
     * Once the statement has run, when it changed rows.
     */
    public function testAnUnsupportedStatementThatChangesNoRowIsNotLogged(): void
    {
        $this->rebuild(['direct_queries_unsupported' => Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG]);
        $comment = $this->connection()->quoteSingleIdentifier('comment');

        $this->connection()->executeStatement('DELETE FROM '.$comment.' WHERE id = 999; SELECT 1');

        $this->assertSame([], $this->logs);
    }

    public function testUnsupportedStatementsAreRefused(): void
    {
        foreach ([
            'UPDATE post SET id = 100 WHERE id = 1',
            'UPDATE post SET title = (SELECT fullname FROM author WHERE author.id = post.author_id); UPDATE author SET fullname = fullname',
            'TRUNCATE post',
        ] as $sql) {
            try {
                $this->connection()->executeStatement($sql);
                $this->fail('Refused: '.$sql);
            } catch (UnauditableQueryException $exception) {
                $this->assertSame('post', $exception->table, $sql);
            }
        }

        $this->assertSame('First post', $this->connection()->fetchOne('SELECT title FROM post WHERE id = 1'));
    }

    public function testAnEventTellsWhatBecameOfTheStatement(): void
    {
        $events = $this->events();
        $sql = "UPDATE post SET body = 'Same body for all' WHERE id IN (?, ?)";
        $this->connection()->executeStatement($sql, [1, 2]);
        $this->connection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 0");

        $this->assertCount(2, $events);
        $this->assertSame(DirectQueryOutcome::Audited, $events[0]->outcome);
        $this->assertSame($this->connection(), $events[0]->connection);
        $this->assertSame($sql, $events[0]->sql);
        $this->assertSame('post', $events[0]->table);
        $this->assertSame([Post::class], $events[0]->entities);
        $this->assertSame(2, $events[0]->changes);
        $this->assertNull($events[0]->reason);
        $this->assertSame(DirectQueryOutcome::Audited, $events[1]->outcome, 'A statement that changes nothing is audited too.');
        $this->assertSame(0, $events[1]->changes);
    }

    public function testAStatementRefusedDispatchesNoEvent(): void
    {
        $events = $this->events();

        try {
            $this->connection()->executeStatement('UPDATE post SET id = 100 WHERE id = 1');
            $this->fail('The statement is refused.');
        } catch (UnauditableQueryException) {
        }

        $this->assertCount(0, $events);
    }

    public function testAStatementRunWithoutAuditIsTold(): void
    {
        $this->rebuild(['direct_queries_max_rows' => 2, 'direct_queries_unsupported' => Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG]);
        $events = $this->events();

        $this->connection()->executeStatement("UPDATE post SET title = 'x'");

        $this->assertCount(1, $events);
        $this->assertSame(DirectQueryOutcome::NotAudited, $events[0]->outcome);
        $this->assertStringContainsString('more than 2 rows', (string) $events[0]->reason);
        $this->assertSame(0, $events[0]->changes);
    }

    public function testAnUnsupportedStatementRunWithoutAuditIsTold(): void
    {
        $this->rebuild(['direct_queries_unsupported' => Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG]);
        if ($this->connection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->markTestSkipped('MySQL has no row assignment.');
        }

        $events = $this->events();
        $this->connection()->executeStatement("UPDATE post SET (title, body) = ('a', 'b') WHERE id = 1");

        $this->assertCount(1, $events);
        $this->assertSame(DirectQueryOutcome::NotAudited, $events[0]->outcome);
        $this->assertSame('its assignments could not be read', $events[0]->reason);
        $this->assertSame([], $this->newEntries('post_audit'));
    }

    public function testTheEntriesJoinTheHashChain(): void
    {
        $this->rebuild(['integrity' => true]);

        $this->connection()->executeStatement("UPDATE post SET title = 'Chained' WHERE id = 1");
        $this->connection()->executeStatement('DELETE FROM '.$this->connection()->quoteSingleIdentifier('comment').' WHERE id = 1');

        $this->assertCount(1, $this->newEntries('post_audit'));
        $manager = new IntegrityManager($this->provider);
        foreach (['post_audit', 'comment_audit'] as $auditTable) {
            $report = $manager->verify($auditTable);
            $this->assertTrue($report->isValid(), $auditTable.': '.json_encode($report->toArray()));
        }
    }

    public function testAFullSnapshotIsTakenOnRemove(): void
    {
        $this->rebuild(['full_snapshot_on_remove' => true]);

        $this->connection()->executeStatement('DELETE FROM '.$this->connection()->quoteSingleIdentifier('comment').' WHERE id = 1');

        $changes = $this->newEntries('comment_audit')[0]['diffs']['changes'];
        $this->assertSame(['new' => null, 'old' => 'First comment about post #1'], $changes['body']);
        $this->assertSame(['new' => null, 'old' => 'Dark Vador'], $changes['author']);
    }

    public function testNothingIsRecordedForEntitiesNotAudited(): void
    {
        $this->provider->getConfiguration()->disableAuditFor(Post::class);
        $this->connection()->executeStatement("UPDATE post SET title = 'x' WHERE id = 1");
        $this->provider->getConfiguration()->enableAuditFor(Post::class);

        $this->assertSame([], $this->newEntries('post_audit'));
    }

    private function configureEntities(): void
    {
        $entities = [
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true, 'roots' => $this->postRoots],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ];
        foreach ($this->entityModes as $entity => $mode) {
            $entities[$entity]['direct_queries'] = $mode;
        }

        $this->provider->getConfiguration()->setEntities($entities);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration($this->options + [
            'direct_queries' => Configuration::DIRECT_QUERIES_AUDIT,
        ]));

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

    /**
     * The events dispatched from now on.
     *
     * @return \ArrayObject<int, DirectQueryEvent>
     */
    private function events(): \ArrayObject
    {
        $events = new \ArrayObject();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event) use ($events): void {
            $events[] = $event;
        });

        return $events;
    }

    /**
     * Builds the provider again with other options.
     *
     * @param array<string, mixed> $options
     */
    private function rebuild(array $options): void
    {
        $this->options = $options;
        $this->seeded = null;
        $this->tearDown();
        $this->setUp();
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->provider->getAuditingServiceForEntity(Post::class)->getEntityManager();
        foreach (['post_audit', 'comment_audit', 'author_audit'] as $auditTable) {
            $this->seeded[$auditTable] ??= (int) $entityManager->getConnection()->fetchOne('SELECT MAX(id) FROM '.$auditTable);
        }

        return $entityManager;
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    /**
     * Entries written after the seeding, with their decoded diffs and blame.
     *
     * @return list<array<string, mixed>>
     */
    private function newEntries(string $auditTable): array
    {
        $this->assertNotNull($this->seeded, 'The test reads the entity manager before it changes anything.');
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM '.$auditTable.' WHERE id > ? ORDER BY id', [$this->seeded[$auditTable]]);

        return array_map(static function (array $row): array {
            $row['diffs'] = json_decode((string) $row['diffs'], true);
            $row['blame'] = json_decode((string) $row['blame'], true);

            return $row;
        }, $rows);
    }

    /**
     * @param list<bool|string> $values
     *
     * @return list<bool|string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
