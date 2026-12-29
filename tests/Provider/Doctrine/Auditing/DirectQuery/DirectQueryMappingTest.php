<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\DirectQuery;

use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\DirectQuery\Document;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\DirectQuery\DocumentProfile;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * `direct_queries: 'audit'` on mappings that need care: an identifier column with uppercase letters, binary columns,
 * a derived identity.
 *
 * @internal
 */
#[Small]
final class DirectQueryMappingTest extends TestCase
{
    use SchemaSetupTrait;

    public function testAnUpdateIsReadAgainByAnIdentifierWithUppercaseLetters(): void
    {
        $document = $this->document('a');
        $connection = $this->entityManager()->getConnection();

        // unquoted, as the schema tool creates it: folded to lowercase by PostgreSQL
        $connection->executeStatement("UPDATE dq_document SET title = 'b' WHERE documentId = ?", [$document->documentId]);

        $changes = $this->lastChanges();
        $this->assertSame(['new' => 'b', 'old' => 'a'], $changes['title']);
    }

    public function testABinaryColumnLeftUnchangedIsNoChange(): void
    {
        $this->document('a', 'bytes');

        $this->entityManager()->getConnection()->executeStatement("UPDATE dq_document SET title = 'b'");

        $this->assertSame(['title'], array_keys($this->lastChanges()));
    }

    public function testAnIdentifierThatIsAnAssociationIsRefused(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new DocumentProfile($this->document('a')));
        $entityManager->flush();

        $this->expectException(UnauditableQueryException::class);
        $this->expectExceptionMessage('derived identity');

        $entityManager->getConnection()->executeStatement('DELETE FROM dq_document_profile WHERE bio IS NULL');
    }

    private function document(string $title, ?string $data = null): Document
    {
        $document = new Document();
        $document->title = $title;
        $document->data = $data;
        $this->entityManager()->persist($document);
        $this->entityManager()->flush();

        return $document;
    }

    /**
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function lastChanges(): array
    {
        $connection = $this->entityManager()->getConnection();
        $diffs = json_decode((string) $connection->fetchOne('SELECT diffs FROM dq_document_audit ORDER BY id DESC'), true);
        $this->assertIsArray($diffs);
        $this->assertTrue($diffs['direct'] ?? null);

        return $diffs['changes'];
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->provider->getAuditingServiceForEntity(Document::class)->getEntityManager();
    }

    private function createAndInitDoctrineProvider(): void
    {
        $auditor = $this->createAuditor();
        $this->provider = new DoctrineProvider($this->createProviderConfiguration([
            'direct_queries' => Configuration::DIRECT_QUERIES_AUDIT,
        ]));

        $entityManager = $this->createEntityManager([
            __DIR__.'/../../../../../src/Provider/Doctrine/Auditing/Attribute',
            __DIR__.'/../../Fixtures/DirectQuery',
        ]);
        $this->provider->registerStorageService(new StorageService('default', $entityManager));
        $this->provider->registerAuditingService(new AuditingService('default', $entityManager));

        $auditor->registerProvider($this->provider);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Document::class => ['enabled' => true],
            DocumentProfile::class => ['enabled' => true],
        ]);
    }
}
