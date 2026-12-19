<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Retention;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Retention\RetentionPruner;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The rows of the audit root index go with the entries of a chained table, even when its prune checkpoint could not
 * be published.
 *
 * @internal
 */
#[Small]
final class RetentionChainedRootIndexTest extends TestCase
{
    use SchemaSetupTrait;

    public function testAPruneWhoseCheckpointIsNotPublishedPrunesTheIndexToo(): void
    {
        $connection = $this->connection();
        $connection->executeStatement("UPDATE post_audit SET created_at = '2000-01-01 00:00:00' WHERE type = 'insert'");
        $this->assertSame(2, $this->indexRows());
        $failure = new \RuntimeException('Unreachable storage.');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function () use ($failure): never {
            throw $failure;
        });

        try {
            new RetentionPruner($this->provider)->pruneEntity(Post::class, new RetentionPolicy('P1D'), null);
            $this->fail('The failure of the listener is reported.');
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            $this->assertSame($failure, $checkpointDispatchException->getPrevious());
            $this->assertCount(2, $checkpointDispatchException->statements, 'The entries, then the index rows.');
            $this->assertStringStartsWith('DELETE FROM post_audit', $checkpointDispatchException->statements[0]);
            $this->assertStringContainsString('audit_root', $checkpointDispatchException->statements[1]);
        }

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM post_audit'));
        $this->assertSame(1, $this->indexRows());
        $this->assertCount(1, new IntegrityManager($this->provider)->getCheckpoints('post_audit'), 'The prune checkpoint is stored.');
    }

    private function indexRows(): int
    {
        return (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM audit_root WHERE audit_table = 'post_audit'");
    }

    private function connection(): Connection
    {
        return $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager()->getConnection();
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true, 'integrity' => true, 'roots' => ['author']],
        ]);
    }

    private function setupEntities(): void
    {
        $em = $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager();

        $author = new Author()->setFullname('Alice')->setEmail('alice@example.com');
        $post = new Post()->setTitle('Hello')->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2026-01-01'))->setAuthor($author);
        $em->persist($author);
        $em->persist($post);
        $em->flush();

        $post->setTitle('Hello world');
        $em->flush();
    }
}
