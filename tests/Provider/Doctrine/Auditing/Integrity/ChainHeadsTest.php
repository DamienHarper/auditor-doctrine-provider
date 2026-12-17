<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Auditing\Integrity;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Doctrine\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Author;
use DH\Auditor\Tests\Provider\Doctrine\Fixtures\Entity\Standard\Blog\Post;
use DH\Auditor\Tests\Provider\Doctrine\Traits\Schema\SchemaSetupTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ChainHeadsTest extends TestCase
{
    use SchemaSetupTrait;

    public function testMissingHeadsStartTheChain(): void
    {
        $this->connection()->transactional(function (Connection $connection): void {
            $heads = $this->heads();
            $heads->lock($connection, ['post_audit', 'author_audit']);
            $this->assertFalse($heads->hasMoved());
        });

        $this->assertSame([
            ['author_audit', EntryHasher::GENESIS],
            ['post_audit', EntryHasher::GENESIS],
        ], $this->storedHeads());
    }

    public function testLinkedEntriesMoveTheHead(): void
    {
        $row = ['schema_version' => 2, 'type' => 'insert', 'object_id' => '1', 'diffs' => '{}', 'created_at' => '2026-12-17 10:00:00'];

        $this->connection()->transactional(function (Connection $connection) use ($row): void {
            $heads = $this->heads();
            [$first, $previous] = $heads->link($connection, 'author_audit', $row);
            $this->assertSame(EntryHasher::GENESIS, $previous);
            $this->assertSame(EntryHasher::hash($row, EntryHasher::GENESIS), $first);

            [$second, $previous] = $heads->link($connection, 'author_audit', $row);
            $this->assertSame($first, $previous);
            $this->assertTrue($heads->hasMoved());

            $heads->save();
            $this->assertFalse($heads->hasMoved());
            $this->assertSame([['author_audit', $second]], $this->storedHeads());
        });

        // a new transaction goes on from the saved head
        $this->connection()->transactional(function (Connection $connection) use ($row): void {
            [, $previous] = $this->heads()->link($connection, 'author_audit', $row);
            $this->assertSame($this->storedHeads()[0][1], $previous);
        });
    }

    public function testHeadsAreLockedInATransactionOnly(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('in a database transaction');

        $this->heads()->lock($this->connection(), ['author_audit']);
    }

    public function testAHeadWithoutHashIsRefused(): void
    {
        $this->connection()->insert($this->chainTable(), ['audit_table' => 'author_audit', 'hash' => 'forged', 'updated_at' => '2026-12-17 10:00:00']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('holds no hash');

        $this->connection()->transactional(fn (Connection $connection) => $this->heads()->lock($connection, ['author_audit']));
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

    private function heads(): ChainHeads
    {
        return new ChainHeads($this->chainTable());
    }

    /**
     * @return list<array{string, string}>
     */
    private function storedHeads(): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row[0], mb_trim((string) $row[1])],
            $this->connection()->fetchAllNumeric(\sprintf('SELECT audit_table, hash FROM %s ORDER BY audit_table', $this->chainTable())),
        );
    }

    private function chainTable(): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration->getChainTableName();
    }

    private function connection(): Connection
    {
        return $this->provider->getAuditingServiceForEntity(Author::class)->getEntityManager()->getConnection();
    }
}
