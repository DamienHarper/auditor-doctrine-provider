<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Direct INSERT statements with `direct_queries: 'audit'`.
 *
 * @internal
 */
#[Small]
final class DirectQueryInsertTest extends TestCase
{
    use BlogSchemaSetupTrait;

    /** @var array<string, mixed> */
    private array $options = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $logs = [];

    private ?int $seeded = null;

    public function testAnInsertIsAudited(): void
    {
        $count = $this->connection()->executeStatement('INSERT INTO tag (title) VALUES (?)', ['New tag']);

        $this->assertSame(1, $count, 'The number of rows, as without audit.');
        $id = (int) $this->connection()->fetchOne("SELECT id FROM tag WHERE title = 'New tag'");
        $entries = $this->newEntries();
        $this->assertCount(1, $entries);
        $this->assertSame('insert', $entries[0]['type']);
        $this->assertSame((string) $id, (string) $entries[0]['object_id']);
        $this->assertTrue($entries[0]['diffs']['direct']);
        $this->assertSame(['title' => ['new' => 'New tag', 'old' => null]], $entries[0]['diffs']['changes'], 'The generated identifier is left out, as in a flush.');
        $this->assertSame('New tag', $entries[0]['diffs']['source']['label']);
    }

    /**
     * Several rows given by VALUES get consecutive identifiers on MySQL in every innodb_autoinc_lock_mode.
     */
    public function testTheRowsOfAnInsertAreAudited(): void
    {
        $count = $this->connection()->executeStatement("INSERT INTO tag (title) VALUES ('a'), ('b'), ('c')");

        $this->assertSame(3, $count);
        $ids = \array_map(\strval(...), $this->connection()->fetchFirstColumn("SELECT id FROM tag WHERE title IN ('a', 'b', 'c') ORDER BY id"));
        $entries = $this->newEntries();
        $this->assertSame($ids, \array_map(static fn (array $entry): string => (string) $entry['object_id'], $entries));
        $this->assertSame(['a', 'b', 'c'], \array_map(static fn (array $entry): mixed => $entry['diffs']['changes']['title']['new'], $entries));
        $this->assertCount(1, array_unique(array_column($entries, 'transaction_id')));
        $this->assertSame($this->lastInsertIdOf($ids), (string) $this->connection()->lastInsertId(), 'The identifier the database gives without the audit.');
    }

    /**
     * MySQL without RETURNING: the identifiers read back are apart by auto_increment_increment.
     */
    public function testTheIdentifiersApartByTheIncrement(): void
    {
        $connection = $this->connection();
        if ($this->hasInsertReturning()) {
            $this->markTestSkipped('MySQL.');
        }

        $connection->executeStatement('SET SESSION auto_increment_increment = 3');

        try {
            $connection->executeStatement("INSERT INTO tag (title) VALUES ('a'), ('b'), ('c')");
        } finally {
            $connection->executeStatement('SET SESSION auto_increment_increment = 1');
        }

        $ids = \array_map(\intval(...), $connection->fetchFirstColumn("SELECT id FROM tag WHERE title IN ('a', 'b', 'c') ORDER BY id"));
        $this->assertSame([$ids[0], $ids[0] + 3, $ids[0] + 6], $ids);
        $this->assertSame($ids, \array_map(static fn (array $entry): int => (int) $entry['object_id'], $this->newEntries()));
    }

    /**
     * MySQL without RETURNING: rows that cannot all be read back by the identifiers computed (here, an increment
     * changed after it was read) are refused, the statement rolled back.
     */
    public function testRowsThatCannotBeReadBackAreRefused(): void
    {
        $connection = $this->connection();
        if ($this->hasInsertReturning()) {
            $this->markTestSkipped('MySQL.');
        }

        // the increment is read once per connection
        $connection->executeStatement("INSERT INTO tag (title) VALUES ('first')");
        $connection->executeStatement('SET SESSION auto_increment_increment = 2');

        try {
            $this->expectRefusal('1 of the 2 rows it inserted could be read back', static fn (): int|string => $connection->executeStatement("INSERT INTO tag (title) VALUES ('a'), ('b')"));
        } finally {
            $connection->executeStatement('SET SESSION auto_increment_increment = 1');
        }

        $this->assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM tag WHERE title IN ('a', 'b')"));
        $this->assertCount(1, $this->newEntries());
    }

    /**
     * With one INSERT per entry, the provider reads the identifier of each entry from the connection, which keeps the
     * one of the direct INSERT for the application.
     */
    public function testTheIdentifiersOfTheEntriesWrittenOneByOne(): void
    {
        $this->rebuild(['batch_size' => 0]);
        $ids = new \ArrayObject();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use ($ids): void {
            $ids[] = $event->getPayload()['id'] ?? null;
        }, -1_000_001);
        $connection = $this->connection();
        // the INSERT of the entries is prepared at the commit of the first direct INSERT, not by the seeding
        $this->provider->reset();

