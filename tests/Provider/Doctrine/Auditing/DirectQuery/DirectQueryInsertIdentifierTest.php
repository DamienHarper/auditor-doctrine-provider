<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Issue37\Locale;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Issue37\User;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Direct INSERT statements of an entity whose identifier is not generated, and of one with a to-one association.
 *
 * @internal
 */
#[Small]
final class DirectQueryInsertIdentifierTest extends TestCase
{
    use SchemaSetupTrait;

    public function testAnIdentifierTheApplicationAssigns(): void
    {
        $connection = $this->connection();
        $sql = "INSERT INTO locale (id, name) VALUES ('fr_FR', 'French')";
        if (!$this->hasInsertReturning()) {
            try {
                $connection->executeStatement($sql);
                $this->fail('The statement is refused.');
            } catch (UnauditableQueryException $exception) {
                $this->assertStringContainsString('only rows whose identifier the database generates', $exception->getMessage());
            }

            return;
        }

        $this->assertSame(1, $connection->executeStatement($sql));

        $entries = $this->entries('locale_audit');
        $this->assertCount(1, $entries);
        $this->assertSame('fr_FR', $entries[0]['object_id']);
        $this->assertSame(['id' => ['new' => 'fr_FR', 'old' => null], 'name' => ['new' => 'French', 'old' => null]], $this->sortedChanges($entries[0]));

        // the identifier of the row is not one the database generated: the last one of the database is left alone
        try {
            $lastInsertId = $connection->lastInsertId();
        } catch (\Throwable) {
            $lastInsertId = null;
        }

        $this->assertNotSame('fr_FR', $lastInsertId);
    }

    public function testTheAssociationsOfTheRows(): void
    {
        $entityManager = $this->provider->getAuditingServiceForEntity(Locale::class)->getEntityManager();
        $entityManager->persist(new Locale()->setId('en_US')->setName('English'));
        $entityManager->flush();
        $this->connection()->executeStatement("INSERT INTO users (username, locale_id) VALUES ('jane', 'en_US')");

        $entries = $this->entries('users_audit');
        $this->assertCount(1, $entries);
        $changes = $entries[0]['diffs']['changes'];
        $this->assertArrayHasKey('locale', $changes, 'The owning side of a to-one association, as in a flush.');
        $this->assertNull($changes['locale']['old']);
        $this->assertSame(Locale::class, $changes['locale']['new']['class']);
        $this->assertSame('en_US', (string) $changes['locale']['new']['id']);
    }

    private function createAndInitDoctrineProvider(): void
    {
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration(['direct_queries' => Configuration::DIRECT_QUERIES_AUDIT]));

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/Issue37',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));

        $auditor->registerProvider($this->provider);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Locale::class => ['enabled' => true],
            User::class => ['enabled' => true],
        ]);
    }

    private function connection(): Connection
    {
        return $this->provider->getAuditingServiceForEntity(Locale::class)->getEntityManager()->getConnection();
    }

    private function hasInsertReturning(): bool
    {
        $platform = $this->connection()->getDatabasePlatform();

        return !$platform instanceof AbstractMySQLPlatform || $platform instanceof MariaDBPlatform;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(string $table): array
    {
        return \array_map(static function (array $row): array {
            $row['diffs'] = json_decode((string) $row['diffs'], true);

            return $row;
        }, $this->connection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id'));
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function sortedChanges(array $entry): array
    {
        $changes = $entry['diffs']['changes'];
        ksort($changes);

        return \array_map(static function (array $change): array {
            ksort($change);

            return $change;
        }, $changes);
    }
}
