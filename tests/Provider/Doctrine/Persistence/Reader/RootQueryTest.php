<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\History\ChangeKind;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\RootQuery;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RootQueryTest extends TestCase
{
    use SchemaSetupTrait;

    private int $batchSize = 0;

    private Author $alice;

    private Author $bob;

    private Post $post;

    private Comment $first;

    private Comment $second;

    public function testHistoryOfARoot(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->id($this->alice));
        $entries = iterator_to_array($query->iterate(), false);

        $this->assertSame([
            'Author#1 update -',
            'Post#1 update author',         // moved to Bob: indexed under its old author too
            'Author#1 dissociate -',
            'Comment#1 update post.author',
            'Post#1 update author',
            'Post#1 associate author',
            'Post#1 associate author',
            'Post#1 insert author',
            'Comment#1 insert post.author',
            'Comment#2 insert post.author',
            'Author#1 associate -',
            'Author#1 insert -',
        ], \array_map($this->describe(...), $entries), 'The edit of the second comment, made after the move, is not in the history of Alice.');
        $this->assertSame(12, $query->count());
        $this->assertCount(5, array_unique(\array_map(static fn (Entry $entry): ?string => $entry->transactionId, $entries)));
    }

    public function testHistoryOfTheNewRoot(): void
    {
        $entries = iterator_to_array($this->reader()->createRootQuery(Author::class, $this->id($this->bob), ['self' => false])->iterate(), false);

        $this->assertSame(['Comment#2 update post.author', 'Post#1 update author'], \array_map($this->describe(...), $entries));
    }

    public function testPathsAndIncludeOptions(): void
    {
        $reader = $this->reader();

        $comments = iterator_to_array($reader->createRootQuery(Author::class, $this->id($this->alice), ['paths' => ['post.author']])->iterate(), false);
        $this->assertSame(['Comment#1 update post.author', 'Comment#1 insert post.author', 'Comment#2 insert post.author'], \array_map($this->describe(...), $comments), 'Filtering on paths leaves the root itself out.');

        $posts = iterator_to_array($reader->createRootQuery(Author::class, $this->id($this->alice), ['include' => [Post::class], 'self' => false])->iterate(), false);
        $this->assertCount(5, $posts);
        $this->assertSame([Post::class], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->entity, $posts))));
    }

    public function testFiltersApplyToEveryTable(): void
    {
        $reader = $this->reader();
        $id = $this->id($this->alice);

        $this->assertSame(4, $reader->createRootQuery(Author::class, $id, ['type' => 'insert'])->count());
        $this->assertSame(12, $reader->createRootQuery(Author::class, $id, ['blame_origin' => BlameOrigin::Http])->count());
        $this->assertSame(0, $reader->createRootQuery(Author::class, $id, ['blame_origin' => ['console', 'messenger']])->count());
    }

    public function testPagesKeepTransactionsWhole(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->id($this->alice));
        $all = \array_map($this->describe(...), iterator_to_array($query->iterate(), false));

        $page = $query->fetch(2);
        $this->assertSame(['Author#1 update -', 'Post#1 update author', 'Author#1 dissociate -'], \array_map($this->describe(...), $page->entries), 'The page is extended to the end of the transaction of its last entry.');
        $this->assertTrue($page->hasMore);
        $this->assertCount(2, $page->group());

        $exact = $query->fetch(2, groupKey: false);
        $this->assertCount(2, $exact->entries);

        // reading page after page gives the whole history, once
        foreach ([1, 2, 5, 100] as $limit) {
            foreach ([null, false] as $groupKey) {
                $read = [];
                $after = null;
                do {
                    $page = $query->fetch($limit, $after, groupKey: $groupKey);
                    array_push($read, ...\array_map($this->describe(...), $page->entries));
                    $after = $page->lastCursor;
                } while ($page->hasMore);

                $this->assertSame($all, $read, \sprintf('Pages of %d entries.', $limit));
            }
        }
    }

    public function testPagesOfTransactions(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->id($this->alice));
        $all = \array_map($this->describe(...), iterator_to_array($query->iterate(), false));
        $transactions = \count(new HistoryGrouper()->group(iterator_to_array($query->iterate(), false)));

        $page = $query->fetchTransactions(2);
        $this->assertSame(['Author#1 update -', 'Post#1 update author', 'Author#1 dissociate -'], \array_map($this->describe(...), $page->entries));
        $this->assertCount(2, $page->group());
        $this->assertTrue($page->hasMore);
        $this->assertSame($transactions, $query->countTransactions());
        $this->assertGreaterThan($transactions, $query->count());

        // every page but the last holds the given number of transactions, and the pages give the whole history, once
        foreach ([1, 2, 3, 100] as $limit) {
            $read = [];
            $after = null;
            do {
                $page = $query->fetchTransactions($limit, $after);
                if ($page->hasMore) {
                    $this->assertCount($limit, $page->group(), \sprintf('Pages of %d transactions.', $limit));
                }

                array_push($read, ...\array_map($this->describe(...), $page->entries));
                $after = $page->lastCursor;
            } while ($page->hasMore);

            $this->assertSame($all, $read, \sprintf('Pages of %d transactions.', $limit));
        }

        $this->expectException(InvalidArgumentException::class);
        $query->fetchTransactions(0);
    }

    public function testNewerEntriesSinceACursor(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->id($this->alice));
        $cursors = array_keys(iterator_to_array($query->iterate()));

        // since the 4th entry (the edit of the first comment)
        $newer = $query->fetch(50, since: $cursors[3]);
        $this->assertSame(['Author#1 update -', 'Post#1 update author', 'Author#1 dissociate -'], \array_map($this->describe(...), $newer->entries));
        $this->assertFalse($newer->hasMore);
        $this->assertSame($cursors[0], $newer->firstCursor);

        $this->assertTrue($query->fetch(50, since: $cursors[0])->isEmpty());
    }

    public function testInvalidCursor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->createRootQuery(Author::class, $this->id($this->alice))->fetch(10, 'not-a-cursor');
    }

    /**
     * A cursor edited by hand keeps its shape but not a date the database can compare (PostgreSQL rejects it).
     */
    #[DataProvider('provideForgedCursorCases')]
    public function testForgedCursor(string $createdAt): void
    {
        $cursor = mb_rtrim(strtr(base64_encode(json_encode([$createdAt, '', Author::class, 1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid history cursor');

        $this->reader()->createRootQuery(Author::class, $this->id($this->alice))->fetch(10, $cursor);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideForgedCursorCases(): iterable
    {
        yield 'not a date' => ['x'];

        yield 'no time' => ['2026-11-20'];

        yield 'no such month' => ['2026-13-01 10:00:00'];

        yield 'too precise' => ['2026-11-20 10:00:00.1234567'];

        yield 'SQL' => ["2026-11-20 10:00:00' OR 1=1 --"];

        yield 'trailing line break' => ["2026-11-20 10:00:00\n"];
    }

    public function testCursorsOfTheReaderAreValid(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->id($this->alice));
        $first = $query->fetch(1);
        $this->assertIsString($first->lastCursor);

        $this->assertFalse($query->fetch(50, $first->lastCursor)->isEmpty(), 'A cursor read from the database is accepted.');
    }

    public function testIsCursor(): void
    {
        $page = $this->reader()->createRootQuery(Author::class, $this->id($this->alice))->fetch(1);
        $this->assertIsString($page->firstCursor);

        $this->assertTrue(RootQuery::isCursor($page->firstCursor));
        $this->assertFalse(RootQuery::isCursor(''));
        $this->assertFalse(RootQuery::isCursor('not-a-cursor'));
        $this->assertFalse(RootQuery::isCursor(mb_rtrim(strtr(base64_encode(json_encode(['x', '', Author::class, 1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=')));
    }

    public function testFindReadsTheHistoryOfARoot(): void
    {
        $reader = $this->reader();
        $id = $this->id($this->alice);
        $all = \array_map($this->describe(...), iterator_to_array($reader->createRootQuery(Author::class, $id)->iterate(), false));

        $read = [];
        $after = null;
        do {
            $page = $reader->find(new EntryCriteria(rootClass: Author::class, rootId: (string) $id), 2, $after);
            array_push($read, ...\array_map($this->describe(...), $page->entries));
            $after = $page->nextCursor;
        } while ($page->hasMore());

        $this->assertSame($all, $read);

        $comments = $reader->find(new EntryCriteria(rootClass: Author::class, rootId: (string) $id, rootPaths: ['post.author'], types: ['insert']), 100);
        $this->assertSame(['Comment#1 insert post.author', 'Comment#2 insert post.author'], \array_map($this->describe(...), $comments->entries));

        $posts = $reader->find(new EntryCriteria(entities: [Post::class], rootClass: Author::class, rootId: (string) $id), 100);
        $this->assertSame(
            ['Post'],
            array_values(array_unique(\array_map(static fn (Entry $entry): string => mb_substr((string) $entry->entity, (int) mb_strrpos((string) $entry->entity, '\\') + 1), $posts->entries))),
            'The entities narrow the entities read, the root included.',
        );
    }

    public function testFindChecksTheRolesOfTheEntitiesOfARootHistory(): void
    {
        $reader = $this->reader();
        $id = (string) $this->id($this->alice);
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Comment::class !== $entity);

        $entities = \array_map(static fn (Entry $entry): ?string => $entry->entity, $reader->find(new EntryCriteria(rootClass: Author::class, rootId: $id), 100)->entries);
        $this->assertContains(Post::class, $entities);
        $this->assertNotContains(Comment::class, $entities, 'The entities the user cannot read are skipped.');

        $this->expectException(AccessDeniedException::class);
        $reader->find(new EntryCriteria(entities: [Comment::class], rootClass: Author::class, rootId: $id));
    }

    public function testFindChecksTheSchemaOfTheTablesOfARootHistory(): void
    {
        $reader = $this->reader();
        $id = (string) $this->id($this->alice);
        // the comments have roots: their table is read by the history of an author
        $query = $reader->createQuery(Comment::class);
        $query->getConnection()->executeStatement(\sprintf('ALTER TABLE %s RENAME COLUMN transaction_id TO transaction_hash', $query->getTable()));

        try {
            $reader->find(new EntryCriteria(rootClass: Author::class, rootId: $id));
            $this->fail('A table the history reads is checked.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('audit:schema:migrate', $invalidArgumentException->getMessage());
        }

        // the tags have no roots and are not the root: their table is not read
        $this->assertNotSame([], $reader->find(new EntryCriteria(entities: [Author::class, Post::class, Tag::class], rootClass: Author::class, rootId: $id), 100)->entries);
    }

    public function testOnlyTheRolesOfTheRootAreChecked(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Author::class === $entity);

        $this->assertSame(12, $this->reader()->createRootQuery(Author::class, $this->id($this->alice))->count());

        $this->expectException(AccessDeniedException::class);
        $this->reader()->createRootQuery(Post::class, $this->id($this->post));
    }

    public function testBatchedRootsAreIndexed(): void
    {
        $this->tearDownEntitySchemas();
        $this->tearDownAuditSchemas();
        $this->batchSize = 3;
        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        $this->assertSame(12, $this->reader()->createRootQuery(Author::class, $this->id($this->alice))->count());
        $this->assertSame(2, $this->reader()->createRootQuery(Author::class, $this->id($this->bob), ['self' => false])->count());
    }

    public function testARootIndexedUnderItselfIsReadOnce(): void
    {
        $this->tearDownEntitySchemas();
        $this->tearDownAuditSchemas();
        $this->createAndInitDoctrineProvider();
        $this->configureEntities();
        // every author is a root of itself
        $this->provider->getConfiguration()->setRootResolver(static fn (object $entity): array => $entity instanceof Author ? ['self' => $entity] : []);
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
        $this->setupEntities();

        $history = $this->reader()->createRootQuery(Author::class, $this->id($this->alice));
        $ids = \array_map(static fn (Entry $entry): string => $entry->entity.'#'.$entry->id, iterator_to_array($history->iterate(), false));

        $this->assertSame(12, $history->count());
        $this->assertCount(12, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)), 'The entries of the root are read once.');
        $this->assertCount(4, $this->reader()->createRootQuery(Author::class, $this->id($this->alice), ['self' => false, 'include' => [Author::class]])->fetch(100)->entries, 'Without its own query, the root is read through the index.');
    }

    public function testLastChanges(): void
    {
        $changes = $this->reader()->getLastChanges(Post::class, $this->id($this->post), ['title', 'body']);

        $this->assertSame(ChangeKind::Changed, $changes['title']?->kind);
        $this->assertSame('Hello', $changes['title']->old);
        $this->assertSame('Hello world', $changes['title']->new);
        $this->assertSame(ChangeKind::Created, $changes['body']?->kind, 'A field never changed comes with the creation of the entity.');
        $this->assertSame('Body', $changes['body']->getValue('body'));
        $this->assertSame('Hello world', $changes['title']->getValue('title'));
        $this->assertSame([], $this->reader()->getLastChanges(Post::class, $this->id($this->post), []));
        $this->assertSame(['title' => null], $this->reader()->getLastChanges(Post::class, 999, ['title']));
        $this->assertSame(['body' => null], $this->reader()->getLastChanges(Post::class, $this->id($this->post), ['body'], ['blame_id' => 'nobody']), 'The options apply to the creation too.');
    }

    public function testLastChangesChecksTheFieldNames(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->getLastChanges(Post::class, $this->id($this->post), ['title', 'title) OR (1=1']);
    }

    public function testFieldHistory(): void
    {
        $entries = $this->reader()->getFieldHistory(Comment::class, null, 'body')->execute();

        $this->assertSame(['Comment#2 update', 'Comment#1 update', 'Comment#1 insert', 'Comment#2 insert'], \array_map(static fn (Entry $entry): string => 'Comment#'.$entry->objectId.' '.$entry->type, $entries));
        $this->assertCount(2, $this->reader()->getFieldHistory(Comment::class, $this->id($this->first), 'body')->execute());
    }

    public function testReadScopeAppliesToEveryQuery(): void
    {
        $this->provider->getConfiguration()->setReadScope(static function (Query $query, string $entity): void {
            $query->addFilter(new SimpleFilter(Query::TYPE, 'insert'));
        });
        $reader = $this->reader();
        $id = $this->id($this->alice);

        $history = $reader->createRootQuery(Author::class, $id);
        $this->assertSame(4, $history->count());
        $this->assertCount(4, iterator_to_array($history->iterate(), false));
        $this->assertSame(['insert'], array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->type, $history->fetch(100, groupKey: false)->entries))));
        $this->assertCount(2, $reader->createQuery(Comment::class)->execute());

        $changes = $reader->getLastChanges(Post::class, $this->id($this->post), ['title']);
        $this->assertSame(ChangeKind::Created, $changes['title']?->kind, 'The update of the title is out of the scope.');
        $this->assertSame('Hello', $changes['title']->getValue('title'));
    }

    public function testAReadScopeWithItsOwnRootFilter(): void
    {
        $post = $this->id($this->post);
        // a scope made of a root filter: only the entries of the history of the post
        $this->provider->getConfiguration()->setReadScope(static function (Query $query, string $entity) use ($post): void {
            $query->addFilter(new RootFilter(Post::class, $post));
        });

        $entries = iterator_to_array($this->reader()->createRootQuery(Author::class, $this->id($this->alice))->iterate(), false);

        $this->assertNotEmpty($entries);
        $this->assertSame([Comment::class], array_values(array_unique(\array_map(static fn (Entry $entry): string => (string) $entry->entity, $entries))), 'Only the comments are in both histories.');
        $this->assertSame(['post.author'], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->rootPath, $entries))), 'The path is the one of the history, not of the scope.');
    }

    public function testSeveralFlushesInOneTransaction(): void
    {
        $reader = $this->reader();
        $alice = $reader->createRootQuery(Author::class, $this->id($this->alice), ['self' => false])->count();
        $bob = $reader->createRootQuery(Author::class, $this->id($this->bob), ['self' => false])->count();

        $this->entityManager()->wrapInTransaction(function (EntityManagerInterface $em): void {
            $this->first->setBody('Edited under Bob');
            $em->flush();

            $this->post->setAuthor($this->alice);
            $em->flush();
        });

        $this->assertSame($bob + 2, $reader->createRootQuery(Author::class, $this->id($this->bob), ['self' => false])->count(), 'The comment edit and the move are in the history of Bob.');
        $this->assertSame($alice + 1, $reader->createRootQuery(Author::class, $this->id($this->alice), ['self' => false])->count(), 'The move is in the history of Alice.');
    }

    public function testBlameOrigins(): void
    {
        $em = $this->entityManager();
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $stack->run(new BlameContext('console', 'app:rename'), function () use ($em): void {
            $this->alice->setFullname('Alice (console)');
            $em->flush();
        });
        $stack->run(new BlameContext('messenger', 'App\Message\Rename'), function () use ($em): void {
            $this->alice->setFullname('Alice (messenger)');
            $em->flush();
        });
        $stack->run(BlameContext::agent('support', 'rename_author'), function () use ($em): void {
            $this->alice->setFullname('Alice (agent)');
            $em->flush();
        });
        $this->provider->getAuditor()->getConfiguration()->setSecurityProvider(static fn (): array => [null, null]);
        $this->alice->setFullname('Alice (system)');
        $em->flush();
        foreach ([new BlameContext('console', 'audit:revert'), new BlameContext('messenger', 'App\Message\Revert'), BlameContext::agent('support', 'undo'), null] as $index => $within) {
            // a revert has the origin of the context it ran in
            $stack->run(BlameContext::revert(['T1'], $within), function () use ($em, $index): void {
                $this->alice->setFullname('Alice (revert '.$index.')');
                $em->flush();
            });
        }

        $stack->run(new BlameContext('import', data: ['origin' => 'console']), function () use ($em): void {
            $this->alice->setFullname('Alice (import)');
            $em->flush();
        });

        $reader = $this->reader();
        $id = $this->id($this->alice);
        foreach ([[BlameOrigin::Console, 2], [BlameOrigin::Messenger, 2], [BlameOrigin::Agent, 2], [BlameOrigin::System, 3]] as [$origin, $count]) {
            $this->assertSame($count, $reader->createRootQuery(Author::class, $id, ['blame_origin' => $origin])->count(), $origin->value);
        }

        $this->assertSame(12, $reader->createRootQuery(Author::class, $id, ['blame_origin' => BlameOrigin::Http])->count());
    }

    public function testThePageSizeIsPositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->createRootQuery(Author::class, $this->id($this->alice))->fetch(0);
    }

    public function testInvalidOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->createRootQuery(Author::class, $this->id($this->alice), ['paths' => ['unknown']]);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true, 'roots' => ['author']],
            Comment::class => ['enabled' => true, 'roots' => ['post', 'post.author']],
            Tag::class => ['enabled' => true],
        ]);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['batch_size' => $this->batchSize]));
    }

    private function setupEntities(): void
    {
        $em = $this->entityManager();

        // T1: Alice writes a post, commented twice
        $this->alice = new Author()->setFullname('Alice')->setEmail('alice@example.com');
        $this->bob = new Author()->setFullname('Bob')->setEmail('bob@example.com');
        $this->post = new Post()->setTitle('Hello')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2026-01-01'))->setAuthor($this->alice);
        $this->first = new Comment()->setBody('First')->setAuthor('Carol')->setCreatedAt(new \DateTimeImmutable('2026-01-01'))->setPost($this->post);
        $this->second = new Comment()->setBody('Second')->setAuthor('Dave')->setCreatedAt(new \DateTimeImmutable('2026-01-01'))->setPost($this->post);
        foreach ([$this->alice, $this->bob, $this->post, $this->first, $this->second] as $entity) {
            $em->persist($entity);
        }

        $em->flush();

        // T2: the post is renamed
        $this->post->setTitle('Hello world');
        $em->flush();

        // T3: a comment is edited
        $this->first->setBody('First!');
        $em->flush();

        // T4: the post moves to Bob
        $this->post->setAuthor($this->bob);
        $em->flush();

        // T5: Alice is renamed, the second comment is edited (now under Bob)
        $this->alice->setFullname('Alice Martin');
        $this->second->setBody('Second!');
        $em->flush();
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }

    private function id(object $entity): int
    {
        $this->assertTrue(method_exists($entity, 'getId'));
        $id = $entity->getId();
        \assert(\is_int($id));

        return $id;
    }

    private function describe(Entry $entry): string
    {
        $class = (string) $entry->entity;

        return \sprintf('%s#%s %s %s', mb_substr($class, (int) mb_strrpos($class, '\\') + 1), $entry->objectId, $entry->type, $entry->rootPath ?? '-');
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
    }
}
