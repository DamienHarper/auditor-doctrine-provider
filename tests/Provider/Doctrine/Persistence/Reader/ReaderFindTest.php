<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Reader as the provider-agnostic AuditReaderInterface of the core.
 *
 * @internal
 */
#[Small]
final class ReaderFindTest extends TestCase
{
    use BlogSchemaSetupTrait;
    use ReaderTrait;

    private const array ENTITIES = [Author::class, Comment::class, Post::class, Tag::class];

    public function testImplementsTheCoreContract(): void
    {
        $this->assertInstanceOf(AuditReaderInterface::class, $this->createReader());
    }

    public function testReadableEntities(): void
    {
        $reader = $this->createReader();
        $expected = self::ENTITIES;
        sort($expected);

        $this->assertSame($expected, $reader->getReadableEntities());

        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Post::class !== $entity);
        $this->assertNotContains(Post::class, $reader->getReadableEntities());
        $this->assertCount(3, $reader->getReadableEntities());
    }

    public function testFindReadsEveryEntityPageAfterPage(): void
    {
        $reader = $this->createReader();
        $total = 0;
        foreach (self::ENTITIES as $entity) {
            $total += $reader->createQuery($entity, ['page_size' => null])->count();
        }

        foreach ([1, 3, 1_000] as $limit) {
            $read = $this->readAll($reader, new EntryCriteria(), $limit);
            $this->assertCount($total, $read, \sprintf('Pages of %d entries.', $limit));
            $this->assertCount($total, array_unique(array_map(static fn (Entry $entry): string => $entry->entity.'#'.$entry->id, $read)), 'No entry is read twice.');

            $keys = array_map(static fn (Entry $entry): string => $entry->getSortKey(), $read);
            $sorted = $keys;
            rsort($sorted);
            $this->assertSame($sorted, $keys, 'Most recent first.');
        }
    }

    public function testPagesKeepTransactionsWhole(): void
    {
        $reader = $this->createReader();
        $page = $reader->find(new EntryCriteria(), 1);

        $this->assertTrue($page->hasMore());
        $last = $page->entries[\count($page->entries) - 1];
        $next = $reader->find(new EntryCriteria(), 1, $page->nextCursor);
        $this->assertNotSame($last->transactionId, $next->entries[0]->transactionId, 'The next page starts with another transaction.');
    }

    public function testObjectHistory(): void
    {
        $reader = $this->createReader();
        $expected = array_map(static fn (Entry $entry): ?int => $entry->id, $reader->createQuery(Post::class, ['object_id' => '1', 'page_size' => null])->execute());

        $page = $reader->find(new EntryCriteria(entities: [Post::class], objectId: '1'), 100);

        $this->assertNotSame([], $expected);
        $this->assertSame($expected, array_map(static fn (Entry $entry): ?int => $entry->id, $page->entries));
        $this->assertFalse($page->hasMore());
        $this->assertSame([Post::class], array_values(array_unique(array_map(static fn (Entry $entry): ?string => $entry->entity, $page->entries))));
    }

    public function testTypesAndTransaction(): void
    {
        $reader = $this->createReader();

        $inserts = $this->readAll($reader, new EntryCriteria(types: ['insert']), 100);
        $this->assertNotSame([], $inserts);
        $this->assertSame(['insert'], array_values(array_unique(array_map(static fn (Entry $entry): string => $entry->type, $inserts))));

        $transactionId = $inserts[0]->transactionId;
        $this->assertIsString($transactionId);
        $expected = 0;
        foreach ($reader->getAuditsByTransactionId($transactionId) as $entries) {
            $expected += \count($entries);
        }

        $page = $reader->find(new EntryCriteria(transactionId: $transactionId), 1_000);
        $this->assertCount($expected, $page->entries);
        $this->assertSame([$transactionId], array_values(array_unique(array_map(static fn (Entry $entry): ?string => $entry->transactionId, $page->entries))));
    }

    public function testBlameIdsAndChangedFields(): void
    {
        $reader = $this->createReader();
        $all = \count($this->readAll($reader, new EntryCriteria(entities: [Author::class]), 1_000));

        foreach ([
            [new EntryCriteria(entities: [Author::class], blameIds: [1]), ['blame_id' => 1]],
            [new EntryCriteria(entities: [Author::class], changedFields: ['fullname']), ['changed_field' => 'fullname']],
        ] as [$criteria, $options]) {
            $expected = $reader->createQuery(Author::class, $options + ['page_size' => null])->count();
            $this->assertGreaterThan(0, $expected, json_encode($options, JSON_THROW_ON_ERROR));
            $this->assertLessThan($all, $expected, json_encode($options, JSON_THROW_ON_ERROR));
            $this->assertCount($expected, $this->readAll($reader, $criteria, 1_000), json_encode($options, JSON_THROW_ON_ERROR));
        }
    }

    public function testDates(): void
    {
        $reader = $this->createReader();
        $all = \count($this->readAll($reader, new EntryCriteria(), 1_000));

        $this->assertCount($all, $this->readAll($reader, new EntryCriteria(since: new \DateTimeImmutable('-1 day')), 1_000));
        $this->assertTrue($reader->find(new EntryCriteria(until: new \DateTimeImmutable('-1 day')), 10)->isEmpty());
        $this->assertTrue($reader->find(new EntryCriteria(since: new \DateTimeImmutable('+1 day')), 10)->isEmpty());
        $this->assertCount($all, $this->readAll($reader, new EntryCriteria(since: new \DateTimeImmutable('-1 day', new \DateTimeZone('Pacific/Kiritimati')), until: new \DateTimeImmutable('+1 day')), 1_000));
    }

    public function testEntitiesTheUserCannotReadAreSkipped(): void
    {
        $reader = $this->createReader();
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Post::class !== $entity);

        $read = $this->readAll($reader, new EntryCriteria(), 1_000);
        $this->assertNotSame([], $read);
        $this->assertNotContains(Post::class, array_map(static fn (Entry $entry): ?string => $entry->entity, $read));

        $this->expectException(AccessDeniedException::class);
        $reader->find(new EntryCriteria(entities: [Post::class]));
    }

    public function testUnknownEntity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not audited');

        $this->createReader()->find(new EntryCriteria(entities: ['App\Unknown']));
    }

    public function testInvalidCursor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createReader()->find(new EntryCriteria(), 10, 'not-a-cursor');
    }

    public function testInvalidLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page size must be at least 1.');

        $this->createReader()->find(new EntryCriteria(), 0);
    }

    /**
     * @return list<Entry>
     */
    private function readAll(Reader $reader, EntryCriteria $criteria, int $limit): array
    {
        $read = [];
        $after = null;
        do {
            $page = $reader->find($criteria, $limit, $after);
            $this->assertInstanceOf(EntryPage::class, $page);
            array_push($read, ...$page->entries);
            $after = $page->nextCursor;
        } while ($page->hasMore());

        return $read;
    }
}
