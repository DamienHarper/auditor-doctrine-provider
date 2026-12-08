<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter\TransactionIdFilterTest;

/**
 * Keeps the entries of one transaction, whatever the schema of the audit table: transaction_id, or the legacy
 * transaction_hash of a table not migrated to schema v2 or of the rows not converted yet of a table being migrated.
 *
 * @internal used by Reader::find()
 *
 * @see TransactionIdFilterTest
 */
final readonly class TransactionIdFilter implements QueryAwareFilterInterface
{
    public function __construct(private string $transactionId) {}

    public function getName(): string
    {
        return Query::TRANSACTION_ID;
    }

    public function getSQL(): array
    {
        throw new InvalidArgumentException('TransactionIdFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    /**
     * @return array{sql: string, params: array<string, string>}
     */
    public function getSQLForQuery(Query $query): array
    {
        return [
            'sql' => $query->getTransactionExpression().' = :transaction_id_criteria',
            'params' => ['transaction_id_criteria' => $this->transactionId],
        ];
    }
}
