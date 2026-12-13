<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Model\Entry;
use DH\Auditor\Reader\AuditStatisticsInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\ValueSide;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use DH\Auditor\User\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The blame, value and extra data criteria of Reader::find(), and the counts of AuditStatisticsInterface.
 *
 * @internal
 */
#[Small]
final class ReaderCriteriaTest extends TestCase
{
    use ReaderTrait;
    use SchemaSetupTrait;

    private const string ALICE = '42';

    private const string ADMIN = '1';

    public function testOrigins(): void
    {
        $this->assertSame(['insert Console'], $this->read(new EntryCriteria(origins: ['console'])));
        $this->assertSame(['insert Console'], $this->read(new EntryCriteria(origins: ['console', 'messenger'])));
        $this->assertNotContains('insert Console', $this->read(new EntryCriteria(origins: ['http'])));
    }

    public function testAnonymous(): void
    {
        $this->assertSame(['insert Anonymous'], $this->read(new EntryCriteria(anonymous: true)));
    }

    public function testImpersonation(): void
    {
        $this->assertSame(['insert Impersonated'], $this->read(new EntryCriteria(impersonated: true)));
        $this->assertSame(['insert Impersonated'], $this->read(new EntryCriteria(impersonatorId: self::ADMIN)));
        $this->assertSame([], $this->read(new EntryCriteria(impersonatorId: self::ALICE)), 'The id of the impersonated user does not match.');
        $this->assertSame(['insert Impersonated'], $this->read(new EntryCriteria(blameIds: [self::ALICE], impersonated: true)), 'The impersonated user is the blamed one.');
    }

    public function testFieldValues(): void
    {
        $this->assertSame(['insert Web'], $this->read(new EntryCriteria(fieldValues: [new FieldValue('title', 'Web')])));
        $this->assertSame(['update Web edited'], $this->read(new EntryCriteria(fieldValues: [new FieldValue('title', 'Web', ValueSide::Old)])));
        $this->assertSame(['update Web edited'], $this->read(new EntryCriteria(fieldValues: [new FieldValue('title', 'Web edited')])));
        $this->assertSame([], $this->read(new EntryCriteria(fieldValues: [new FieldValue('title', 'Web'), new FieldValue('title', 'Web edited')])), 'All the values must match.');
        $this->assertSame([], $this->read(new EntryCriteria(fieldValues: [new FieldValue('title', 'web edited ')])));
    }

    public function testFieldValueOfAnAssociation(): void
    {
        $author = $this->entityManager()->getRepository(Author::class)->findOneBy(['fullname' => 'John']);
        $this->assertInstanceOf(Author::class, $author);

        $this->assertSame(['insert With author'], $this->read(new EntryCriteria(entities: [Post::class], fieldValues: [new FieldValue('author', (int) $author->getId())])), 'A to-one association is compared with the id of the object.');
        $this->assertSame(['insert With author'], $this->read(new EntryCriteria(entities: [Post::class], fieldValues: [new FieldValue('author', (string) $author->getId())])));
    }

    public function testExtraData(): void
    {
        $this->assertSame(['insert Web', 'update Web edited'], $this->read(new EntryCriteria(extraData: ['route' => 'app_post'])));
        $this->assertSame(['update Web edited'], $this->read(new EntryCriteria(extraData: ['route' => 'app_post', 'step' => 2])));
        $this->assertSame([], $this->read(new EntryCriteria(extraData: ['route' => 'app_author'])));
    }

