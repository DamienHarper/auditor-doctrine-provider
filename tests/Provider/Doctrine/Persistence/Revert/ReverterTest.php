<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\Reverter;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Comment;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\StatementLog;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\User\User;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\ORM\Repository\RepositoryFactory;
use Gedmo\SoftDeleteable\SoftDeleteableListener;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ReverterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testAnUpdateIsUndoneAndAudited(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob')->setEmail('bob@example.com'));
        $this->provider->getAuditor()->getConfiguration()->setUserProvider(static fn (): User => new User('7', 'julie'));
        $this->entityManager()->clear();

        $plan = new Reverter($this->provider)->plan($transaction);
        $this->assertSame([['update', 'Author', ['fullname' => 'Ann', 'email' => 'ann@example.com']]], $this->summary($plan));
        $this->assertSame('Bob', $this->fresh(Author::class, $author->getId())->getFullname(), 'A plan writes nothing.');

        $this->assertSame(serialize($plan), serialize(new Reverter($this->provider)->revert($transaction)));
        $this->assertSame('Ann', $this->fresh(Author::class, $author->getId())->getFullname());

        $entry = $this->lastEntry(Author::class);
        $this->assertSame('update', $entry->type);
        $this->assertSame('julie', $entry->username);
        $this->assertSame(['revert', $transaction, ['transactions' => [$transaction]]], [$entry->via['type'] ?? null, $entry->via['label'] ?? null, $entry->via['data'] ?? null]);
        $this->assertNotSame($transaction, $entry->transactionId);
        $this->assertSame('Bob', $entry->getDiffs()['fullname']['old']);
        $this->assertSame('Ann', $entry->getDiffs()['fullname']['new']);
        $this->assertTrue($this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->isEmpty());

        // a revert is an action like another
        new Reverter($this->provider)->revert((string) $entry->transactionId);
        $this->assertSame('Bob', $this->fresh(Author::class, $author->getId())->getFullname());
    }

    public function testARevertedActionLeavesNothingToDo(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob'));
        new Reverter($this->provider)->revert($transaction);
        $last = $this->lastEntry(Author::class)->id;

        $this->assertTrue(new Reverter($this->provider)->revert($transaction)->isEmpty());
        $this->assertSame($last, $this->lastEntry(Author::class)->id);
    }

    public function testAConflictWritesNothing(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob')->setEmail('bob@example.com'));
        $this->flush(static fn (): Author => $author->setFullname('Carl'));

        try {
            new Reverter($this->provider)->revert($transaction);
            $this->fail('The author was renamed since.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Conflict], $this->kinds($exception->plan->obstacles));
        }

        $this->assertSame('bob@example.com', $this->fresh(Author::class, $author->getId())->getEmail());

        new Reverter($this->provider)->revert($transaction, ConflictStrategy::Skip);
        $fresh = $this->fresh(Author::class, $author->getId());
        $this->assertSame(['Carl', 'ann@example.com'], [$fresh->getFullname(), $fresh->getEmail()]);

        new Reverter($this->provider)->revert($transaction, ConflictStrategy::Overwrite);
        $this->assertSame('Ann', $this->fresh(Author::class, $author->getId())->getFullname());
    }

    /**
     * An author deleted with their posts (cascade), the comments of the posts, and the tags of one.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testObjectsDeletedInCascadeComeBackWithTheirIdentifiers(bool $snapshot): void
    {
        $this->assertSame($snapshot, $this->provider->getConfiguration()->isFullSnapshotOnRemoveEnabled());
        $entityManager = $this->entityManager();
        $this->deletePostsForGood();
        $author = $this->author('Ann');
        [$tag, $post, $comment] = [new Tag(), new Post(), new Comment()];
        $tag->setTitle('php');
        $post->setTitle('Hello')->setBody('World')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34'))->setAuthor($author);
        $comment->setBody('First')->setAuthor('Yoshi')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:35'))->setPost($post);
        $this->flush(static function () use ($entityManager, $tag, $post, $comment): void {
            $entityManager->persist($tag);
            $entityManager->persist($post);
            $entityManager->persist($comment);
        });
        $ids = [$author->getId(), $post->getId(), $comment->getId()];
        $this->flush(static fn (): Post => $post->setTitle('Hello again'));

        $transaction = $this->flush(static function () use ($entityManager, $author, $post, $comment): void {
            $entityManager->remove($comment);
            $entityManager->remove($post);
            $entityManager->remove($author);
        });
        $this->assertNull($entityManager->find(Author::class, $ids[0]));

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertEqualsCanonicalizing(['Author', 'Comment', 'Post'], array_column($this->summary($plan), 1));
        $comment = $this->fresh(Comment::class, $ids[2]);
        $this->assertSame('First', $comment->getBody());
        $this->assertSame('2020-01-17 22:17:35', $comment->getCreatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame($ids[1], $comment->getPost()->getId());
        $this->assertSame('Hello again', $comment->getPost()->getTitle());
        $this->assertSame('Ann', $comment->getPost()->getAuthor()->getFullname());
        $this->assertContains(ObstacleKind::MissingValue, $this->kinds($plan->notices), 'The tags of the post are told not to come back.');
        $this->assertSame('insert', $this->lastEntry(Comment::class)->type);

        // the identifiers are generated again
        $next = $this->author('Next');
        $this->assertGreaterThan($ids[0], $next->getId());
    }

    public function testACreationIsUndone(): void
    {
        $entityManager = $this->entityManager();
        $author = new Author();
        $author->setFullname('Ann')->setEmail('ann@example.com');
        $transaction = $this->flush(static fn () => $entityManager->persist($author));
        $id = $author->getId();

        new Reverter($this->provider)->revert($transaction);

        $entityManager->clear();
        $this->assertNull($entityManager->find(Author::class, $id));
        $this->assertSame('remove', $this->lastEntry(Author::class)->type);
    }

    public function testAnEntityCreatedWithTheOneThatRefersToItIsRemovedToo(): void
    {
        $entityManager = $this->entityManager();
        $this->deletePostsForGood();
        [$author, $post, $transaction] = $this->postWithItsAuthor();
        $ids = [$author->getId(), $post->getId()];

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertEqualsCanonicalizing(['Author', 'Post'], array_column($this->summary($plan), 1));
        $entityManager->clear();
        $this->assertNull($entityManager->find(Author::class, $ids[0]));
        $this->assertNull($entityManager->find(Post::class, $ids[1]));
    }

    public function testAnObjectThatOthersReferToIsNotDeleted(): void
    {
        $entityManager = $this->entityManager();
        $post = $this->post('Hello');
        $transaction = (string) $this->lastEntry(Post::class)->transactionId;
        $comment = new Comment();
        $comment->setBody('Since')->setAuthor('Yoshi')->setCreatedAt(new \DateTimeImmutable())->setPost($post);
        $this->flush(static fn () => $entityManager->persist($comment));

        $plan = new Reverter($this->provider)->plan($transaction, ConflictStrategy::Overwrite);

        $this->assertSame([ObstacleKind::Referenced], array_values(array_unique($this->kinds($plan->obstacles), SORT_REGULAR)));
        $this->assertSame(Comment::class.'#'.$comment->getId(), (string) $plan->obstacles[0]->object);
    }

    /**
     * The repositories that Symfony injects belong to the entity manager of the application.
     */
    public function testTheRepositoriesOfTheApplicationAreNotUsed(): void
    {
        $entityManager = $this->entityManager();
        $author = $this->author('Ann');
        $transaction = (string) $this->lastEntry(Author::class)->transactionId;
        $post = $this->post('Since');
        $this->flush(static fn (): Post => $post->setCoauthor($author));
        $entityManager->getConfiguration()->setRepositoryFactory(new readonly class($entityManager) implements RepositoryFactory {
            public function __construct(private EntityManagerInterface $entityManager) {}

            public function getRepository(EntityManagerInterface $entityManager, string $entityName): EntityRepository
            {
                return new EntityRepository($this->entityManager, $this->entityManager->getClassMetadata($entityName));
            }
        });

        $plan = new Reverter($this->provider)->plan($transaction);

        $this->assertSame(['coauthor'], array_column($plan->obstacles, 'field'));
    }

    /**
     * The deletion of an author cascades to its posts.
     */
    public function testAPostMovedToTheAuthorThatTheActionCreated(): void
    {
        $post = $this->post('Hello');
        $post->setAuthor($ann = $this->author('Ann'));
        $this->entityManager()->flush();
        $transaction = $this->flush(function () use ($post, &$bob): void {
            $this->entityManager()->persist($bob = new Author()->setFullname('Bob')->setEmail('bob@example.com'));
            $post->setAuthor($bob);
        });
        $ids = [$post->getId(), $ann->getId(), $bob?->getId()];

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertEqualsCanonicalizing(['Author', 'Post'], array_column($this->summary($plan), 1));
        $this->assertSame($ids[1], $this->fresh(Post::class, $ids[0])->getAuthor()?->getId());
        $this->assertNull($this->entityManager()->find(Author::class, $ids[2]));
    }

    public function testAnAuthorWithAPostSinceIsNotDeleted(): void
    {
        $author = $this->author('Ann');
        $transaction = (string) $this->lastEntry(Author::class)->transactionId;
        $post = $this->post('Since');
        $this->flush(static fn (): Post => $post->setCoauthor($author));

        $plan = new Reverter($this->provider)->plan($transaction, ConflictStrategy::Overwrite);

        $this->assertSame([ObstacleKind::Referenced], $this->kinds($plan->obstacles));
        $this->assertSame('coauthor', $plan->obstacles[0]->field);
    }

    public function testThePlanWrittenIsTheOneThatWasConfirmed(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob'));
        $reverter = new Reverter($this->provider);
        $confirmed = $reverter->plan($transaction, ConflictStrategy::Overwrite)->fingerprint();
        $this->flush(static fn (): Author => $author->setFullname('Carl'));

        try {
            $reverter->revert($transaction, ConflictStrategy::Overwrite, $confirmed);
            $this->fail('The author was renamed since the confirmation.');
        } catch (RevertException $exception) {
            $this->assertSame([], $exception->plan->obstacles);
            $this->assertSame('Carl', $exception->plan->operations[0]->previous['fullname']);
        }

        $this->assertSame('Carl', $this->fresh(Author::class, $author->getId())->getFullname());
        $reverter->revert($transaction, ConflictStrategy::Overwrite, $reverter->plan($transaction, ConflictStrategy::Overwrite)->fingerprint());
        $this->assertSame('Ann', $this->fresh(Author::class, $author->getId())->getFullname());
    }

    /**
     * On MySQL, a plain SELECT before a lock would hide what another transaction commits while the lock is waited for.
     */
    public function testEveryObjectIsLockedBeforeAnythingIsRead(): void
    {
        $author = $this->author('Ann');
        $post = $this->post('Hello');
        $transaction = $this->flush(static function () use ($author, $post): void {
            $author->setFullname('Bob');
            $post->setTitle('Bye');
        });
        $pdo = $this->entityManager()->getConnection()->getNativeConnection();
        $this->assertInstanceOf(\PDO::class, $pdo);
        $log = StatementLog::attach($pdo);

        try {
            new Reverter($this->provider)->revert($transaction);
        } finally {
            StatementLog::detach($pdo);
        }

        $first = $log->firstExecution('SELECT author');
        $this->assertNotNull($first);
        $this->assertSame($first + 1, $log->firstExecution('SELECT post'));
    }

    public function testAssociationsAndLinksAreUndone(): void
    {
        $entityManager = $this->entityManager();
        $post = $this->post('Hello');
        [$ann, $bob] = [$this->author('Ann'), $this->author('Bob')];
        [$php, $sql] = [new Tag(), new Tag()];
        $php->setTitle('php');
        $sql->setTitle('sql');
        $post->setAuthor($ann)->addTag($php);
        $this->flush(static function () use ($entityManager, $php, $sql): void {
            $entityManager->persist($php);
            $entityManager->persist($sql);
        });
        $transaction = $this->flush(static fn (): Post => $post->setAuthor($bob)->removeTag($php)->addTag($sql));

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertEqualsCanonicalizing(['update', 'link', 'unlink'], array_column($this->summary($plan), 0));
        $post = $this->fresh(Post::class, $post->getId());
        $this->assertSame('Ann', $post->getAuthor()->getFullname());
        $this->assertSame(['php'], array_values($post->getTags()->map(static fn (Tag $tag): ?string => $tag->getTitle())->toArray()));
    }

    public function testASoftDeletedObjectIsRestored(): void
    {
        $entityManager = $this->entityManager();
        $post = $this->post('Hello');
        $transaction = $this->flush(static fn () => $entityManager->remove($post));
        $this->assertInstanceOf(\DateTimeImmutable::class, $post->getDeletedAt());

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame([['restore', 'Post', []]], $this->summary($plan));
        $this->assertNull($this->fresh(Post::class, $post->getId())->getDeletedAt());
    }

    /**
     * The row of the soft deleted one stays, the author is deleted for good.
     */
    public function testAPostCreatedWithItsAuthor(): void
    {
        [$author, $post, $transaction] = $this->postWithItsAuthor();

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame([['update', 'Post', ['author' => null]], ['delete', 'Post', []], ['delete', 'Author', []]], $this->summary($plan));
        $row = $this->entityManager()->getConnection()->fetchAssociative('SELECT author_id, deleted_at FROM post WHERE id = ?', [$post->getId()]);
        $this->assertIsArray($row);
        $this->assertNull($row['author_id']);
        $this->assertNotNull($row['deleted_at']);
        $this->assertSame(0, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM author WHERE id = ?', [$author->getId()]));
    }

    /**
     * The post stays in the trash, its row does not prevent the deletion of the author.
     */
    public function testAPostCreatedWithItsAuthorThenPutInTheTrash(): void
    {
        [$author, $post, $transaction] = $this->postWithItsAuthor();
        $this->flush(function () use ($post): void {
            $post->setTitle('Changed since');
            $this->entityManager()->flush();
            $this->entityManager()->remove($post);
        });
        $ids = [$author->getId(), $post->getId()];

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame(['update', 'delete'], \array_map(static fn (RevertOperation $operation): string => $operation->kind->value, $plan->operations));
        $this->entityManager()->clear();
        $this->assertNotInstanceOf(Author::class, $this->entityManager()->find(Author::class, $ids[0]));
        $row = $this->entityManager()->getConnection()->fetchAssociative('SELECT * FROM post WHERE id = ?', [$ids[1]]);
        $this->assertIsArray($row);
        $this->assertNull($row['author_id']);
        $this->assertNotNull($row['deleted_at']);
        $this->assertSame('Changed since', $row['title']);
    }

    /**
     * The plan is checked, then written by two flushes.
     */
    public function testTheListenersOfAPostCreatedWithItsAuthor(): void
    {
        $transaction = $this->postWithItsAuthor()[2];
        $events = [];
        $this->entityManager()->getEventManager()->addEventListener([Events::preRemove, Events::postUpdate, Events::postFlush], new class($events) {
            /**
             * @param list<string> $events
             */
            public function __construct(public array &$events) {}

            public function preRemove(): void
            {
                $this->events[] = 'remove';
            }

            public function postUpdate(): void
            {
                $this->events[] = 'update';
            }

            public function postFlush(): void
            {
                $this->events[] = 'flush';
            }
        });

        try {
            new Reverter($this->provider)->revert($transaction, fingerprint: 'another one');
            $this->fail('This is not the plan that was confirmed.');
        } catch (RevertException) {
            $this->assertSame(['remove', 'remove'], $events);
        }

        $events = [];
        new Reverter($this->provider)->revert($transaction);
        $this->assertSame(['remove', 'remove', 'update', 'remove', 'remove', 'flush'], $events);
        $entries = new Reader($this->provider)->createQuery(Post::class, ['page' => 1, 'page_size' => 2])->execute();
        $this->assertEqualsCanonicalizing(['remove', 'update'], \array_map(static fn (Entry $entry): string => $entry->type, $entries));
    }

    /**
     * Emptying it would leave no trace.
     */
    public function testAPostWhoseAuthorIsNotAudited(): void
    {
        $transaction = $this->postWithItsAuthor()[2];
        $this->provider->getConfiguration()->setEntities([Author::class => ['enabled' => true], Post::class => ['enabled' => true, 'ignored_columns' => ['author']]]);

        $plan = new Reverter($this->provider)->plan($transaction);

        $this->assertSame([[ObstacleKind::Referenced, 'author']], \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind, $obstacle->field], $plan->obstacles));
    }

    public function testTheContextOfTheRevertKeepsItsUser(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob'));
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();

        $stack->run(new BlameContext('console', 'audit:revert', user: new User('cli', 'audit:revert')), fn (): RevertPlan => new Reverter($this->provider)->revert($transaction));

        $this->assertSame('audit:revert', $this->lastEntry(Author::class)->username);
    }

    public function testARevertInsideATransactionFollowsIt(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob'));
        $connection = $this->entityManager()->getConnection();
        $last = $this->lastEntry(Author::class)->id;

        $connection->beginTransaction();
        new Reverter($this->provider)->revert($transaction);
        $connection->rollBack();
        $this->assertSame('Bob', $this->fresh(Author::class, $author->getId())->getFullname());
        $this->assertSame($last, $this->lastEntry(Author::class)->id);

        $connection->beginTransaction();
        new Reverter($this->provider)->revert($transaction);
        $connection->commit();
        $this->assertSame('Ann', $this->fresh(Author::class, $author->getId())->getFullname());
        $this->assertSame('revert', $this->lastEntry(Author::class)->via['type'] ?? null);
    }

    public function testTheRunOfAnAgentIsRevertedAsAWhole(): void
    {
        $author = $this->author('Ann');
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $first = $stack->run(BlameContext::agent('support', 'rename', run: 'run_1'), fn (): string => $this->flush(static fn (): Author => $author->setFullname('Bob')));
        $second = $stack->run(BlameContext::agent('support', 'mail', run: 'run_1'), fn (): string => $this->flush(static fn (): Author => $author->setFullname('Carl')->setEmail('carl@example.com')));
        $stack->run(BlameContext::agent('support', 'other', run: 'run_2'), fn (): string => $this->flush(fn () => $this->entityManager()->getRepository(Author::class)->findAll()[0]->setFullname('Other')));

        $reverter = new Reverter($this->provider);
        $this->assertSame([$first, $second], $reverter->findAgentRun('run_1'));
        $this->assertSame([], $reverter->findAgentRun('run_3'));

        $reverter->revert($reverter->findAgentRun('run_1'));
        $author = $this->fresh(Author::class, $author->getId());
        $this->assertSame(['Ann', 'ann@example.com'], [$author->getFullname(), $author->getEmail()]);
    }

    public function testARevertMadeForAnAgentBelongsToItsRun(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob'));
        $reverter = new Reverter($this->provider);
        $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->run(BlameContext::agent('support', 'undo', run: 'run_1'), static fn (): RevertPlan => $reverter->revert($transaction));

        $entry = $this->lastEntry(Author::class);
        $this->assertSame('revert', $entry->via['type'] ?? null);
        $this->assertSame(BlameOrigin::Agent, BlameOrigin::fromEntry($entry));
        $this->assertSame([$entry->transactionId], $reverter->findAgentRun('run_1'));
        $this->assertSame([$entry->id], array_column(new Reader($this->provider)->createQuery(Author::class, ['blame_origin' => BlameOrigin::Agent])->execute(), 'id'));
    }

    /**
     * What the application throws while Doctrine writes: the reason is told, and nothing is written.
     */
    #[TestWith([Events::preRemove])]
    #[TestWith([Events::onFlush])]
    public function testAListenerMayRefuseAChange(string $event): void
    {
        $entityManager = $this->entityManager();
        $transaction = $this->flush(function () use (&$author): void {
            $author = $this->author('Ann');
        });
        $this->listen($event, static fn (): never => throw new \DomainException('Authors are kept.'));

        try {
            new Reverter($this->provider)->revert($transaction);
            $this->fail('The listener refused.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Rejected], $this->kinds($exception->plan->obstacles));
            $this->assertStringEndsWith('A listener of the application refused the changes: Authors are kept.', $exception->plan->obstacles[0]->message);
        }

        $this->assertInstanceOf(Author::class, $author);
        $this->assertSame(1, (int) $entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM author WHERE id = ?', [$author->getId()]));
    }

    /**
     * A date of creation, a slug: "prePersist" takes the entity for a new one.
     */
    public function testAListenerDoesNotReplaceTheValuesOfThePlan(): void
    {
        $author = $this->author('Ann');
        $id = $author->getId();
        $transaction = $this->flush(fn () => $this->entityManager()->remove($author));
        $this->listen(Events::prePersist, static fn (PrePersistEventArgs $event): Author => $event->getObject()->setFullname('New'));

        $plan = new Reverter($this->provider)->revert($transaction);

        $this->assertSame('Ann', $plan->operations[0]->values['fullname']);
        $this->assertSame('Ann', $this->fresh(Author::class, $id)->getFullname());
    }

    public function testAListenerMayRefuseANewEntity(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(fn () => $this->entityManager()->remove($author));
        $this->listen(Events::prePersist, static fn (): never => throw new \DomainException('No author.'));

        $this->assertSame([ObstacleKind::Rejected], $this->kinds(new Reverter($this->provider)->plan($transaction)->obstacles));
    }

    /**
     * Not a choice of the application: a table is missing, the connection is lost….
     */
    public function testAnErrorOfTheDatabaseIsNotAnObstacle(): void
    {
        $author = $this->author('Ann');
        $transaction = $this->flush(static fn (): Author => $author->setFullname('Bob'));
        $error = $this->exceptionOfTheDatabase();
        $this->listen(Events::onFlush, static fn (): never => throw $error);

        $this->expectExceptionObject($error);
        new Reverter($this->provider)->revert($transaction);
    }

    /**
     * A mistake in the mapping or in a listener, not a choice of the application.
     */
    #[TestWith([Events::preRemove])]
    #[TestWith([Events::onFlush])]
    public function testAnErrorOfDoctrineIsNotAnObstacle(string $event): void
    {
        $transaction = $this->flush(function (): void {
            $this->author('Ann');
        });
        $error = new ORMInvalidArgumentException('A new entity was found through a relationship.');
        $this->listen($event, static fn (): never => throw $error);

        $this->expectExceptionObject($error);
        new Reverter($this->provider)->revert($transaction);
    }

    public function testATransactionWithoutEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('There is no audit entry for this transaction.');

        new Reverter($this->provider)->plan('01ARZ3NDEKTSV4RRFFQ69G5FAV');
    }

    public function testNoTransactionGiven(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Give the id of the transaction to revert.');

        new Reverter($this->provider)->plan([]);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['full_snapshot_on_remove' => true === ($this->providedData()[0] ?? false)]));
    }

    private function listen(string $event, \Closure $listener): void
    {
        $this->entityManager()->getEventManager()->addEventListener($event, new readonly class($listener) {
            public function __construct(private \Closure $listener) {}

            /**
             * @param array<mixed> $arguments
             */
            public function __call(string $name, array $arguments): void
            {
                ($this->listener)(...$arguments);
            }
        });
    }

    private function exceptionOfTheDatabase(): DBALException
    {
        try {
            $this->entityManager()->getConnection()->executeQuery('SELECT * FROM a_missing_table');
        } catch (DBALException $exception) {
            return $exception;
        }

        self::fail('The table does not exist.');
    }

    private function deletePostsForGood(): void
    {
        $eventManager = $this->entityManager()->getEventManager();
        foreach ($eventManager->getListeners(Events::onFlush) as $listener) {
            if ($listener instanceof SoftDeleteableListener) {
                $eventManager->removeEventListener(Events::onFlush, $listener);
            }
        }
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();
    }

    /**
     * @return array{Author, Post, string}
     */
    private function postWithItsAuthor(): array
    {
        $author = new Author();
        $author->setFullname('Ann')->setEmail('ann@example.com');
        $post = new Post();
        $post->setTitle('Hello')->setBody('World')->setCreatedAt(new \DateTimeImmutable())->setAuthor($author);
        $transaction = $this->flush(function () use ($author, $post): void {
            $this->entityManager()->persist($author);
            $this->entityManager()->persist($post);
        });

        return [$author, $post, $transaction];
    }

    private function author(string $name): Author
    {
        $author = new Author();
        $author->setFullname($name)->setEmail(mb_strtolower($name).'@example.com');
        $this->entityManager()->persist($author);
        $this->entityManager()->flush();

        return $author;
    }

    private function post(string $title): Post
    {
        $post = new Post();
        $post->setTitle($title)->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2020-01-17 22:17:34'));
        $this->entityManager()->persist($post);
        $this->entityManager()->flush();

        return $post;
    }

    /**
     * Flushes a change, and returns the transaction id of its entries.
     */
    private function flush(callable $change): string
    {
        $change();
        $this->entityManager()->flush();
        $last = null;
        foreach ([Author::class, Post::class, Comment::class, Tag::class] as $class) {
            if ($this->provider->hasAuditTable($class)) {
                $last = max($last, new Reader($this->provider)->createQuery($class, ['page_size' => 1, 'page' => 1])->execute()[0]->transactionId ?? null);
            }
        }

        return (string) $last;
    }

    private function lastEntry(string $class): Entry
    {
        $query = new Reader($this->provider)->createQuery($class)->resetOrderBy()->addOrderBy(Query::ID)->limit(1);

        return $query->execute()[0];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function fresh(string $class, ?int $id): object
    {
        $this->entityManager()->clear();
        $entity = $this->entityManager()->find($class, $id);
        $this->assertInstanceOf($class, $entity);

        return $entity;
    }

    /**
     * @return list<array{string, string, array<string, mixed>}>
     */
    private function summary(RevertPlan $plan): array
    {
        return \array_map(static fn (RevertOperation $operation): array => [
            $operation->kind->value,
            basename(str_replace('\\', '/', $operation->object->class)),
            $operation->values,
        ], $plan->operations);
    }

    /**
     * @param list<Obstacle> $obstacles
     *
     * @return list<ObstacleKind>
     */
    private function kinds(array $obstacles): array
    {
        return array_column($obstacles, 'kind');
    }
}
