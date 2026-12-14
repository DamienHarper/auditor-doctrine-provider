<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Benchmarks;

use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Tag;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks the auditor flush pipeline (TransactionProcessor + persist()).
 *
 * Run:
 *   vendor/bin/phpbench run benchmarks --report=default
 *
 * Store a baseline:
 *   vendor/bin/phpbench run benchmarks --report=default --tag=before
 *
 * Compare against it:
 *   vendor/bin/phpbench run benchmarks --report=default --ref=before
 *
 * Adjust entity count:
 *   BENCH_N=200 vendor/bin/phpbench run benchmarks --report=default
 *
 * Each iteration starts with a warm-up flush (not measured) that loads the classes of the pipeline: without it, the
 * class loading of a fresh process (about 10 ms) weighs on every iteration. The *WithoutAuditor subjects run the same
 * flushes on an entity manager without auditor: the difference with their audited subject is the cost of auditing.
 */
#[Bench\Iterations(5)]
#[Bench\Revs(1)]
class AuditBench
{
    use BenchSetupTrait;

    private int $n;

    /** @var Author[] */
    private array $authors = [];

    /** @var Post[] */
    private array $posts = [];

    /** @var Tag[] */
    private array $tags = [];

    // -------------------------------------------------------------------------
    //  benchInsert — N Author inserts audited in a single flush
    // -------------------------------------------------------------------------

    public function setUpInsert(): void
    {
        $this->setUpBase();
    }

    public function setUpInsertWithoutAuditor(): void
    {
        $this->setUpBase(false);
    }

    #[Bench\BeforeMethods(['setUpInsert'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsert(): void
    {
        $this->flushInsert();
    }

    #[Bench\BeforeMethods(['setUpInsertWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsertWithoutAuditor(): void
    {
        $this->flushInsert();
    }

    // -------------------------------------------------------------------------
    //  benchInsertOnePerFlush — N Author inserts, one flush (one database transaction) each: the cost per flush,
    //  where a statement prepared again for every flush shows
    // -------------------------------------------------------------------------

    #[Bench\BeforeMethods(['setUpInsert'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsertOnePerFlush(): void
    {
        $this->flushInsertOnePerFlush();
    }

    #[Bench\BeforeMethods(['setUpInsertWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsertOnePerFlushWithoutAuditor(): void
    {
        $this->flushInsertOnePerFlush();
    }

    // -------------------------------------------------------------------------
    //  benchUpdate — N Post updates (3 fields: title, body, created_at) in a single flush
    // -------------------------------------------------------------------------

    public function setUpUpdate(): void
    {
        $this->prepareUpdate(true);
    }

    public function setUpUpdateWithoutAuditor(): void
    {
        $this->prepareUpdate(false);
    }

    private function prepareUpdate(bool $audited): void
    {
        $this->setUpBase($audited);
        $this->seedPosts();
        $this->em->flush();
    }

    #[Bench\BeforeMethods(['setUpUpdate'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchUpdate(): void
    {
        $this->flushUpdate();
    }

    #[Bench\BeforeMethods(['setUpUpdateWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchUpdateWithoutAuditor(): void
    {
        $this->flushUpdate();
    }

    // -------------------------------------------------------------------------
    //  benchRemove — N Author removals audited in a single flush
    // -------------------------------------------------------------------------

    public function setUpRemove(): void
    {
        $this->prepareRemove(true);
    }

    public function setUpRemoveWithoutAuditor(): void
    {
        $this->prepareRemove(false);
    }

    private function prepareRemove(bool $audited): void
    {
        $this->setUpBase($audited);
        $this->seedAuthors();   // Authors, not Posts — keep remove independent of update
        $this->em->flush();
    }

    #[Bench\BeforeMethods(['setUpRemove'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchRemove(): void
    {
        $this->flushRemove();
    }

    #[Bench\BeforeMethods(['setUpRemoveWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchRemoveWithoutAuditor(): void
    {
        $this->flushRemove();
    }

