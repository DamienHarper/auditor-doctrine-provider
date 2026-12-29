<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\Reverter;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\BlogSchemaSetupTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Agents and reverts on chained audit tables.
 *
 * @internal
 */
#[Small]
final class RevertIntegrityTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testTheChainsStayValid(): void
    {
        $entityManager = $this->entityManager();
        $author = new Author();
        $author->setFullname('Ann')->setEmail('ann@example.com');
        $tag = new Tag();
        $tag->setTitle('php');
        $post = new Post();
        $post->setTitle('Hello')->setBody('World')->setCreatedAt(new \DateTimeImmutable())->setAuthor($author)->addTag($tag);
        $entityManager->persist($author);
        $entityManager->persist($tag);
        $entityManager->persist($post);
        $this->byAgent(static fn () => $entityManager->flush());
        $created = $this->lastTransaction(Post::class);
        $this->byAgent(static function () use ($entityManager, $author): void {
            $author->setFullname('Élodie « ü » "x"')->setEmail('bob@example.com');
            $entityManager->flush();
        });
        $renamed = $this->lastTransaction(Author::class);
        $manager = new IntegrityManager($this->provider);
        foreach (array_keys($manager->getChainedTables()) as $table) {
            $manager->seal($table);
        }

        $reverter = new Reverter($this->provider);
        $this->assertSame([$created, $renamed], $reverter->findAgentRun('run-1'));
        $reverter->revert($renamed);
        $this->assertChainsAreValid();
        $reverter->revert($created);
        $this->assertChainsAreValid();
        // the revert of the revert creates the post again
        $reverter->revert($this->lastTransaction(Post::class), ConflictStrategy::Skip);
        $this->assertChainsAreValid();
        $entityManager->clear();
        $this->assertSame('Ann', $entityManager->find(Author::class, $author->getId())?->getFullname());
        $this->assertSame('revert', new Reader($this->provider)->createQuery(Post::class)->execute()[0]->via['type'] ?? null);
    }

    public function testWhatAnAlteredEntryHoldsIsNotWritten(): void
    {
        $author = $this->author();
        $author->setFullname('Bob');
        $this->entityManager()->flush();
        $transaction = $this->lastTransaction(Author::class);
        $id = $this->alterLastEntry(Author::class, '"Ann"', '"Eve"');

        foreach (ConflictStrategy::cases() as $strategy) {
            try {
                new Reverter($this->provider)->revert($transaction, $strategy);
                $this->fail('The entry was modified.');
            } catch (RevertException $exception) {
                $this->assertSame([ObstacleKind::Altered], array_column($exception->plan->obstacles, 'kind'));
                $this->assertSame(Author::class.'#'.$author->getId(), (string) $exception->plan->obstacles[0]->object);
                $this->assertStringContainsString(\sprintf('its audit entry %d ("author_audit")', $id), $exception->plan->obstacles[0]->message);
            }
        }

        // an erasure that is recorded makes the chain valid, not the erased value
        new IntegrityManager($this->provider)->recordRedaction('author_audit', $id);
        $this->assertChainsAreValid();
        $this->assertSame([ObstacleKind::Altered], array_column(new Reverter($this->provider)->plan($transaction)->obstacles, 'kind'));

        $this->entityManager()->clear();
        $this->assertSame('Bob', $this->entityManager()->find(Author::class, $author->getId())?->getFullname());
    }

    /**
     * Without its hash, an entry looks like the ones written before the chain.
     */
    public function testAnEntryThatLostItsHashIsAltered(): void
    {
        $author = $this->author();
        $author->setFullname('Bob');
        $this->entityManager()->flush();
        $transaction = $this->lastTransaction(Author::class);
        $id = $this->alterLastEntry(Author::class, '"Ann"', '"Eve"');
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement('UPDATE author_audit SET hash = NULL, previous_hash = NULL WHERE id = ?', [$id]);
        $this->assertSame([ObstacleKind::Altered], array_column(new Reverter($this->provider)->plan($transaction)->obstacles, 'kind'));

        // written before the chain
        $connection->executeStatement('UPDATE author_audit SET hash = NULL, previous_hash = NULL WHERE id <= ?', [$id]);
        $this->assertSame([], new Reverter($this->provider)->plan($transaction)->obstacles);
    }

    public function testAnAlteredEntryOfTheHistoryOfADeletedEntityIsToldToo(): void
    {
        $author = $this->author();
        $this->alterLastEntry(Author::class, '"Ann"', '"Eve"');
        $this->entityManager()->remove($author);
        $this->entityManager()->flush();

        $plan = new Reverter($this->provider)->plan($this->lastTransaction(Author::class));

        $this->assertSame([ObstacleKind::Altered], array_column($plan->obstacles, 'kind'));
    }

    public function testTheObjectThatAnAlteredEntryNamesIsNotTrusted(): void
    {
        $author = $this->author();
        $author->setFullname('Bob');
        $this->entityManager()->flush();
        $this->alterLastEntry(Author::class, 'Blog\\\Author"', 'Blog\\\Tag"');

        $plan = new Reverter($this->provider)->plan($this->lastTransaction(Author::class));

        $this->assertSame([ObstacleKind::Altered], array_column($plan->obstacles, 'kind'));
        $this->assertSame(Author::class.'#'.$author->getId(), (string) $plan->obstacles[0]->object);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration([
            'integrity' => true,
            'integrity_signing_key' => KeyPair::generate()->secretKey,
        ]));
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager();
    }

    private function author(): Author
    {
        $author = new Author();
        $author->setFullname('Ann')->setEmail('ann@example.com');
        $this->entityManager()->persist($author);
        $this->entityManager()->flush();

        return $author;
    }

    private function byAgent(\Closure $change): void
    {
        $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()
            ->run(BlameContext::agent('l’agent "support"', tool: 'rename', call: 'c/1', run: 'run-1'), $change)
        ;
    }

    private function lastTransaction(string $class): string
    {
        return (string) new Reader($this->provider)->createQuery($class)->resetOrderBy()->addOrderBy(Query::ID)->limit(1)->execute()[0]->transactionId;
    }

    /**
     * Someone who can write in the database replaces a value in the last entry of an entity.
     */
    private function alterLastEntry(string $class, string $from, string $to): int
    {
        $entry = new Reader($this->provider)->createQuery($class)->resetOrderBy()->addOrderBy(Query::ID)->limit(1)->execute()[0];
        $connection = $this->entityManager()->getConnection();
        $table = new Reader($this->provider)->getEntityAuditTableName($class);
        $diffs = $connection->fetchOne(\sprintf('SELECT diffs FROM %s WHERE id = ?', $table), [$entry->id]);
        $this->assertIsString($diffs);
        $this->assertStringContainsString($from, $diffs);
        $connection->update($table, ['diffs' => str_replace($from, $to, $diffs)], ['id' => $entry->id]);

        return (int) $entry->id;
    }

    private function assertChainsAreValid(): void
    {
        $manager = new IntegrityManager($this->provider);
        $tables = array_keys($manager->getChainedTables());
        $this->assertContains('post_audit', $tables);
        foreach ($tables as $table) {
            $report = $manager->verify($table);
            $this->assertTrue($report->isValid(), $table);
            $this->assertSame([], $report->getViolations(), $table);
        }
    }
}