    public function testCount(): void
    {
        $reader = $this->createReader();
        $this->assertInstanceOf(AuditStatisticsInterface::class, $reader);

        $count = $reader->count(new EntryCriteria());
        $this->assertCount($count->entries, $reader->find(new EntryCriteria(), 1_000)->entries);
        $this->assertSame(8, $count->entries);
        $this->assertSame(6, $count->actions, 'One action per flush: five posts (one with its author), one update.');
        $this->assertSame([Author::class, Post::class], array_keys($count->entities));
        $this->assertSame([Author::class, Post::class], array_keys($reader->count(new EntryCriteria(entities: [Post::class, Author::class]))->entities), 'Sorted by FQCN.');
        $this->assertSame(['entries' => 2, 'actions' => 1], $count->entities[Author::class], 'The insert of the author and its association with the post, in the flush of the post.');
        $this->assertSame(['entries' => 6, 'actions' => 6], $count->entities[Post::class]);

        $console = $reader->count(new EntryCriteria(entities: [Post::class], origins: ['console']));
        $this->assertSame(1, $console->entries);
        $this->assertSame(['entries' => 1, 'actions' => 1], $console->entities[Post::class]);

        $days = $reader->countActionsByDay(new EntryCriteria());
        $this->assertSame(6, array_sum($days));
        foreach (array_keys($days) as $day) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $day);
        }

        $this->assertSame([], $reader->countActionsByDay(new EntryCriteria(since: new \DateTimeImmutable('+1 day'))));

        // the history of a post reads no author (no entity has roots): the author is counted as nothing
        $web = $reader->find(new EntryCriteria(fieldValues: [new FieldValue('title', 'Web')]))->entries[0]->objectId;
        $history = $reader->count(new EntryCriteria(entities: [Post::class, Author::class], rootClass: Post::class, rootId: $web));
        $this->assertSame([Author::class => ['entries' => 0, 'actions' => 0], Post::class => ['entries' => 2, 'actions' => 2]], $history->entities);
        $this->assertSame(2, $history->entries);
    }

    /**
     * Type and title of each entry of a post matching $criteria, sorted.
     *
     * @return list<string>
     */
    private function read(EntryCriteria $criteria): array
    {
        $read = [];
        $after = null;
        do {
            $page = $this->createReader()->find($criteria, 100, $after);
            foreach ($page->entries as $entry) {
                if (Post::class === $entry->entity) {
                    $read[] = $entry->type.' '.$this->title($entry);
                }
            }

            $after = $page->nextCursor;
        } while ($page->hasMore());

        sort($read);

        return $read;
    }

    private function title(Entry $entry): string
    {
        $title = $entry->getDiffs()['title']['new'] ?? '';

        return \is_scalar($title) ? (string) $title : '';
    }

    private function setupEntities(): void
    {
        $configuration = $this->provider->getAuditor()->getConfiguration();

        $this->blame(new User(self::ALICE, 'alice'));
        $step = 1;
        $configuration->setExtraDataProvider(static function () use (&$step): array {
            return ['route' => 'app_post', 'step' => $step];
        });
        $web = $this->createPost('Web');
        $step = 2;
        $web->setTitle('Web edited');
        $this->entityManager()->flush();
        $configuration->setExtraDataProvider(static fn (): ?array => null);

        $configuration->getBlameContextStack()->run(new BlameContext('console', 'app:sync'), fn (): Post => $this->createPost('Console'));

        $this->blame(null);
        $this->createPost('Anonymous');

        $this->blame(new User(self::ALICE, 'alice', impersonator: new User(self::ADMIN, 'admin')));
        $this->createPost('Impersonated');

        $this->blame(new User(self::ALICE, 'alice'));
        $author = new Author();
        $author->setFullname('John')->setEmail('john@example.com');
        $this->createPost('With author', $author);
    }

    private function blame(?User $user): void
    {
        $this->provider->getAuditor()->getConfiguration()->setUserProvider(static fn (): ?User => $user);
    }

    private function createPost(string $title, ?Author $author = null): Post
    {
        $post = new Post();
        $post->setTitle($title)->setBody('body')->setCreatedAt(new \DateTimeImmutable());
        if ($author instanceof Author) {
            $post->setAuthor($author);
        }

        $this->entityManager()->persist($post);
        $this->entityManager()->flush();

        return $post;
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager();
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
        ]);
    }
}