    // -------------------------------------------------------------------------
    //  benchAssociate — N Post→Tag ManyToMany associations audited in a single flush
    // -------------------------------------------------------------------------

    public function setUpAssociate(): void
    {
        $this->prepareAssociate(true);
    }

    public function setUpAssociateWithoutAuditor(): void
    {
        $this->prepareAssociate(false);
    }

    private function prepareAssociate(bool $audited): void
    {
        $this->setUpBase($audited);
        $this->seedPostsAndTags();
        $this->em->flush();
    }

    #[Bench\BeforeMethods(['setUpAssociate'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchAssociate(): void
    {
        $this->flushAssociate();
    }

    #[Bench\BeforeMethods(['setUpAssociateWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchAssociateWithoutAuditor(): void
    {
        $this->flushAssociate();
    }

    // -------------------------------------------------------------------------
    //  benchDissociate — N Post→Tag ManyToMany dissociations audited in a single flush
    // -------------------------------------------------------------------------

    public function setUpDissociate(): void
    {
        $this->setUpBase();
        $this->seedPostsAndTags();
        $this->em->flush();

        // Associate first (not measured), then the bench method dissociates
        $tagCount = \count($this->tags);
        foreach ($this->posts as $i => $post) {
            $post->addTag($this->tags[$i % $tagCount]);
        }
        $this->em->flush();
    }

    #[Bench\BeforeMethods(['setUpDissociate'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchDissociate(): void
    {
        $tagCount = \count($this->tags);
        foreach ($this->posts as $i => $post) {
            $post->removeTag($this->tags[$i % $tagCount]);
        }
        $this->em->flush();
    }

    // -------------------------------------------------------------------------
    //  benchMixed — realistic flush: insert + update + remove combined
    // -------------------------------------------------------------------------

    public function setUpMixed(): void
    {
        $this->setUpBase();

        // Pre-seed N/2 authors to update/remove in the benchmark
        $half = max(1, intdiv($this->n, 2));
        for ($i = 0; $i < $half; ++$i) {
            $author = new Author();
            $author->setFullname("Existing {$i}")->setEmail("existing{$i}@bench.test");
            $this->em->persist($author);
            $this->authors[] = $author;
        }
        $this->em->flush();
    }

    #[Bench\BeforeMethods(['setUpMixed'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchMixed(): void
    {
        $half    = max(1, intdiv($this->n, 2));
        $quarter = max(1, intdiv($this->n, 4));

        // Insert N/2 new authors
        for ($i = 0; $i < $half; ++$i) {
            $author = new Author();
            $author->setFullname("New {$i}")->setEmail("new{$i}@bench.test");
            $this->em->persist($author);
        }

        // Update the first N/4 existing authors (2 fields)
        foreach (\array_slice($this->authors, 0, $quarter) as $i => $author) {
            $author->setFullname("Updated {$i}")->setEmail("updated{$i}@bench.test");
        }

        // Remove the next N/4 existing authors
        foreach (\array_slice($this->authors, $quarter, $quarter) as $author) {
            $this->em->remove($author);
        }

        $this->em->flush();
    }

    // -------------------------------------------------------------------------
    //  Measured flushes, shared by the audited subjects and the subjects without auditor
    // -------------------------------------------------------------------------

    private function flushInsert(): void
    {
        for ($i = 0; $i < $this->n; ++$i) {
            $author = new Author();
            $author->setFullname("Author {$i}")->setEmail("author{$i}@bench.test");
            $this->em->persist($author);
        }
        $this->em->flush();
    }

    private function flushInsertOnePerFlush(): void
    {
        for ($i = 0; $i < $this->n; ++$i) {
            $author = new Author();
            $author->setFullname("Author {$i}")->setEmail("author{$i}@bench.test");
            $this->em->persist($author);
            $this->em->flush();
        }
    }

    private function flushUpdate(): void
    {
        $now = new \DateTimeImmutable();
        foreach ($this->posts as $i => $post) {
            $post->setTitle("Updated Post {$i}")
                 ->setBody("Updated body content for post number {$i}")
                 ->setCreatedAt($now);
        }
        $this->em->flush();
    }

