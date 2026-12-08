<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\TransactionIdFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The schemas of the audit tables (migrated, being migrated, legacy) are covered by
 * ReaderFindTest::testTablesNotMigratedToSchemaV2().
 *
 * @internal
 */
#[Small]
final class TransactionIdFilterTest extends TestCase
{
    public function testName(): void
    {
        $this->assertSame(Query::TRANSACTION_ID, new TransactionIdFilter('01JTRANSACTION')->getName());
    }

    public function testNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransactionIdFilter('01JTRANSACTION')->getSQL();
    }
}
