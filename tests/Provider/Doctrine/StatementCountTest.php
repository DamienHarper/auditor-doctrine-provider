<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine;

use DH\Auditor\Provider\Doctrine\Auditing\Snapshot\Snapshotter;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\StatementLog;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Statements the auditing adds to a flush, per scenario and batch size: a guard against performance regressions.
 *
 * The counts are exact, on every platform: a change that adds a statement (a prepare() per entry, a read per entity)
 * fails here before any benchmark shows it, and a change that removes one updates the expectation. Only the statements
 * of the auditing are counted: those on the audit tables, and the reads (the scenarios read nothing themselves).
 *
 * @internal
 */
#[Small]
final class StatementCountTest extends TestCase
{
    use SchemaSetupTrait;

    private const int CHANGES = 3;

    private int|string $batchSize = 0;

    private bool $integrity = false;

    private string $directQueries = Configuration::DIRECT_QUERIES_IGNORE;

    /**
     * @var array<class-string, array<string, mixed>>
     */
    private array $entities = [];

    private ?StatementLog $log = null;

    protected function tearDown(): void
    {
        StatementLog::detach($this->nativeConnection());
        $this->tearDownEntitySchemas();
        $this->tearDownAuditSchemas();
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideOneInsertCases')]
    public function testOneInsert(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->flushAuthors(1);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideOneInsertCases(): iterable
    {
        $expected = ['INSERT author_audit' => self::statements(1, 1)];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];

        yield 'batch_size 2' => [2, $expected];
    }

    /**
     * One flush per entity, each in its own database transaction: the INSERT statement of the audit table is prepared
     * once and executed for every flush.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideOneInsertPerFlushCases')]
    public function testOneInsertPerFlush(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        for ($i = 1; $i <= self::CHANGES; ++$i) {
            $this->flushAuthors(1);
        }

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideOneInsertPerFlushCases(): iterable
    {
        $expected = ['INSERT author_audit' => self::statements(1, self::CHANGES)];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];

        yield 'batch_size 2' => [2, $expected];
    }

    /**
     * A long-running process resets the provider between messages: the statements kept across transactions, which may
     * reference a stale connection, are prepared again.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideAResetPreparesTheStatementsAgainCases')]
    public function testAResetPreparesTheStatementsAgain(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->flushAuthors(1);
        $this->provider->reset();
        $this->flushAuthors(1);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideAResetPreparesTheStatementsAgainCases(): iterable
    {
        $expected = ['INSERT author_audit' => self::statements(2, 2)];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideInsertsInOneFlushCases')]
    public function testInsertsInOneFlush(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->flushAuthors(self::CHANGES);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideInsertsInOneFlushCases(): iterable
    {
        // one statement per entry
        yield 'batch_size 0' => [0, ['INSERT author_audit' => self::statements(1, self::CHANGES)]];

        // one multi-row statement
        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT author_audit' => self::statements(1, 1)]];

        // two rows once the batch is full, the last one at the commit by the single-row statement
        yield 'batch_size 2' => [2, ['INSERT author_audit' => self::statements(2, 2)]];
    }

    /**
     * Several flushes in one database transaction: the entries are written at its commit.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideInsertsInOneFlushCases')]
    public function testFlushesInOneTransaction(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->entityManager()->wrapInTransaction(function (): void {
            for ($i = 1; $i <= self::CHANGES; ++$i) {
                $this->flushAuthors(1);
            }
        });

        $this->assertStatements($expected);
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChangesOfSeededEntitiesCases')]
    public function testUpdatesInOneFlush(int|string $batchSize, array $expected): void
    {
        $authors = $this->seedAuthors($batchSize);

        foreach ($authors as $author) {
            $author->setFullname($author->getFullname().' Doe');
        }

        $this->entityManager()->flush();

        $this->assertStatements($expected);
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChangesOfSeededEntitiesCases')]
    public function testRemovalsInOneFlush(int|string $batchSize, array $expected): void
    {
        $authors = $this->seedAuthors($batchSize);

        foreach ($authors as $author) {
            $this->entityManager()->remove($author);
        }

        $this->entityManager()->flush();

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideChangesOfSeededEntitiesCases(): iterable
    {
        // the statement prepared for the entries of the seeding flush is reused
        yield 'batch_size 0' => [0, ['INSERT author_audit' => self::statements(0, self::CHANGES)]];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT author_audit' => self::statements(1, 1)]];

        // two rows once the batch is full, the last one by the single-row statement of the seeding flush
        yield 'batch_size 2' => [2, ['INSERT author_audit' => self::statements(1, 2)]];
    }

    /**
     * An association is recorded on both sides.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideAssociationsInOneFlushCases')]
    public function testAssociationsInOneFlush(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);
        $em = $this->entityManager();
        $post = new Post()->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34'));
        $tags = [];
        for ($i = 1; $i <= self::CHANGES; ++$i) {
            $tags[] = new Tag()->setTitle('tag'.$i);
        }

        foreach ([$post, ...$tags] as $entity) {
            $em->persist($entity);
        }

        $em->flush();
        $this->record();

        foreach ($tags as $tag) {
            $post->addTag($tag);
        }

        $em->flush();

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideAssociationsInOneFlushCases(): iterable
    {
        // the statements prepared for the entries of the seeding flush are reused
        yield 'batch_size 0' => [0, [
            'INSERT post_audit' => self::statements(0, self::CHANGES),
            'INSERT tag_audit' => self::statements(0, self::CHANGES),
        ]];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, [
            'INSERT post_audit' => self::statements(1, 1),
            'INSERT tag_audit' => self::statements(1, 1),
        ]];

        // two rows once the batch is full, the last one by the single-row statement of the seeding flush
        yield 'batch_size 2' => [2, [
            'INSERT post_audit' => self::statements(1, 2),
            'INSERT tag_audit' => self::statements(1, 2),
        ]];
    }

    /**
     * Each entry of an entity with roots adds a row to the root index (the post records the association of each
     * comment).
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideInsertsWithRootsInOneFlushCases')]
    public function testInsertsWithRootsInOneFlush(int|string $batchSize, array $expected): void
    {
        $this->entities = [Comment::class => ['enabled' => true, 'roots' => ['post']]];
        $this->useBatchSize($batchSize);
        $em = $this->entityManager();
        $post = new Post()->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34'));
        $em->persist($post);
        $em->flush();
        $this->record();

        for ($i = 1; $i <= self::CHANGES; ++$i) {
            $comment = new Comment()->setBody('Comment '.$i)->setAuthor('Author '.$i)->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34'));
            $em->persist($comment->setPost($post));
        }

        $em->flush();

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideInsertsWithRootsInOneFlushCases(): iterable
    {
        yield 'batch_size 0' => [0, [
            'INSERT audit_root' => self::statements(1, self::CHANGES),
            'INSERT comment_audit' => self::statements(1, self::CHANGES),
            'INSERT post_audit' => self::statements(0, self::CHANGES),
        ]];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, [
            'INSERT audit_root' => self::statements(1, 1),
            'INSERT comment_audit' => self::statements(1, 1),
            'INSERT post_audit' => self::statements(1, 1),
        ]];

        // an entry and its root row fill the batch: each early flush writes one row per table, by the single-row
        // statements
        yield 'batch_size 2' => [2, [
            'INSERT audit_root' => self::statements(1, self::CHANGES),
            'INSERT comment_audit' => self::statements(1, self::CHANGES),
            'INSERT post_audit' => self::statements(1, 2),
        ]];
    }

    /**
     * The first chained entry of a table written by a provider creates its head if missing, then locks it and moves it.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideTheFirstChainedFlushCreatesTheHeadCases')]
    public function testTheFirstChainedFlushCreatesTheHead(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, true);

        $this->flushAuthors(1);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideTheFirstChainedFlushCreatesTheHeadCases(): iterable
    {
        $expected = [
            'INSERT audit_chain' => self::statements(1, 1),
            'INSERT author_audit' => self::statements(1, 1),
            'SELECT audit_chain' => self::statements(1, 1),
            'UPDATE audit_chain' => self::statements(1, 1),
        ];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];
    }

    /**
     * A chained table (integrity) adds two statements per database transaction, whatever its number of flushes and
     * entries: the head locked, then moved.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChainedFlushesInOneTransactionCases')]
    public function testChainedFlushesInOneTransaction(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, true);
        // the head created, then found (known from then on)
        $this->flushAuthors(1);
        $this->flushAuthors(1);
        $this->record();

        $this->entityManager()->wrapInTransaction(function (): void {
            for ($i = 1; $i <= self::CHANGES; ++$i) {
                $this->flushAuthors(1);
            }
        });

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideChainedFlushesInOneTransactionCases(): iterable
    {
        $head = [
            'SELECT audit_chain' => self::statements(1, 1),
            'UPDATE audit_chain' => self::statements(1, 1),
        ];

        yield 'batch_size 0' => [0, ['INSERT author_audit' => self::statements(0, self::CHANGES)] + $head];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT author_audit' => self::statements(1, 1)] + $head];
    }

    /**
     * The heads of the tables of a transaction are locked by one statement, and each moved by its own.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChainedAssociationsInOneFlushCases')]
    public function testChainedAssociationsInOneFlush(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, true);
        $em = $this->entityManager();
        $post = new Post()->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34'));
        $tags = [];
        for ($i = 1; $i <= self::CHANGES; ++$i) {
            $tags[] = new Tag()->setTitle('tag'.$i);
        }

        foreach ([$post, ...$tags] as $entity) {
            $em->persist($entity);
        }

        $em->flush();
        // the heads created, then found (known from then on)
        $post->setTitle('Post 2');
        foreach ($tags as $tag) {
            $tag->setTitle($tag->getTitle().' 2');
        }

        $em->flush();
        $this->record();

        foreach ($tags as $tag) {
            $post->addTag($tag);
        }

        $em->flush();

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideChainedAssociationsInOneFlushCases(): iterable
    {
        $heads = [
            'SELECT audit_chain' => self::statements(1, 1),
            'UPDATE audit_chain' => self::statements(1, 2),
        ];

        yield 'batch_size 0' => [0, [
            'INSERT post_audit' => self::statements(0, self::CHANGES),
            'INSERT tag_audit' => self::statements(0, self::CHANGES),
        ] + $heads];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, [
            'INSERT post_audit' => self::statements(1, 1),
            'INSERT tag_audit' => self::statements(1, 1),
        ] + $heads];
    }

    /**
     * A provider with this batch size and its schema, then the statements counted from now on (record() starts again).
     */
    /**
     * A transaction that writes to a table whose head is known and to one whose head is not upserts both, so that
     * the heads are all locked in one order (an upsert locks an existing head at once on MySQL and MariaDB).
     */
    public function testKnownHeadsAreUpsertedWithANewOne(): void
    {
        $this->useBatchSize(0, true);
        // the head of author_audit created, then found (known from then on)
        $this->flushAuthors(1);
        $this->flushAuthors(1);
        $this->record();

        $em = $this->entityManager();
        $em->persist(new Author()->setFullname('Author')->setEmail('author@example.com'));
        $em->persist(new Post()->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34')));
        $em->flush();

        $this->assertInstanceOf(StatementLog::class, $this->log);
        $this->assertSame(['prepared' => 2, 'executed' => 2], $this->log->counts()['INSERT audit_chain'] ?? null);
    }

    /**
     * A snapshot of a chained table locks the head before it reads the audit table: on SQLite, a transaction that reads
     * before it writes fails when another one writes meanwhile.
     */
    public function testASnapshotLocksTheHeadBeforeItReads(): void
    {
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO, true);
        $this->provider->getAuditor()->getConfiguration()->disable();
        $this->flushAuthors(2);
        $this->provider->getAuditor()->getConfiguration()->enable();
        $this->record();

        $this->assertSame(2, new Snapshotter($this->provider)->snapshot(Author::class)->snapshotted);

        $this->assertInstanceOf(StatementLog::class, $this->log);
        $lock = $this->log->firstExecution('SELECT audit_chain');
        $read = $this->log->firstExecution('SELECT author_audit');
        $this->assertNotNull($lock);
        $this->assertNotNull($read);
        $this->assertLessThan($read, $lock);
    }

    /**
     * Watching the direct queries adds no statement to a flush. The INSERT statement of the audit table, prepared
     * by the seeding flush, is reused.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideAFlushWithDirectQueriesAuditedCases')]
    public function testAFlushWithDirectQueriesAudited(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, directQueries: Configuration::DIRECT_QUERIES_AUDIT);
        $authors = $this->flushAuthors(self::CHANGES);
        $this->record();

        foreach ($authors as $author) {
            $author->setFullname('Changed');
        }

        $this->entityManager()->remove($authors[0]);
        $this->entityManager()->flush();

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideAFlushWithDirectQueriesAuditedCases(): iterable
    {
        yield 'batch_size 0' => [0, ['INSERT author_audit' => self::statements(0, self::CHANGES)]];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT author_audit' => self::statements(1, 1)]];
    }

    /**
     * A direct UPDATE reads its rows before it runs, then again by identifier; a DELETE reads them before only.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideDirectQueriesCases')]
    public function testDirectQueries(int|string $batchSize, string $sql, array $expected): void
    {
        $this->useBatchSize($batchSize, directQueries: Configuration::DIRECT_QUERIES_AUDIT);
        $this->flushAuthors(self::CHANGES);
        $this->record();

        $this->entityManager()->getConnection()->executeStatement($sql, [0]);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideDirectQueriesCases(): iterable
    {
        $update = "UPDATE author SET fullname = 'Changed' WHERE id > ?";
        $delete = 'DELETE FROM author WHERE id > ?';

        yield 'update, batch_size 0' => [0, $update, ['INSERT author_audit' => self::statements(0, self::CHANGES), 'SELECT author' => self::statements(2, 2)]];

        yield 'update, batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $update, ['INSERT author_audit' => self::statements(1, 1), 'SELECT author' => self::statements(2, 2)]];

        yield 'delete, batch_size 0' => [0, $delete, ['INSERT author_audit' => self::statements(0, self::CHANGES), 'SELECT author' => self::statements(1, 1)]];

        yield 'delete, batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $delete, ['INSERT author_audit' => self::statements(1, 1), 'SELECT author' => self::statements(1, 1)]];
    }

    /**
     * @return array{prepared: int, executed: int}
     */
    private static function statements(int $prepared, int $executed): array
    {
        return ['prepared' => $prepared, 'executed' => $executed];
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    private function assertStatements(array $expected): void
    {
        $this->assertInstanceOf(StatementLog::class, $this->log);
        if (isset($expected['SELECT audit_chain']) && $this->entityManager()->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            // SQLite has no FOR UPDATE: each locking read of the heads writes them unchanged first
            $locks = $expected['SELECT audit_chain'];
            $update = $expected['UPDATE audit_chain'] ?? self::statements(0, 0);
            $expected['UPDATE audit_chain'] = self::statements($update['prepared'] + $locks['prepared'], $update['executed'] + $locks['executed']);
        }

        ksort($expected);
        $this->assertSame($expected, $this->log->counts(
            static fn (string $verb, string $table): bool => 'SELECT' === $verb || str_ends_with($table, '_audit') || \in_array($table, ['audit_root', 'audit_chain'], true)
        ));
    }

    private function useBatchSize(int|string $batchSize, bool $integrity = false, string $directQueries = Configuration::DIRECT_QUERIES_IGNORE): void
    {
        $this->tearDownEntitySchemas();
        $this->tearDownAuditSchemas();

        $this->batchSize = $batchSize;
        $this->integrity = $integrity;
        $this->directQueries = $directQueries;
        $this->createAndInitDoctrineProvider();
        // the connection outlives the provider: its insert buffer keeps the statements of the previous tests
        $this->provider->reset();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();

        // attached before anything is prepared, record() or not: a statement keeps the class it was prepared with
        $this->log = StatementLog::attach($this->nativeConnection());
    }

    /**
     * Counts the statements from now on.
     */
    private function record(): void
    {
        $this->assertInstanceOf(StatementLog::class, $this->log);
        $this->log->clear();
    }

    /**
     * @return list<Author>
     */
    private function seedAuthors(int|string $batchSize): array
    {
        $this->useBatchSize($batchSize);
        $authors = $this->flushAuthors(self::CHANGES);
        $this->record();

        return $authors;
    }

    /**
     * @return list<Author>
     */
    private function flushAuthors(int $count): array
    {
        $em = $this->entityManager();
        $authors = [];
        for ($i = 1; $i <= $count; ++$i) {
            $authors[] = $author = new Author()->setFullname('Author '.$i)->setEmail('author'.$i.'@example.com');
            $em->persist($author);
        }

        $em->flush();

        return $authors;
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities($this->entities + [
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ]);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['batch_size' => $this->batchSize, 'integrity' => $this->integrity, 'direct_queries' => $this->directQueries]));
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
    }

    private function nativeConnection(): \PDO
    {
        $native = $this->entityManager()->getConnection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $native);

        return $native;
    }
}
