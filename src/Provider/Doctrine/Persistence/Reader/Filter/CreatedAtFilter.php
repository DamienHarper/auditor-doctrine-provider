<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\Filter\CreatedAtFilterTest;

/**
 * Keeps the entries created in [since, until): since inclusive, until exclusive, to the microsecond, the bounds being
 * converted to the timezone the audit dates are written in.
 *
 * @internal used by Reader::find()
 *
 * @see CreatedAtFilterTest
 */
final readonly class CreatedAtFilter implements QueryAwareFilterInterface
{
    public function __construct(
        private ?\DateTimeImmutable $since = null,
        private ?\DateTimeImmutable $until = null,
    ) {
        if ($since instanceof \DateTimeImmutable && $until instanceof \DateTimeImmutable && $since >= $until) {
            throw new InvalidArgumentException('The "since" date must be before the "until" date.');
        }
    }

    public function getName(): string
    {
        return Query::CREATED_AT;
    }

    public function getSQL(): array
    {
        throw new InvalidArgumentException('CreatedAtFilter needs the query it is added to (its timezone). Use getSQLForQuery() instead.');
    }

    /**
     * @return array{sql: string, params: array<string, string>}
     */
    public function getSQLForQuery(Query $query): array
    {
        return $this->build($query->getTimezone());
    }

    /**
     * @return array{sql: string, params: array<string, string>}
     */
    private function build(\DateTimeZone $timezone): array
    {
        $sqls = [];
        $params = [];
        if ($this->since instanceof \DateTimeImmutable) {
            $sqls[] = 'at.created_at >= :created_at_since';
            $params['created_at_since'] = $this->format($this->since, $timezone);
        }

        if ($this->until instanceof \DateTimeImmutable) {
            $sqls[] = 'at.created_at < :created_at_until';
            $params['created_at_until'] = $this->format($this->until, $timezone);
        }

        return ['sql' => [] === $sqls ? '1 = 1' : implode(' AND ', $sqls), 'params' => $params];
    }

    /**
     * A bound in $timezone, to the microsecond; a whole second is written without fraction, so that it also compares
     * right with the audit dates stored to the second (legacy rows).
     */
    private function format(\DateTimeImmutable $date, \DateTimeZone $timezone): string
    {
        $date = $date->setTimezone($timezone);

        return $date->format('000000' === $date->format('u') ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u');
    }
}
