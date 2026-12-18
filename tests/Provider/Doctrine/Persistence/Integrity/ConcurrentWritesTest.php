<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Integrity;

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Processes writing to the same chained audit tables at once: the head locks keep one chain per table, without
 * deadlock. Needs a database server or an SQLite file (DATABASE_URL).
 *
 * @internal
 */
#[Small]
final class ConcurrentWritesTest extends TestCase
{
    use SchemaSetupTrait;

    private const int PROCESSES = 4;

    private const int ITERATIONS = 25;

    #[DataProvider('provideConcurrentWritersKeepTheChainsWholeCases')]
    public function testConcurrentWritersKeepTheChainsWhole(string $batchSize): void
    {
        $connection = $this->provider->getStorageServiceForEntity(Author::class)->getEntityManager()->getConnection();
        if (false === getenv('DATABASE_URL') || ($connection->getDatabasePlatform() instanceof SQLitePlatform && (true === ($connection->getParams()['memory'] ?? false) || ':memory:' === ($connection->getParams()['path'] ?? ':memory:')))) {
            $this->markTestSkipped('Concurrent writers need a database server or an SQLite file (DATABASE_URL).');
        }

        $php = new PhpExecutableFinder()->find();
        $this->assertIsString($php);

        $processes = [];
        for ($i = 1; $i <= self::PROCESSES; ++$i) {
            $processes[$i] = new Process([$php, __DIR__.'/../../Fixtures/Integrity/concurrent-writer.php', (string) self::ITERATIONS, $batchSize, (string) $i], env: ['DATABASE_URL' => getenv('DATABASE_URL')], timeout: 120);
            $processes[$i]->start();
        }

        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
        }

        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $manager = new IntegrityManager($this->provider);
        foreach ([Author::class, Post::class] as $entity) {
            $auditTable = new SchemaManager($this->provider)->resolveAuditTableName($entity, $configuration);
            $this->assertIsString($auditTable);
            $report = $manager->verify($auditTable);
            $this->assertTrue($report->isValid(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
            $this->assertSame(self::PROCESSES * self::ITERATIONS, $report->entries);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideConcurrentWritersKeepTheChainsWholeCases(): iterable
    {
        yield 'one INSERT per entry' => ['0'];

        yield 'multi-row INSERT' => ['auto'];
    }

    private function createAndInitDoctrineProvider(): void
    {
        $this->provider = $this->createDoctrineProvider($this->createProviderConfiguration(['integrity' => true]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
        ]);
    }
}
