<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing;

use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use DH\Auditor\Tests\Provider\Doctrine\Traits\ReaderTrait;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * An association field listed in "ignored_columns" writes no associate/dissociate entry.
 *
 * @internal
 */
#[Small]
final class IgnoredAssociationsTest extends TestCase
{
    use ReaderTrait;
    use SchemaSetupTrait;

    public function testIgnoredInverseSideCollectionWritesNoAssociationEntry(): void
    {
        $this->configure(Author::class, ['ignored_columns' => ['posts']]);
        $entityManager = $this->getEntityManager();

        $authorA = $this->createAuthor('Author A');
        $authorB = $this->createAuthor('Author B');

        $post = new Post();
        $post->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
        $post->setAuthor($authorA);
        $entityManager->persist($post);
        $entityManager->flush();

        $post->setAuthor($authorB);
        $entityManager->flush();

        $entityManager->remove($post);
        $entityManager->flush();

        $this->assertSame([], $this->associationTypes(Author::class), 'No associate/dissociate entry for an ignored collection.');
    }

    public function testInverseSideCollectionIsAuditedWhenItIsNotIgnored(): void
    {
        $this->configure(Author::class, ['ignored_columns' => ['email']]);
        $entityManager = $this->getEntityManager();

        $authorA = $this->createAuthor('Author A');
        $authorB = $this->createAuthor('Author B');

        $post = new Post();
        $post->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
        $post->setAuthor($authorA);
        $entityManager->persist($post);
        $entityManager->flush();

        $post->setAuthor($authorB);
        $entityManager->flush();

        $types = $this->associationTypes(Author::class);
        $this->assertContains(TransactionType::ASSOCIATE, $types);
        $this->assertContains(TransactionType::DISSOCIATE, $types);
    }

    public function testOnlyTheIgnoredSideOfAManyToManyIsSilenced(): void
    {
        $this->configure(Post::class, ['ignored_columns' => ['tags']]);
        $entityManager = $this->getEntityManager();

        $post = new Post();
        $post->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
        $tag = new Tag();
        $tag->setTitle('Tag');
        $post->addTag($tag);
        $entityManager->persist($tag);
        $entityManager->persist($post);
        $entityManager->flush();

        $this->assertSame([], $this->associationTypes(Post::class));
        $this->assertSame([TransactionType::ASSOCIATE], $this->associationTypes(Tag::class));
    }

    public function testGloballyIgnoredAssociationWritesNoAssociationEntry(): void
    {
        $this->configure(Author::class, []);
        $entityManager = $this->getEntityManager();

        $author = $this->createAuthor('Author A');

        $post = new Post();
        $post->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
        $post->setAuthor($author);
        $entityManager->persist($post);
        $entityManager->flush();

        $this->assertSame([], $this->associationTypes(Author::class));
    }

    public function testAssociationIgnoredByTheResolverIsEvaluatedPerObject(): void
    {
        $this->configure(Author::class, []);
        $this->provider->getConfiguration()->setIgnoredColumnsResolver(
            static fn (object $entity): array => $entity instanceof Author && 'Draft' === $entity->getFullname() ? ['posts'] : [],
        );
        $entityManager = $this->getEntityManager();

        $draft = $this->createAuthor('Draft');
        $published = $this->createAuthor('Published');

        foreach ([$draft, $published] as $author) {
            $post = new Post();
            $post->setTitle('Post')->setBody('Body')->setCreatedAt(new \DateTimeImmutable());
            $post->setAuthor($author);
            $entityManager->persist($post);
        }

        $entityManager->flush();

        $entries = $this->createReader()->createQuery(Author::class, ['type' => TransactionType::ASSOCIATE])->execute();
        $this->assertCount(1, $entries, 'Only the author the resolver does not ignore gets an entry.');
        $this->assertSame((string) $published->getId(), (string) $entries[0]->objectId);
    }

    private function createAndInitDoctrineProvider(): void
    {
        // provider options cannot be changed once the schema is set up: pick them from the test name
        $options = match ($this->name()) {
            'testGloballyIgnoredAssociationWritesNoAssociationEntry' => ['ignored_columns' => ['posts']],
            default => [],
        };

        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration($options));
    }

    private function configureEntities(): void
    {
        $this->configure(Author::class, []);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function configure(string $entity, array $options): void
    {
        $entities = [];
        foreach ([Author::class, Post::class, Tag::class] as $class) {
            $entities[$class] = ['enabled' => true];
        }

        $entities[$entity] = ['enabled' => true, ...$options];
        $this->provider->getConfiguration()->setEntities($entities);
    }

    private function createAuthor(string $name): Author
    {
        $author = new Author();
        $author->setFullname($name)->setEmail(mb_strtolower(str_replace(' ', '.', $name)).'@example.com');
        $this->getEntityManager()->persist($author);
        $this->getEntityManager()->flush();

        return $author;
    }

    /**
     * @param class-string $entity
     *
     * @return list<string>
     */
    private function associationTypes(string $entity): array
    {
        $entries = $this->createReader()->createQuery($entity)->execute();

        return array_values(array_filter(
            \array_map(static fn (Entry $entry): string => $entry->type, $entries),
            static fn (string $type): bool => \in_array($type, [TransactionType::ASSOCIATE, TransactionType::DISSOCIATE], true),
        ));
    }

    private function getEntityManager(): EntityManagerInterface
    {
        return $this->provider->getStorageServiceForEntity(Post::class)->getEntityManager();
    }
}
