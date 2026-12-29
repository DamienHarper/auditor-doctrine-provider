<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Auditing\DirectQuery;

use Doctrine\DBAL\Driver\Result;

/**
 * What the application gets for a direct INSERT that the auditor ran with a RETURNING clause of its own: the number of
 * rows inserted, and no row (the statement of the application returns none).
 *
 * @internal
 */
final readonly class InsertedRows implements Result
{
    public function __construct(private int $count) {}

    #[\Override]
    public function fetchNumeric(): false
    {
        return false;
    }

    #[\Override]
    public function fetchAssociative(): false
    {
        return false;
    }

    #[\Override]
    public function fetchOne(): false
    {
        return false;
    }

    #[\Override]
    public function fetchAllNumeric(): array
    {
        return [];
    }

    #[\Override]
    public function fetchAllAssociative(): array
    {
        return [];
    }

    #[\Override]
    public function fetchFirstColumn(): array
    {
        return [];
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->count;
    }

    #[\Override]
    public function columnCount(): int
    {
        return 0;
    }

    #[\Override]
    public function free(): void {}
}