    private function flushRemove(): void
    {
        foreach ($this->authors as $author) {
            $this->em->remove($author);
        }
        $this->em->flush();
    }

    private function flushAssociate(): void
    {
        $tagCount = \count($this->tags);
        foreach ($this->posts as $i => $post) {
            $post->addTag($this->tags[$i % $tagCount]);
        }
        $this->em->flush();
    }

    // -------------------------------------------------------------------------
    //  Shared setup / teardown helpers
    // -------------------------------------------------------------------------

    /**
     * @param bool $audited false builds the entity manager without auditor
     */
    private function setUpBase(bool $audited = true): void
    {
        $this->n       = max(1, (int) (getenv('BENCH_N') ?: 50));
        $this->authors = [];
        $this->posts   = [];
        $this->tags    = [];

        $this->buildProvider($audited);
        $this->buildSchema($audited);
        $this->warmUp();

        // BENCH_SEED_ROWS=100000 writes into audit tables that already hold that many rows (index maintenance)
        $this->seedAuditRows(Author::class, max(0, (int) (getenv('BENCH_SEED_ROWS') ?: 0)));
        $this->seedAuditRows(Post::class, max(0, (int) (getenv('BENCH_SEED_ROWS') ?: 0)));
    }

    /**
     * Inserts, updates, associates, dissociates and removes a few entities, then forgets them: the classes of the
     * pipeline are loaded before the measured flush.
     */
    private function warmUp(): void
    {
        $author = new Author();
        $author->setFullname('Warm-up')->setEmail('warm-up@bench.test');
        $tag = new Tag();
        $tag->setTitle('Warm-up');
        $post = new Post();
        $post->setTitle('Warm-up')->setBody('Warm-up')->setCreatedAt(new \DateTimeImmutable('2020-01-01'));
        $this->em->persist($author);
        $this->em->persist($tag);
        $this->em->persist($post);
        $this->em->flush();

        $post->setTitle('Warmed up')->addTag($tag);
        $this->em->flush();

        $post->removeTag($tag);
        $this->em->remove($author);
        $this->em->flush();

        $this->em->remove($post);
        $this->em->remove($tag);
        $this->em->flush();
        $this->em->clear();
    }

    public function tearDownBase(): void
    {
        // In-memory SQLite: releasing the EM/connection drops the DB automatically.
        // A real server is emptied by the next buildSchema(); close the connection to avoid piling them up.
        $this->em->getConnection()->close();
        $this->authors = [];
        $this->posts   = [];
        $this->tags    = [];
        // PHPBench holds no references; GC will collect the EM/connection
    }

    // -------------------------------------------------------------------------
    //  Data seeders (called from setUp methods, not measured)
    // -------------------------------------------------------------------------

    private function seedAuthors(): void
    {
        for ($i = 0; $i < $this->n; ++$i) {
            $author = new Author();
            $author->setFullname("Author {$i}")->setEmail("author{$i}@bench.test");
            $this->em->persist($author);
            $this->authors[] = $author;
        }
    }

    private function seedPosts(): void
    {
        for ($i = 0; $i < $this->n; ++$i) {
            $post = new Post();
            $post->setTitle("Post {$i}")->setBody("Initial body for post {$i}")->setCreatedAt(new \DateTimeImmutable('2020-01-01'));
            $this->em->persist($post);
            $this->posts[] = $post;
        }
    }

    private function seedPostsAndTags(): void
    {
        $tagCount = max(1, intdiv($this->n, 5));
        for ($i = 0; $i < $tagCount; ++$i) {
            $tag = new Tag();
            $tag->setTitle("Tag {$i}");
            $this->em->persist($tag);
            $this->tags[] = $tag;
        }

        for ($i = 0; $i < $this->n; ++$i) {
            $post = new Post();
            $post->setTitle("Post {$i}")->setBody('Benchmark body')->setCreatedAt(new \DateTimeImmutable());
            $this->em->persist($post);
            $this->posts[] = $post;
        }
    }

}
