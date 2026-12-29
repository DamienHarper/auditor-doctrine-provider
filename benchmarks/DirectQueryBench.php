<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Benchmarks;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks the `direct_queries` option: UPDATE, DELETE and INSERT statements run outside of a flush on BENCH_N posts
 * (default 500), and the flushes of BENCH_N changed and new posts, with each mode of the option. The posts are created before each
 * iteration with auditing disabled, outside the measured time.
 *
 *   BENCH_N=500 vendor/bin/phpbench run benchmarks/DirectQueryBench.php --report=aggregate
 *   BENCH_DATABASE_URL="pdo-mysql://…" BENCH_N=500 vendor/bin/phpbench run benchmarks/DirectQueryBench.php --report=aggregate
 *
 * Not part of the comparison of bench.yml: the base branch of the pull request that added it has no such option.
 */
#[Bench\Iterations(5)]
#[Bench\Revs(1)]
#[Bench\BeforeMethods(['setUpPosts'])]
#[Bench\AfterMethods(['tearDownPosts'])]
#[Bench\ParamProviders(['provideModes'])]
class DirectQueryBench
{
    use BenchSetupTrait;

    private int $n;

    /** @var list<Post> */
    private array $posts = [];

    /**
     * @return iterable<string, array{mode: string}>
     */
    public function provideModes(): iterable
    {
        yield 'ignore' => ['mode' => 'ignore'];

        yield 'warn' => ['mode' => 'warn'];

        yield 'audit' => ['mode' => 'audit'];
    }

    /**
     * @param array{mode: string} $params
     */
    public function setUpPosts(array $params): void
    {
        $this->n = max(10, (int) (getenv('BENCH_N') ?: 500));
        $this->buildProvider(true, ['direct_queries' => $params['mode'], 'direct_queries_max_rows' => $this->n]);
        $this->buildSchema();

        $configuration = $this->provider->getAuditor()->getConfiguration();
        $configuration->disable();
        $this->posts = [];
        for ($i = 0; $i < $this->n; ++$i) {
            $post = new Post();
            $post->setTitle("Post {$i}")->setBody("Body of post {$i}")->setCreatedAt(new \DateTimeImmutable('2020-01-01'));
            $this->em->persist($post);
            $this->posts[] = $post;
        }

        $this->em->flush();
        $configuration->enable();

        // warm-up, not measured: loads the classes of the pipeline
        $this->em->getConnection()->executeStatement("UPDATE post SET body = 'warm-up' WHERE id = 0");
    }

    public function tearDownPosts(): void
    {
        $this->em->getConnection()->close();
    }

    /**
     * One DQL UPDATE changing the N posts.
     */
    public function benchDqlUpdate(): void
    {
        $this->em->createQuery('UPDATE '.Post::class.' p SET p.body = :body')->setParameter('body', 'Changed by DQL')->execute();
    }

    /**
     * One DQL DELETE removing the N posts.
     */
    public function benchDqlDelete(): void
    {
        $this->em->createQuery('DELETE FROM '.Post::class.' p')->execute();
    }

    /**
     * N single-row UPDATE statements run on the connection, in one transaction: the cost per statement.
     */
    public function benchSingleRowUpdates(): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        foreach ($this->posts as $post) {
            $connection->executeStatement('UPDATE post SET body = ? WHERE id = ?', ['Changed', $post->getId()]);
        }

        $connection->commit();
    }

    /**
     * N single-row INSERT statements run on the connection, in one transaction.
     */
    public function benchSingleRowInserts(): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        for ($i = 0; $i < $this->n; ++$i) {
            $connection->executeStatement('INSERT INTO post (title, body, created_at) VALUES (?, ?, ?)', ["Inserted {$i}", 'Body', '2020-01-01 00:00:00']);
        }

        $connection->commit();
    }

    /**
     * One INSERT … SELECT copying the N posts (refused on MySQL with innodb_autoinc_lock_mode 2, before it runs).
     */
    public function benchInsertSelect(): void
    {
        try {
            $this->em->getConnection()->executeStatement('INSERT INTO post (title, body, created_at) SELECT title, body, created_at FROM post');
        } catch (UnauditableQueryException) {
            // MySQL, innodb_autoinc_lock_mode 2: refused before anything is written
        }
    }

    /**
     * A flush of N new posts: the cost of watching the INSERTs of a flush.
     */
    public function benchFlushInsert(): void
    {
        for ($i = 0; $i < $this->n; ++$i) {
            $post = new Post();
            $post->setTitle("New {$i}")->setBody('Body')->setCreatedAt(new \DateTimeImmutable('2020-01-01'));
            $this->em->persist($post);
        }

        $this->em->flush();
    }

    /**
     * A flush of the N posts changed: the cost of watching the statements of a flush, which are not audited twice.
     */
    public function benchFlushUpdate(): void
    {
        foreach ($this->posts as $post) {
            $post->setBody('Changed by a flush');
        }

        $this->em->flush();
    }
}