        $connection->executeStatement("INSERT INTO tag (title) VALUES ('first')");
        $this->assertNotSame((int) $connection->fetchOne('SELECT MAX(id) FROM tag_audit'), $this->maxTagId());
        $this->assertSame($this->maxTagId(), (int) $connection->lastInsertId(), 'Kept while the INSERT of its entry is prepared.');
        $connection->executeStatement("UPDATE tag SET title = 'first, changed' WHERE title = 'first'");
        $connection->beginTransaction();
        $connection->executeStatement("INSERT INTO tag (title) VALUES ('second')");
        $connection->commit();

        $this->assertSame(\array_map(static fn (array $entry): int => (int) $entry['id'], $this->newEntries()), $ids->getArrayCopy());
        $this->assertSame($this->maxTagId(), (int) $connection->lastInsertId(), 'The application gets the one of its INSERT.');
    }

    public function testATrailingSemicolon(): void
    {
        $this->assertSame(1, $this->connection()->executeStatement("INSERT INTO tag (title) VALUES ('semicolon');  "));
        $this->assertSame(1, $this->connection()->executeStatement("INSERT INTO tag (title) VALUES ('comment -- in a string') -- a comment"));
        $titles = ['semicolon', 'comment -- in a string'];
        if ($this->hasInsertReturning()) {
            // MySQL runs a comment after the semicolon as a second statement: no identifier is read back
            $this->assertSame(1, $this->connection()->executeStatement("INSERT INTO tag (title) VALUES ('comment'); -- a comment\n/* and another */"));
            $titles[] = 'comment';
        }

        $this->assertSame($titles, \array_map(static fn (array $entry): mixed => $entry['diffs']['changes']['title']['new'], $this->newEntries()));
    }

    /**
     * A listener of the audit events runs while the entries are written at the commit: its statements are direct
     * queries too.
     */
    public function testADirectQueryOfAListenerOfTheAuditEvents(): void
    {
        $connection = $this->connection();
        $done = false;
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static function () use ($connection, &$done): void {
            if (!$done) {
                $done = true;
                $connection->executeStatement("UPDATE tag SET title = 'by the listener' WHERE title = 'listened'");
            }
        });

        $connection->executeStatement("INSERT INTO tag (title) VALUES ('listened')");

        $entries = $this->newEntries();
        $this->assertSame(['insert', 'update'], array_column($entries, 'type'));
        $this->assertTrue($entries[1]['diffs']['direct']);
        $this->assertSame('by the listener', $entries[1]['diffs']['changes']['title']['new']);
    }

    public function testAnInsertSelectIsAudited(): void
    {
        $sql = 'INSERT INTO tag (title) SELECT title FROM post WHERE id <= 2';
        if (!$this->readsSelectedRows()) {
            $this->expectRefusal('not consecutive', fn (): int|string => $this->connection()->executeStatement($sql));

            return;
        }

        $this->assertSame(2, $this->connection()->executeStatement($sql));
        $this->assertSame(['First post', 'Second post'], $this->sorted(\array_map(static fn (array $entry): mixed => $entry['diffs']['changes']['title']['new'], $this->newEntries())));
    }

    public function testAQueryAndAPreparedStatement(): void
    {
        $result = $this->connection()->executeQuery("INSERT INTO tag (title) VALUES ('by query')");
        $this->assertSame([], $result->fetchAllAssociative(), 'The statement returns no row, as without audit.');
        $this->assertSame(1, $result->rowCount());

        $statement = $this->connection()->prepare('INSERT INTO tag (title) VALUES (?)');
        $statement->bindValue(1, 'prepared 1');
        $this->assertSame(1, $statement->executeStatement());
        $statement->bindValue(1, 'prepared 2');
        $this->assertSame(1, $statement->executeStatement());

        $this->assertSame(['by query', 'prepared 1', 'prepared 2'], \array_map(static fn (array $entry): mixed => $entry['diffs']['changes']['title']['new'], $this->newEntries()));
    }

    /**
     * The reads of the auditor and the audit INSERTs written at the commit change the last identifier of the
     * database: the application gets the one of its statement.
     */
    public function testTheLastInsertIdIsTheOneOfTheStatement(): void
    {
        $connection = $this->connection();
        $connection->executeStatement("INSERT INTO tag (title) VALUES ('first')");
        $this->assertSame($this->maxTagId(), (int) $connection->lastInsertId(), 'Outside of a transaction.');

        // the identifiers of the audit table run ahead of those of the tags
        $connection->executeStatement("UPDATE tag SET title = 'first, changed' WHERE title = 'first'");

        $connection->beginTransaction();
        $connection->executeStatement("INSERT INTO tag (title) VALUES ('second')");
        $connection->commit();
        $this->assertNotSame((int) $connection->fetchOne('SELECT MAX(id) FROM tag_audit'), $this->maxTagId());
        $this->assertSame($this->maxTagId(), (int) $connection->lastInsertId(), 'After the commit of a transaction.');

        // a flush gives the identifiers of its own INSERTs
        $entityManager = $this->entityManager();
        $author = new Author()->setFullname('Jane')->setEmail('jane@example.com');
        $entityManager->persist($author);
        $entityManager->flush();
        $this->assertSame($author->getId(), (int) $connection->fetchOne("SELECT id FROM author WHERE fullname = 'Jane'"));
        $this->assertCount(3, $this->newEntries());
    }

    public function testAnIdentifierSetByTheStatement(): void
    {
        $sql = "INSERT INTO tag (id, title) VALUES (100, 'set')";
        if (!$this->hasInsertReturning()) {
            $this->expectRefusal('it sets the identifier of the rows', fn (): int|string => $this->connection()->executeStatement($sql));

            return;
        }

        $this->connection()->executeStatement($sql);

        $entries = $this->newEntries();
        $this->assertSame('100', (string) $entries[0]['object_id']);
        $this->assertSame(['title'], array_keys($entries[0]['diffs']['changes']));
    }

    public function testUpsertsAreRefused(): void
    {
        $platform = $this->connection()->getDatabasePlatform();
        $statements = $platform instanceof AbstractMySQLPlatform
            ? ["INSERT INTO tag (id, title) VALUES (1, 'x') ON DUPLICATE KEY UPDATE title = 'x'", "REPLACE INTO tag (id, title) VALUES (1, 'x')"]
            : ["INSERT INTO tag (id, title) VALUES (1, 'x') ON CONFLICT (id) DO UPDATE SET title = 'x'"];
        if ($platform instanceof SQLitePlatform) {
            $statements[] = "INSERT OR REPLACE INTO tag (id, title) VALUES (1, 'x')";
            $statements[] = "REPLACE INTO tag (id, title) VALUES (1, 'x')";
        }

        foreach ($statements as $sql) {
            $this->expectRefusal('conflict with', fn (): int|string => $this->connection()->executeStatement($sql));
        }

        $this->assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM tag WHERE title = 'x'"), 'Refused before they run.');
    }

    /**
     * Where RETURNING gives the rows inserted only, the rows skipped get no entry.
     */
    public function testTheRowsSkippedOnConflict(): void
    {
        $platform = $this->connection()->getDatabasePlatform();
        $sql = match (true) {
            $platform instanceof AbstractMySQLPlatform => "INSERT IGNORE INTO tag (id, title) VALUES (1, 'dup'), (100, 'new')",
            $platform instanceof SQLitePlatform => "INSERT OR IGNORE INTO tag (id, title) VALUES (1, 'dup'), (100, 'new')",
            default => "INSERT INTO tag (id, title) VALUES (1, 'dup'), (100, 'new') ON CONFLICT DO NOTHING",
        };
        if (!$this->hasInsertReturning()) {
            $this->expectRefusal('it sets the identifier', fn (): int|string => $this->connection()->executeStatement($sql));
            $this->expectRefusal('INSERT IGNORE skips', fn (): int|string => $this->connection()->executeStatement("INSERT IGNORE INTO tag (title) VALUES ('new')"));

            return;
        }

        $this->assertSame(1, $this->connection()->executeStatement($sql));

        $entries = $this->newEntries();
        $this->assertCount(1, $entries);
        $this->assertSame('100', (string) $entries[0]['object_id']);
    }

    public function testAReturningClauseOfTheStatementIsRefused(): void
    {
        if (!$this->hasInsertReturning()) {
            $this->markTestSkipped('No INSERT … RETURNING.');
        }

        $this->expectRefusal('RETURNING clause of its own', fn (): array => $this->connection()->executeQuery("INSERT INTO tag (title) VALUES ('x') RETURNING id")->fetchAllAssociative());
    }

    public function testTheRowsOverTheLimit(): void
    {
        $this->rebuild(['direct_queries_max_rows' => 1]);

        $this->expectRefusal('it inserts more than 1 rows', fn (): int|string => $this->connection()->executeStatement("INSERT INTO tag (title) VALUES ('a'), ('b')"));
        $this->assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM tag WHERE title IN ('a', 'b')"), 'Refused before it runs.');

        if (!$this->hasInsertReturning()) {
            return;
        }

        // counted once it has run: rolled back
        $this->expectRefusal('it inserted more than 1 rows', fn (): int|string => $this->connection()->executeStatement('INSERT INTO tag (title) SELECT title FROM post'));
        $this->assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM tag WHERE title IN (SELECT title FROM post)'));
        $this->assertSame([], $this->newEntries());
    }

    public function testTheRowsOverTheLimitRunWithoutAuditWithLog(): void
    {
        $this->rebuild(['direct_queries_max_rows' => 1, 'direct_queries_unsupported' => Configuration::DIRECT_QUERIES_UNSUPPORTED_LOG]);
        $events = $this->events();

        $result = $this->connection()->executeQuery("INSERT INTO tag (title) VALUES ('a'), ('b')");

        $this->assertSame([], $result->fetchAllAssociative());
        $this->assertSame(2, $result->rowCount());
        $this->assertSame([], $this->newEntries());
        $this->assertCount(1, $this->logs);
        $this->assertSame(2, $this->logs[0][1]['rows']);
        $this->assertSame(DirectQueryOutcome::NotAudited, $events[0]->outcome);

        if (!$this->hasInsertReturning()) {
            return;
        }

        // counted once it has run: the identifier the database gives, read past the rows kept for the entries
        $this->connection()->executeStatement('INSERT INTO tag (title) SELECT title FROM post');
        $ids = \array_map(\strval(...), $this->connection()->fetchFirstColumn('SELECT id FROM tag WHERE title IN (SELECT title FROM post) ORDER BY id'));
        $this->assertGreaterThan(1, \count($ids));
        $this->assertSame($this->lastInsertIdOf($ids), (string) $this->connection()->lastInsertId());
        $this->assertSame([], $this->newEntries());
    }

    public function testTheEntriesOfARolledBackTransactionAreNotWritten(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->executeStatement("INSERT INTO tag (title) VALUES ('rolled back')");
        $connection->rollBack();

        $this->assertSame([], $this->newEntries());
    }

    public function testAnEventTellsTheRowsAudited(): void
    {
        $events = $this->events();
        $this->connection()->executeStatement("INSERT INTO tag (title) VALUES ('told')");

        $this->assertCount(1, $events);
        $this->assertSame(DirectQueryOutcome::Audited, $events[0]->outcome);
        $this->assertSame(1, $events[0]->changes);
        $this->assertSame("INSERT INTO tag (title) VALUES ('told')", $events[0]->sql, 'The statement of the application.');
    }

    public function testAFlushIsAuditedOnce(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new Tag()->setTitle('flushed'));
        $entityManager->flush();

        $entries = $this->newEntries();
        $this->assertCount(1, $entries);
        $this->assertArrayNotHasKey('direct', $entries[0]['diffs']);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ]);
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
     * @param \Closure(): mixed $statement
     */
    private function expectRefusal(string $reason, \Closure $statement): void
    {
        try {
            $statement();
            $this->fail('The statement is refused.');
        } catch (UnauditableQueryException $exception) {
            $this->assertStringContainsString($reason, $exception->getMessage());
            $this->assertSame([Tag::class], $exception->entities);
        }
    }

    /**
     * Whether the rows of an INSERT … SELECT can be read back: with INSERT … RETURNING, or innodb_autoinc_lock_mode 0 or
     * 1.
     */
    private function readsSelectedRows(): bool
    {
        return $this->hasInsertReturning() || 2 !== (int) $this->connection()->fetchOne('SELECT @@innodb_autoinc_lock_mode');
    }

    private function hasInsertReturning(): bool
    {
        $platform = $this->connection()->getDatabasePlatform();

        return !$platform instanceof AbstractMySQLPlatform || $platform instanceof MariaDBPlatform;
    }

    /**
     * The identifier the database gives for the rows of a statement: the first one on MySQL and MariaDB, the last one
     * elsewhere.
     *
     * @param list<string> $ids
     */
    private function lastInsertIdOf(array $ids): string
    {
        return $this->connection()->getDatabasePlatform() instanceof AbstractMySQLPlatform ? $ids[0] : $ids[\count($ids) - 1];
    }

    private function maxTagId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT MAX(id) FROM tag');
    }

    /**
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
        $entityManager = $this->provider->getAuditingServiceForEntity(Tag::class)->getEntityManager();
        $this->seeded ??= (int) $entityManager->getConnection()->fetchOne('SELECT MAX(id) FROM tag_audit');

        return $entityManager;
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    /**
     * Entries of the tags written after the seeding, with their decoded diffs.
     *
     * @return list<array<string, mixed>>
     */
    private function newEntries(): array
    {
        $this->assertNotNull($this->seeded);
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM tag_audit WHERE id > ? ORDER BY id', [$this->seeded]);

        return \array_map(static function (array $row): array {
            $row['diffs'] = json_decode((string) $row['diffs'], true);

            return $row;
        }, $rows);
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<mixed>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
