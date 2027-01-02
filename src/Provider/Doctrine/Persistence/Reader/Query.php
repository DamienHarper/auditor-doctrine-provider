<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Doctrine\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Doctrine\Persistence\Helper\SchemaHelper;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\FilterInterface;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\PlatformAwareFilterInterface;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\QueryAwareFilterInterface;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Tests\Provider\Doctrine\Persistence\Reader\QueryTest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;

/**
 * @see QueryTest
 */
final class Query implements QueryInterface
{
    public const string TYPE = 'type';

    public const string CREATED_AT = 'created_at';

    public const string TRANSACTION_ID = 'transaction_id';

    #[\Deprecated(message: 'Use TRANSACTION_ID instead')]
    public const string TRANSACTION_HASH = 'transaction_id';

    /**
     * Legacy v1 column name — used to filter by transaction_hash on un-migrated tables.
     */
    public const string LEGACY_TRANSACTION_HASH = 'transaction_hash';

    public const string OBJECT_ID = 'object_id';

    public const string USER_ID = 'blame_id';

    public const string ID = 'id';

    public const string DISCRIMINATOR = 'discriminator';

    public const string JSON = 'json';

    /**
     * Name of the filters on the content of the diffs column (see ChangedFieldFilter).
     */
    public const string DIFFS = 'diffs';

    /**
     * Name of the filters on the audit root index (see RootFilter).
     */
    public const string ROOT = 'root';

    /**
     * Name of the filters on the content of the blame column (see BlameOriginFilter).
     */
    public const string BLAME = 'blame';

    /**
     * Name of the keyset pagination filters of the history of a root.
     */
    public const string CURSOR = 'cursor';

    /**
     * On one audit table that is not being migrated, pages of transactions ending within the first
     * WALK_MAX_TRANSACTIONS are read by walking the created_at index (walkTransactions()), the deeper ones by grouping
     * the table. Measured with 3,000,000 entries in 750,000 transactions, by pages of 50: page 1 in 2 to 6 ms instead
     * of 1.3 to 25 s, page 100 in 40 to 100 ms; the walk grows with the depth of the page, the grouped read does not.
     * A very selective filter that the created_at order does not serve (one user, anonymous entries) can make a deep
     * page slower than the grouped read, which reads the matching entries on their own index.
     */
    private const int WALK_MAX_TRANSACTIONS = 10_000;

    /**
     * Entries the filters keep that a walk reads at most before it gives up for a grouped read (pages of very large
     * transactions). The rows the database skips to find them are not counted.
     */
    private const int WALK_MAX_ROWS = 50_000;

    private const int WALK_FIRST_BATCH = 500;

    private const int WALK_MAX_BATCH = 20_000;

    /**
     * Rows iterate() reads per statement when it pages by keyset. MySQL and PostgreSQL send a whole result set to
     * PHP before the first row is read: an export of 1,000,000 entries in one statement took 730 MB (MySQL) to 1 GB
     * (PostgreSQL) of memory, about 5 MB by batches of 1,000, in the same time.
     */
    private const int ITERATE_BATCH = 1_000;

    private array $filters = [];

    /**
     * Groups of filters added through constrain(), each ANDed with the filters of the query.
     *
     * @var list<array<string, FilterInterface[]>>
     */
    private array $constraints = [];

    private array $orderBy = [];

    /**
     * The root filter of the history this query reads (Reader::createRootQuery()): the path an entry was indexed
     * under is read from it, whatever the other root filters (a read scope may add some).
     */
    private ?RootFilter $historyRoot = null;

    /**
     * Whether a null transaction id sorts as an empty string, like the cursors of RootQuery (by default, PostgreSQL
     * sorts nulls first in descending order and MySQL last).
     */
    private bool $nullTransactionIdAsEmpty = false;

    private int $offset = 0;

    private int $limit = 0;

    private readonly \DateTimeZone $timezone;

    private ?string $rootIndexTable = null;

    /**
     * Columns of the audit table, read from the schema once.
     *
     * @var null|list<string>
     */
    private ?array $columns = null;

    public function __construct(private readonly string $table, private readonly Connection $connection, string $timezone)
    {
        $this->timezone = new \DateTimeZone($timezone);

        foreach ($this->getSupportedFilters() as $filterType) {
            $this->filters[$filterType] = [];
        }
    }

    /**
     * @return array<Entry>
     */
    public function execute(): array
    {
        $statement = $this->buildPageQueryBuilder()->executeQuery();

        $result = [];
        foreach ($statement->fetchAllAssociative() as $row) {
            \assert(\is_string($row['created_at']));
            $row['created_at'] = new \DateTimeImmutable($row['created_at'], $this->timezone);
            $result[] = Entry::fromArray($row);
        }

        return $result;
    }

    /**
     * Yields raw DB rows as associative arrays, one at a time, without loading the full
     * result set into memory. Suitable for streaming large exports via NDJSON, CSV, or JSON.
     *
     * The 'created_at' field is a raw string — callers must convert it before calling Entry::fromArray().
     *
     * When the order ends with the id (the default order of the reader does), the rows are read by batches of
     * ITERATE_BATCH, each one starting after the last row of the previous batch, so that memory does not grow with
     * the number of rows (on SQLite, MySQL, MariaDB and PostgreSQL). Each batch is a statement of its own: outside a
     * transaction, rows written while the iteration runs are read when they sort after the last row read. Any other
     * order is read in one statement.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(): \Generator
    {
        $keyset = $this->keysetColumns();
        if (null === $keyset) {
            yield from $this->buildQueryBuilder(true)->executeQuery()->iterateAssociative();

            return;
        }

        $remaining = 0 < $this->limit ? $this->limit : PHP_INT_MAX;
        $last = null;
        $key = 0;
        while (0 < $remaining) {
            $batch = min(self::ITERATE_BATCH, $remaining);
            $queryBuilder = $this->buildQueryBuilder(true)
                ->setMaxResults($batch)
                ->setFirstResult(null === $last ? $this->offset : 0)
            ;
            if (null !== $last) {
                $this->afterRow($queryBuilder, $keyset, $last);
            }

            $rows = $queryBuilder->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                yield $key++ => $row;
            }

            if (\count($rows) < $batch) {
                return;
            }

            $remaining -= $batch;
            $last = $rows[$batch - 1];
        }
    }

    public function count(): int
    {
        $result = $this->buildQueryBuilder()
            ->select('COUNT(id)')
            ->resetOrderBy()
            ->setMaxResults(null)
            ->setFirstResult(0)
            ->executeQuery()
            ->fetchOne()
        ;

        return is_numeric($result) ? (int) $result : 0;
    }

    /**
     * Returns a page of the transactions (actions) the query reads, most recent first: the filters of the query apply,
     * its order and limit do not.
     *
     * @return list<TransactionSummary>
     */
    public function transactions(int $limit, int $offset = 0): array
    {
        return self::transactionsOf([$this], $limit, $offset);
    }

    /**
     * Returns the transactions that come after $after in the order of transactions(), most recent first: the next
     * page of a list read by cursor ("older actions"), without offset. The walk starts at $after, so that a page is as
     * fast at any depth as the first one (an offset beyond WALK_MAX_TRANSACTIONS groups the whole table: 6.2 s on
     * MySQL 8.4 with 1,000,000 entries).
     *
     * The cursor stands where $after was listed: at its date (createdAt), then its transaction id (or its entry id, for
     * an entry without transaction id). A transaction written or pruned since $after was read does not move it.
     *
     * @return list<TransactionSummary>
     */
    public function transactionsAfter(TransactionSummary $after, int $limit): array
    {
        if (1 > $limit) {
            throw new InvalidArgumentException('The page size must be at least 1.');
        }

        if (null === $after->transactionId && null !== $after->table && $after->table !== $this->table) {
            throw new InvalidArgumentException(\sprintf('The cursor is an entry of "%s", not of "%s".', $after->table, $this->table));
        }

        $cursor = [$this->rawDateOf($after), $after->transactionId ?? '', null === $after->transactionId ? ($after->entryId ?? 0) : 0];
        if (!$this->isBeingMigrated()) {
            $walked = $this->walkTransactionsAfter($cursor, $limit);
            if (null !== $walked) {
                return $walked;
            }
        }

        $column = $this->transactionColumn();
        $rows = $this->buildTransactionQueryBuilder()
            ->select($this->transactionSelect().', MAX(at.created_at) AS last_at, COUNT(*) AS entries')
            // entry_table grouped too: MySQL does not see that it depends on a grouped COALESCE() (table being migrated)
            ->groupBy($column, $this->entryIdExpression(), $this->entryTableExpression())
            // aggregates of the grouped expressions: neither MySQL nor PostgreSQL match the expressions themselves here
            ->having(\sprintf(
                "MAX(at.created_at) < :after_at OR (MAX(at.created_at) = :after_at AND (COALESCE(MAX(%1\$s), '') < :after_tx OR (COALESCE(MAX(%1\$s), '') = :after_tx AND COALESCE(MAX(%2\$s), 0) < :after_id)))",
                $column,
                $this->entryIdExpression(),
            ))
            ->setParameter('after_at', $cursor[0])
            ->setParameter('after_tx', $cursor[1])
            ->setParameter('after_id', $cursor[2], ParameterType::INTEGER)
            ->orderBy('MAX(at.created_at)', 'DESC')
            ->addOrderBy(\sprintf("COALESCE(MAX(%s), '')", $column), 'DESC')
            ->addOrderBy('entry_id', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        return \array_map(function (array $row): TransactionSummary {
            $lastAt = $row['last_at'];
            \assert(\is_string($lastAt));

            return new TransactionSummary(
                \is_scalar($row['tx'] ?? null) ? (string) $row['tx'] : null,
                is_numeric($row['entry_id'] ?? null) ? (int) $row['entry_id'] : null,
                \is_string($row['entry_table'] ?? null) ? $row['entry_table'] : null,
                new \DateTimeImmutable($lastAt, $this->timezone),
                is_numeric($row['entries']) ? (int) $row['entries'] : 0,
            );
        }, $rows);
    }

    /**
     * Number of transactions (actions) the query reads.
     */
    public function countTransactions(): int
    {
        return self::countTransactionsOf([$this]);
    }

    /**
     * Number of transactions (actions) the query reads, by day of their entries ("Y-m-d" as stored, days in ascending
     * order, the days without any left out): a transaction whose entries span midnight counts on each of its days.
     *
     * @return array<string, int>
     */
    public function countTransactionsByDay(): array
    {
        $column = $this->transactionColumn();
        $day = \sprintf('DATE(at.%s)', self::CREATED_AT);
        $rows = $this->buildTransactionQueryBuilder()
            ->select(\sprintf('%2$s AS day, COUNT(DISTINCT %1$s) + SUM(CASE WHEN %1$s IS NULL THEN 1 ELSE 0 END) AS actions', $column, $day))
            ->groupBy($day)
            ->orderBy($day, 'ASC')
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $counts = [];
        foreach ($rows as $row) {
            if (\is_scalar($row['day']) && is_numeric($row['actions'])) {
                $counts[(string) $row['day']] = (int) $row['actions'];
            }
        }

        return $counts;
    }

    /**
     * Returns a page of the transactions read by several queries, each on its own audit table, most recent first: a
     * transaction that wrote in several tables is one transaction, dated by its most recent entry.
     *
     * Transactions are ordered by the date of their most recent entry, then by transaction id (both descending); the
     * entries without transaction id come after the others of the same instant. The queries of one connection are
     * read in one statement; with several connections, each one is read for $offset + $limit transactions.
     *
     * @param list<Query> $queries
     *
     * @return list<TransactionSummary>
     */
    public static function transactionsOf(array $queries, int $limit, int $offset = 0): array
    {
        if (1 > $limit) {
            throw new InvalidArgumentException('The page size must be at least 1.');
        }

        if (0 > $offset) {
            throw new InvalidArgumentException('Offset cannot be negative.');
        }

        $groups = self::byConnection($queries);
        if ([] === $groups) {
            return [];
        }

        if (1 === \count($groups)) {
            return self::readTransactions($groups[0], $limit, $offset);
        }

        /** @var array<string, TransactionSummary> $summaries */
        $summaries = [];
        foreach ($groups as $group) {
            foreach (self::readTransactions($group, $offset + $limit, 0) as $summary) {
                $known = $summaries[$summary->key()] ?? null;
                $summaries[$summary->key()] = null === $known ? $summary : new TransactionSummary(
                    $summary->transactionId,
                    $summary->entryId,
                    $summary->table,
                    max($known->createdAt, $summary->createdAt),
                    $known->entries + $summary->entries,
                );
            }
        }

        $summaries = array_values($summaries);
        usort($summaries, static fn (TransactionSummary $a, TransactionSummary $b): int => self::transactionSortKey($b) <=> self::transactionSortKey($a));

        return \array_slice($summaries, $offset, $limit);
    }

    /**
     * Number of transactions read by several queries, each on its own audit table: a transaction that wrote in several
     * tables of one connection is counted once (one that wrote in the audit tables of two connections, twice).
     *
     * @param list<Query> $queries
     */
    public static function countTransactionsOf(array $queries): int
    {
        $count = 0;
        foreach (self::byConnection($queries) as $group) {
            if (1 === \count($group)) {
                // the entries without transaction id, each a transaction of its own, are counted apart: COUNT(DISTINCT)
                // alone lets MySQL and MariaDB walk the transaction_id index from one transaction to the next
                $column = $group[0]->transactionColumn();
                $distinct = $group[0]->buildTransactionQueryBuilder()
                    ->select(\sprintf('COUNT(DISTINCT %s)', $column))
                    ->executeQuery()
                    ->fetchOne()
                ;
                $alone = $group[0]->buildTransactionQueryBuilder()
                    ->select('COUNT(*)')
                    ->andWhere(\sprintf('%s IS NULL', $column))
                    ->executeQuery()
                    ->fetchOne()
                ;
                $result = (is_numeric($distinct) ? (int) $distinct : 0) + (is_numeric($alone) ? (int) $alone : 0);
            } else {
                [$sql, $params, $types] = self::union($group, static fn (Query $query): QueryBuilder => $query->buildTransactionQueryBuilder()->select($query->transactionSelect())->distinct(), 'UNION');
                $result = $group[0]->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM (%s) u', $sql), $params, $types);
            }

            $count += is_numeric($result) ? (int) $result : 0;
        }

        return $count;
    }

    /**
     * Number of transactions read by several queries, each on its own audit table, by day of their entries ("Y-m-d" as
     * stored, days in ascending order, the days without any left out): a transaction that wrote in several tables of
     * one connection is counted once a day (one that wrote in the audit tables of two connections, twice), one whose
     * entries span midnight on each of its days.
     *
     * @param list<Query> $queries
     *
     * @return array<string, int>
     */
    public static function countTransactionsByDayOf(array $queries): array
    {
        $counts = [];
        foreach (self::byConnection($queries) as $group) {
            $rows = 1 === \count($group)
                ? $group[0]->countTransactionsByDay()
                : self::countUnionByDay($group);
            foreach ($rows as $day => $actions) {
                $counts[$day] = ($counts[$day] ?? 0) + $actions;
            }
        }

        ksort($counts);

        return $counts;
    }

    public function addFilter(FilterInterface $filter): self
    {
        $this->checkFilter($filter->getName());
        $this->filters[$filter->getName()][] = $filter;

        return $this;
    }

    /**
     * Runs a callable that adds filters to the query, and keeps the filters it adds apart: they restrict what the query
     * reads whatever its other filters (a SimpleFilter on a column the query already filters is ANDed with them, not
     * merged into one IN clause), and resetQueryPart('filters') keeps them. The reader applies the read scope this way.
     *
     * @param callable(self): void $constraint
     */
    public function constrain(callable $constraint): self
    {
        // the filters themselves are held, not only their ids: a filter the callable drops would otherwise be freed,
        // and one it adds could take its id
        $before = [];
        foreach ($this->filters as $filters) {
            foreach ($filters as $filter) {
                $before[spl_object_id($filter)] = $filter;
            }
        }

        // the callable sees the filters of the query; those it adds are moved apart
        $constraint($this);

        $added = array_fill_keys($this->getSupportedFilters(), []);
        foreach ($this->filters as $name => $filters) {
            foreach ($filters as $filter) {
                if (!isset($before[spl_object_id($filter)])) {
                    $added[$name][] = $filter;
                }
            }

            $this->filters[$name] = array_values(array_filter($filters, static fn (FilterInterface $filter): bool => isset($before[spl_object_id($filter)])));
        }

        $this->constraints[] = $added;

        return $this;
    }

    public function addOrderBy(string $field, string $direction = 'DESC'): self
    {
        $this->checkFilter($field);

        if (!\in_array($direction, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('Invalid sort direction, allowed value: ASC, DESC');
        }

        $this->orderBy[$field] = $direction;

        return $this;
    }

    /**
     * Adds the root filter of the history the query reads.
     *
     * @internal
     */
    public function setHistoryRoot(RootFilter $filter): self
    {
        $this->historyRoot = $filter;

        return $this->addFilter($filter);
    }

    /**
     * Sorts a null transaction id as an empty string, on every platform.
     *
     * @internal
     */
    public function sortNullTransactionIdAsEmpty(): self
    {
        $this->nullTransactionIdAsEmpty = true;

        return $this;
    }

    public function resetOrderBy(): self
    {
        return $this->resetQueryPart('orderBy');
    }

    public function resetQueryPart(string $part): self
    {
        $allowedParts = ['orderBy', 'limit', 'filters'];

        if (!\in_array($part, $allowedParts, true)) {
            throw new InvalidArgumentException(\sprintf('Invalid query part "%s", allowed parts: %s.', $part, implode(', ', $allowedParts)));
        }

        match ($part) {
            'orderBy' => $this->orderBy = [],
            'limit' => [$this->limit, $this->offset] = [0, 0],
            'filters' => $this->filters = array_fill_keys($this->getSupportedFilters(), []),
        };

        return $this;
    }

    public function limit(int $limit, int $offset = 0): self
    {
        if (0 > $limit) {
            throw new InvalidArgumentException('Limit cannot be negative.');
        }

        if (0 > $offset) {
            throw new InvalidArgumentException('Offset cannot be negative.');
        }

        $this->limit = $limit;
        $this->offset = $offset;

        return $this;
    }

    /**
     * Audit table read by the query, as it appears in SQL.
     */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Column of the transaction ids of the audit table (Query::TRANSACTION_ID), or Query::LEGACY_TRANSACTION_HASH in a
     * table not migrated to schema v2: the filter to read the entries of transactions.
     */
    public function getTransactionColumn(): string
    {
        return \in_array(self::TRANSACTION_ID, $this->columns(), true) ? self::TRANSACTION_ID : self::LEGACY_TRANSACTION_HASH;
    }

    /**
     * SQL expression of the transaction id of an entry ("at" alias): transaction_id, transaction_hash in a table not
     * migrated to schema v2, or the hash of the rows not converted yet in a table being migrated, as in
     * Entry::fromArray().
     */
    public function getTransactionExpression(): string
    {
        return $this->transactionColumn();
    }

    /**
     * Entries of transactions read by the query (its filters kept), most recent first: in a table being migrated to
     * schema v2, the rows whose transaction_hash is not converted yet stand for their transaction by that hash, as in
     * Entry::fromArray().
     *
     * @param list<string> $transactionIds ids of TransactionSummary
     * @param int          $limit          entries read at most, 0 for no limit
     *
     * @return list<Entry>
     */
    public function transactionEntries(array $transactionIds, int $limit = 0): array
    {
        if ([] === $transactionIds) {
            return [];
        }

        $query = (clone $this)
            ->resetOrderBy()
            ->addOrderBy(self::CREATED_AT, 'DESC')
            ->addOrderBy(self::ID, 'DESC')
            ->limit($limit)
        ;
        // apart from the filters of the query, which may filter the same column
        $column = $this->getTransactionColumn();
        $entries = (clone $query)->constrain(static fn (self $query): self => $query->addFilter(new SimpleFilter($column, $transactionIds)))->execute();
        if (!$this->isBeingMigrated()) {
            return $entries;
        }

        $legacy = (clone $query)
            ->constrain(static fn (self $query): self => $query
                ->addFilter(new SimpleFilter(self::LEGACY_TRANSACTION_HASH, $transactionIds))
                ->addFilter(new NullFilter(self::TRANSACTION_ID)))
            ->execute()
        ;
        $entries = [...$entries, ...$legacy];
        usort($entries, static fn (Entry $a, Entry $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return 0 < $limit ? \array_slice($entries, 0, $limit) : $entries;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getTimezone(): \DateTimeZone
    {
        return $this->timezone;
    }

    /**
     * Sets the audit root index table that root filters read.
     */
    public function setRootIndexTable(string $rootIndexTable): self
    {
        $this->rootIndexTable = $rootIndexTable;

        return $this;
    }

    public function getRootIndexTable(): string
    {
        return $this->rootIndexTable ?? throw new InvalidArgumentException('The audit root index table of the query is not set.');
    }

    public function getSupportedFilters(): array
    {
        return [self::ROOT, self::BLAME, self::CURSOR, self::ID, self::TYPE, self::OBJECT_ID, self::DISCRIMINATOR, self::TRANSACTION_ID, self::USER_ID, self::CREATED_AT, self::JSON, self::DIFFS, self::LEGACY_TRANSACTION_HASH];
    }

    /**
     * Filters of the query, without those added through constrain().
     *
     * @return array<string, FilterInterface[]>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    public function getOrderBy(): array
    {
        return $this->orderBy;
    }

    /**
     * @return array<int>
     */
    public function getLimit(): array
    {
        return [$this->limit, $this->offset];
    }

    /**
     * @param bool $withRootPath selects the path entries read through a root filter were indexed under
     */
    private function buildQueryBuilder(bool $withRootPath = false): QueryBuilder
    {
        $queryBuilder = $this->connection->createQueryBuilder();
        $queryBuilder
            ->select('*')
            ->from($this->table, 'at')
        ;

        // entries read through a root filter tell the path they were indexed under
        if ($withRootPath && $this->historyRoot instanceof RootFilter) {
            $data = $this->historyRoot->getRootPathSQL($this);
            $queryBuilder->select('at.*', $data['sql'].' AS root_path');
            foreach ($data['params'] as $name => $value) {
                if (\is_array($value)) {
                    $queryBuilder->setParameter($name, $value, ArrayParameterType::STRING);
                } else {
                    $queryBuilder->setParameter($name, $value);
                }
            }
        }

        // build WHERE clause(s)
        $queryBuilder = $this->buildWhere($queryBuilder);

        // build ORDER BY part
        $queryBuilder = $this->buildOrderBy($queryBuilder);

        // build LIMIT part
        return $this->buildLimit($queryBuilder);
    }

    /**
     * Builds the query of execute(): a deep page of an unfiltered query is read with a deferred join on MySQL and
     * MariaDB, which skip the first rows on the created_at index alone instead of reading them whole (measured on
     * MySQL 8.4 with 300,000 rows: 605 ms -> 18 ms at offset 100,000). PostgreSQL gains nothing from it.
     */
    private function buildPageQueryBuilder(): QueryBuilder
    {
        if (0 === $this->offset || $this->hasFilters() || !$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return $this->buildQueryBuilder(true);
        }

        $page = $this->buildQueryBuilder()->select('id');
        $queryBuilder = $this->connection->createQueryBuilder()
            ->select('at.*')
            ->from($this->table, 'at')
            ->innerJoin('at', '('.$page->getSQL().')', 'page', 'at.id = page.id')
        ;

        foreach ($this->orderBy as $field => $direction) {
            $queryBuilder->addOrderBy('at.'.$field, $direction);
        }

        return $queryBuilder;
    }

    /**
     * Columns of the order of the query, when iterate() can page it by keyset: the order ends with the id (unique) and
     * sorts on non-null columns only, on a platform of pagesByKeyset().
     *
     * @return null|non-empty-list<array{string, string, bool}> SQL expression, column, descending
     */
    private function keysetColumns(): ?array
    {
        if (self::ID !== array_key_last($this->orderBy) || !$this->pagesByKeyset()) {
            return null;
        }

        $columns = [];
        foreach ($this->orderBy as $field => $direction) {
            $expression = match (true) {
                self::ID === $field, self::CREATED_AT === $field => 'at.'.$field,
                self::TRANSACTION_ID === $field && $this->nullTransactionIdAsEmpty => "COALESCE(at.transaction_id, '')",
                default => null,
            };
            if (null === $expression) {
                return null;
            }

            $columns[] = [$expression, $field, 'DESC' === $direction];
        }

        return $columns;
    }

    /**
     * Keeps the rows that come after $row in the order of the query.
     *
     * @param non-empty-list<array{string, string, bool}> $keyset
     * @param array<string, mixed>                        $row
     */
    private function afterRow(QueryBuilder $queryBuilder, array $keyset, array $row): void
    {
        $conditions = [];
        foreach ($keyset as $index => [$expression, $field, $descending]) {
            if (!\array_key_exists($field, $row)) {
                throw new InvalidArgumentException(\sprintf('The rows of "%s" have no "%s" column to page by.', $this->table, $field));
            }

            $value = $row[$field];
            if (self::ID === $field) {
                $queryBuilder->setParameter('iterate_'.$index, is_numeric($value) ? (int) $value : 0, ParameterType::INTEGER);
            } else {
                $queryBuilder->setParameter('iterate_'.$index, \is_scalar($value) ? (string) $value : '');
            }

            $conditions[] = [\sprintf('%s %s :iterate_%d', $expression, $descending ? '<' : '>', $index), \sprintf('%s = :iterate_%d', $expression, $index)];
        }

        // a row comes after when it is past $row on a column and level with it on the columns before
        $condition = array_pop($conditions)[0];
        while ([] !== $conditions) {
            [$past, $level] = array_pop($conditions);
            $condition = \sprintf('%s OR (%s AND (%s))', $past, $level, $condition);
        }

        if (1 === \count($keyset)) {
            $queryBuilder->andWhere($condition);

            return;
        }

        [$expression, , $descending] = $keyset[0];

        // the range on the first column alone first: PostgreSQL does not start an index scan from an OR
        $queryBuilder->andWhere(\sprintf('%s %s :iterate_0 AND (%s)', $expression, $descending ? '<=' : '>=', $condition));
    }

    /**
     * Platforms on which iterate() pages by keyset: they are tested, return the column names as they are written, and
     * MySQL and PostgreSQL send a whole result set to PHP.
     */
    private function pagesByKeyset(): bool
    {
        $platform = $this->connection->getDatabasePlatform();

        return $platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform || $platform instanceof SQLitePlatform;
    }

    private function hasFilters(): bool
    {
        return array_any([$this->filters, ...$this->constraints], static fn (array $group): bool => array_any($group, static fn (array $filters): bool => [] !== $filters));
    }

    private function groupFilters(array $filters): array
    {
        $grouped = [];

        foreach ($filters as $filter) {
            $grouped[$filter::class] ??= [];

            $grouped[$filter::class][] = $filter;
        }

        return $grouped;
    }

    private function mergeSimpleFilters(array $filters): SimpleFilter
    {
        if ([] === $filters) {
            throw new InvalidArgumentException('$filters cannot be empty.');
        }

        $merged = [];
        $name = null;

        foreach ($filters as $filter) {
            $name ??= $filter->getName();

            if (\is_array($filter->getValue())) {
                $merged = array_merge($merged, $filter->getValue());
            } else {
                $merged[] = $filter->getValue();
            }
        }

        return new SimpleFilter($name, $merged);
    }

    private function buildWhere(QueryBuilder $queryBuilder): QueryBuilder
    {
        $used = [];
        foreach ([$this->filters, ...$this->constraints] as $group) {
            $this->applyFilters($queryBuilder, $group, $used);
        }

        return $queryBuilder;
    }

    /**
     * @param array<string, FilterInterface[]> $group
     * @param array<array-key, true>           $used  names of the parameters already bound
     */
    private function applyFilters(QueryBuilder $queryBuilder, array $group, array &$used): void
    {
        foreach ($group as $rawFilters) {
            if (0 === (is_countable($rawFilters) ? \count($rawFilters) : 0)) {
                continue;
            }

            // group filters by class
            $grouped = $this->groupFilters($rawFilters);

            foreach ($grouped as $class => $filters) {
                switch ($class) {
                    case SimpleFilter::class:
                        $filters = [$this->mergeSimpleFilters($filters)];

                        break;

                    case RangeFilter::class:
                    case DateRangeFilter::class:
                        break;
                }

                foreach ($filters as $filter) {
                    // Use query-aware or platform-aware method if available
                    if ($filter instanceof QueryAwareFilterInterface) {
                        $data = $filter->getSQLForQuery($this);
                    } elseif ($filter instanceof PlatformAwareFilterInterface) {
                        $data = $filter->getSQLWithConnection($this->connection);
                    } else {
                        $data = $filter->getSQL();
                    }

                    $sql = $data['sql'];
                    $params = [];
                    foreach ($data['params'] as $name => $value) {
                        // two filters of the same kind (one of the query, one of a constraint) bind the same names
                        $unique = $name;
                        for ($i = 2; isset($used[$unique]); ++$i) {
                            $unique = $name.'_c'.$i;
                        }

                        if ($unique !== $name) {
                            $sql = (string) preg_replace('/(?<![:\w]):'.preg_quote($name, '/').'(?!\w)/', ':'.$unique, $sql);
                        }

                        $used[$unique] = true;
                        $params[$unique] = $value;
                    }

                    $queryBuilder->andWhere($sql);

                    foreach ($params as $name => $value) {
                        if (\is_array($value)) {
                            $queryBuilder->setParameter($name, $value, ArrayParameterType::STRING);
                        } else {
                            $queryBuilder->setParameter($name, $value);
                        }
                    }
                }
            }
        }
    }

    private function buildOrderBy(QueryBuilder $queryBuilder): QueryBuilder
    {
        foreach ($this->orderBy as $field => $direction) {
            $queryBuilder->addOrderBy(self::TRANSACTION_ID === $field && $this->nullTransactionIdAsEmpty ? "COALESCE(transaction_id, '')" : $field, $direction);
        }

        return $queryBuilder;
    }

    private function buildLimit(QueryBuilder $queryBuilder): QueryBuilder
    {
        if (0 < $this->limit) {
            $queryBuilder->setMaxResults($this->limit);
        }

        if (0 < $this->offset) {
            $queryBuilder->setFirstResult($this->offset);
        }

        return $queryBuilder;
    }

    /**
     * Groups queries by connection, in the order of their first query.
     *
     * @param list<Query> $queries
     *
     * @return list<non-empty-list<Query>>
     */
    private static function byConnection(array $queries): array
    {
        $groups = [];
        foreach ($queries as $query) {
            $groups[spl_object_id($query->connection)][] = $query;
        }

        return array_values($groups);
    }

    /**
     * Reads a page of the transactions of queries sharing a connection.
     *
     * @param non-empty-list<Query> $group
     *
     * @return list<TransactionSummary>
     */
    private static function readTransactions(array $group, int $limit, int $offset): array
    {
        $first = $group[0];
        if (1 === \count($group) && !$first->isBeingMigrated() && $offset + $limit <= self::WALK_MAX_TRANSACTIONS) {
            $walked = $first->walkTransactions($limit, $offset);
            if (null !== $walked) {
                return $walked;
            }
        }

        if (1 === \count($group) && !$first->isBeingMigrated()) {
            $column = $first->transactionColumn();
            $rows = $first->buildTransactionQueryBuilder()
                ->select($first->transactionSelect().', MAX(at.created_at) AS last_at, COUNT(*) AS entries')
                ->groupBy($column, $first->entryIdExpression())
                ->orderBy('MAX(at.created_at)', 'DESC')
                ->addOrderBy(\sprintf("COALESCE(%s, '')", $column), 'DESC')
                // the alias: MySQL does not match an expression on a grouped expression (only entries without
                // transaction id have one, so where nulls sort does not matter)
                ->addOrderBy('entry_id', 'DESC')
                ->setMaxResults($limit)
                ->setFirstResult($offset)
                ->executeQuery()
                ->fetchAllAssociative()
            ;
        } else {
            [$sql, $params, $types] = self::union($group, static fn (Query $query): QueryBuilder => $query->buildTransactionQueryBuilder()
                ->select($query->transactionSelect().', MAX(at.created_at) AS last_at, COUNT(*) AS entries')
                // entry_table grouped too: MySQL does not see that it depends on a grouped COALESCE() (table being migrated)
                ->groupBy($query->transactionColumn(), $query->entryIdExpression(), $query->entryTableExpression()), 'UNION ALL');
            $sql = $first->connection->getDatabasePlatform()->modifyLimitQuery(
                \sprintf(
                    "SELECT tx, entry_id, entry_table, MAX(last_at) AS last_at, SUM(entries) AS entries FROM (%s) u GROUP BY tx, entry_id, entry_table ORDER BY MAX(last_at) DESC, COALESCE(tx, '') DESC, COALESCE(entry_table, '') DESC, COALESCE(entry_id, 0) DESC",
                    $sql,
                ),
                $limit,
                $offset,
            );
            $rows = $first->connection->fetchAllAssociative($sql, $params, $types);
        }

        return \array_map(static function (array $row) use ($first): TransactionSummary {
            $lastAt = $row['last_at'];
            \assert(\is_string($lastAt));

            return new TransactionSummary(
                \is_scalar($row['tx'] ?? null) ? (string) $row['tx'] : null,
                is_numeric($row['entry_id'] ?? null) ? (int) $row['entry_id'] : null,
                \is_string($row['entry_table'] ?? null) ? $row['entry_table'] : null,
                new \DateTimeImmutable($lastAt, $first->timezone),
                is_numeric($row['entries']) ? (int) $row['entries'] : 0,
            );
        }, $rows);
    }

    /**
     * Reads a page of the transactions of the query by walking its entries most recent first, on the created_at index,
     * until $offset + $limit transactions are found: the first pages no longer group the whole table. Null when the walk
     * reads, or would read at the rate of its first batches, more than WALK_MAX_ROWS entries (very large transactions):
     * the caller groups the table instead.
     *
     * The walk reads every entry of the instant where it stops, so that the transactions of that instant keep the order
     * of a grouped read (date of their most recent entry, then transaction id, both descending).
     *
     * @return null|list<TransactionSummary>
     */
    private function walkTransactions(int $limit, int $offset): ?array
    {
        $column = $this->transactionColumn();

        /** @var array<string, array{?string, ?int, string}> $found transaction id or entry id => [transaction id, entry id, date] */
        $found = [];
        $boundary = null;
        $last = null;
        $read = 0;
        $batch = self::WALK_FIRST_BATCH;
        while (true) {
            $queryBuilder = $this->buildTransactionQueryBuilder()
                ->select(\sprintf('at.id, %s AS tx, at.created_at', $column))
                ->orderBy('at.created_at', 'DESC')
                ->addOrderBy('at.id', 'DESC')
                ->setMaxResults($batch)
            ;
            if (null !== $last) {
                $queryBuilder
                    // the range on created_at alone first: PostgreSQL does not start an index scan from an OR
                    ->andWhere('at.created_at <= :walk_at AND (at.created_at < :walk_at OR at.id < :walk_id)')
                    ->setParameter('walk_at', $last[0])
                    ->setParameter('walk_id', $last[1], ParameterType::INTEGER)
                ;
            }

            $rows = $queryBuilder->executeQuery()->fetchAllNumeric();
            foreach ($rows as $row) {
                $createdAt = $row[2];
                \assert(\is_string($createdAt));
                if (null !== $boundary && $createdAt !== $boundary) {
                    break 2;
                }

                $transactionId = \is_scalar($row[1]) ? (string) $row[1] : null;
                $entryId = is_numeric($row[0]) ? (int) $row[0] : 0;
                $found[null === $transactionId ? '#'.$entryId : '='.$transactionId] ??= [$transactionId, null === $transactionId ? $entryId : null, $createdAt];
                if (null === $boundary && \count($found) >= $offset + $limit) {
                    $boundary = $createdAt;
                }

                $last = [$createdAt, $entryId];
            }

            $read += \count($rows);
            if (\count($rows) < $batch) {
                break;
            }

            // give up as soon as the entries read so far tell that the page needs more than WALK_MAX_ROWS of them
            if ($read >= self::WALK_MAX_ROWS || (null === $boundary && $read * ($offset + $limit) > self::WALK_MAX_ROWS * \count($found))) {
                return null;
            }

            $batch = min($batch * 2, self::WALK_MAX_BATCH);
        }

        return $this->summaries($found, $limit, $offset);
    }

    /**
     * Walks the entries that come after the transaction $after (raw date of its most recent entry, transaction id or
     * '', entry id or 0), most recent first, until $limit transactions are found. An entry of a transaction met first
     * below the top of the walk belongs to a transaction listed before the cursor when the transaction has a more
     * recent entry: each batch checks the most recent entry of the transactions it meets, on the transaction index.
     * Null when the walk reads, or would read at the rate of the entries it keeps, more than WALK_MAX_ROWS entries.
     *
     * @param array{string, string, int} $after
     *
     * @return null|list<TransactionSummary>
     */
    private function walkTransactionsAfter(array $after, int $limit): ?array
    {
        $column = $this->transactionColumn();

        /** @var array<string, array{?string, ?int, string}> $found transaction id or entry id => [transaction id, entry id, date] */
        $found = [];

        /** @var array<string, true> $skipped transactions listed before the cursor */
        $skipped = [];
        $last = [$after[0], PHP_INT_MAX];
        $read = 0;
        // entries of the transactions not listed before the cursor
        $useful = 0;
        $batch = self::WALK_FIRST_BATCH;
        while (true) {
            $rows = $this->buildTransactionQueryBuilder()
                ->select(\sprintf('at.id, %s AS tx, at.created_at', $column))
                // the range on created_at alone first: PostgreSQL does not start an index scan from an OR
                ->andWhere('at.created_at <= :walk_at AND (at.created_at < :walk_at OR at.id < :walk_id)')
                ->setParameter('walk_at', $last[0])
                ->setParameter('walk_id', $last[1], ParameterType::INTEGER)
                ->orderBy('at.created_at', 'DESC')
                ->addOrderBy('at.id', 'DESC')
                ->setMaxResults($batch)
                ->executeQuery()
                ->fetchAllNumeric()
            ;

            /** @var array<string, string> $met transactions met first in this batch => date of that entry */
            $met = [];
            foreach ($rows as $row) {
                $createdAt = $row[2];
                \assert(\is_string($createdAt));
                $transactionId = \is_scalar($row[1]) ? (string) $row[1] : null;
                $entryId = is_numeric($row[0]) ? (int) $row[0] : 0;
                $last = [$createdAt, $entryId];
                $key = null === $transactionId ? '#'.$entryId : '='.$transactionId;
                if (isset($skipped[$key])) {
                    continue;
                }

                ++$useful;
                if (isset($found[$key])) {
                    continue;
                }

                // the transactions of the cursor's instant listed up to the cursor
                if ($createdAt === $after[0] && [$transactionId ?? '', null === $transactionId ? $entryId : 0] >= [$after[1], $after[2]]) {
                    $skipped[$key] = true;

                    continue;
                }

                $found[$key] = [$transactionId, null === $transactionId ? $entryId : null, $createdAt];
                if (null !== $transactionId) {
                    $met[$transactionId] = $createdAt;
                }
            }

            // a transaction met below its most recent entry has been listed before the cursor
            if ([] !== $met) {
                $latest = [];
                // by chunks: old SQLite versions bind at most 999 parameters
                foreach (array_chunk(\array_map(\strval(...), array_keys($met)), 500) as $chunk) {
                    $latest += $this->buildTransactionQueryBuilder()
                        ->select(\sprintf('%s AS tx, MAX(at.created_at) AS last_at', $column))
                        ->andWhere(\sprintf('%s IN (:walk_transactions)', $column))
                        ->setParameter('walk_transactions', $chunk, ArrayParameterType::STRING)
                        ->groupBy($column)
                        ->executeQuery()
                        ->fetchAllKeyValue()
                    ;
                }
                foreach ($met as $transactionId => $createdAt) {
                    if (($latest[$transactionId] ?? null) !== $createdAt) {
                        unset($found['='.$transactionId]);
                        $skipped['='.$transactionId] = true;
                    }
                }
            }

            $read += \count($rows);
            if (\count($rows) < $batch) {
                break;
            }

            // done once the instant of the last transaction of the page is read whole
            $boundary = \count($found) >= $limit ? array_values($found)[$limit - 1][2] : null;
            if (null !== $boundary && $last[0] !== $boundary) {
                break;
            }

            if ($read >= self::WALK_MAX_ROWS || (null === $boundary && $useful * $limit > self::WALK_MAX_ROWS * \count($found))) {
                return null;
            }

            $batch = min($batch * 2, self::WALK_MAX_BATCH);
        }

        return $this->summaries($found, $limit, 0);
    }

    /**
     * Date of a transaction as the audit table stores it, so that the walk compares it with the stored dates as they
     * are: SQLite compares them as strings, PostgreSQL trims the trailing zeros of their fractions.
     */
    private function rawDateOf(TransactionSummary $transaction): string
    {
        $date = $transaction->createdAt->setTimezone($this->timezone)->format('Y-m-d H:i:s.u');

        // the most recent stored date up to that instant: the instant itself when an entry has it
        $stored = $this->connection->createQueryBuilder()
            ->select('at.created_at')
            ->from($this->table, 'at')
            ->where('at.created_at <= :cursor_at')
            ->setParameter('cursor_at', $date)
            ->orderBy('at.created_at', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne()
        ;

        return \is_string($stored) && new \DateTimeImmutable($stored, $this->timezone)->format('Y-m-d H:i:s.u') === $date ? $stored : $date;
    }

    /**
     * Sorts the transactions a walk found, keeps a page of them and counts their entries.
     *
     * @param array<string, array{?string, ?int, string}> $found
     *
     * @return list<TransactionSummary>
     */
    private function summaries(array $found, int $limit, int $offset): array
    {
        $column = $this->transactionColumn();
        $page = \array_map(fn (array $transaction): array => [$transaction[0], $transaction[1], new \DateTimeImmutable($transaction[2], $this->timezone)], array_values($found));
        usort($page, static fn (array $a, array $b): int => [$b[2], $b[0] ?? '', $b[1] ?? 0] <=> [$a[2], $a[0] ?? '', $a[1] ?? 0]);
        $page = \array_slice($page, $offset, $limit);

        // number of entries of each transaction, with the filters of the query, on the transaction index
        $transactionIds = array_values(array_filter(array_column($page, 0), \is_string(...)));
        $entries = [] === $transactionIds ? [] : $this->buildTransactionQueryBuilder()
            ->select(\sprintf('%s AS tx, COUNT(*) AS entries', $column))
            ->andWhere(\sprintf('%s IN (:walk_transactions)', $column))
            ->setParameter('walk_transactions', $transactionIds, ArrayParameterType::STRING)
            ->groupBy($column)
            ->executeQuery()
            ->fetchAllKeyValue()
        ;

        return \array_map(fn (array $transaction): TransactionSummary => new TransactionSummary(
            $transaction[0],
            $transaction[1],
            null === $transaction[0] ? $this->table : null,
            $transaction[2],
            null === $transaction[0] ? 1 : (is_numeric($entries[$transaction[0]] ?? null) ? (int) $entries[$transaction[0]] : 0),
        ), $page);
    }

    /**
     * Joins the statements built for queries sharing a connection, each one with its own parameter names.
     *
     * @param non-empty-list<Query>         $group
     * @param callable(Query): QueryBuilder $build
     *
     * @return array{string, array<string, mixed>, array<string, mixed>}
     */
    private static function union(array $group, callable $build, string $operator): array
    {
        $parts = [];
        $params = [];
        $types = [];
        foreach ($group as $index => $query) {
            $queryBuilder = $build($query);
            $sql = $queryBuilder->getSQL();
            $partTypes = $queryBuilder->getParameterTypes();
            foreach ($queryBuilder->getParameters() as $name => $value) {
                $renamed = \sprintf('%s_u%d', $name, $index);
                $sql = (string) preg_replace(\sprintf('/(?<![:\w]):%s(?!\w)/', preg_quote((string) $name, '/')), ':'.$renamed, $sql);
                $params[$renamed] = $value;
                if (isset($partTypes[$name])) {
                    $types[$renamed] = $partTypes[$name];
                }
            }

            $parts[] = $sql;
        }

        return [implode(' '.$operator.' ', $parts), $params, $types];
    }

    /**
     * Transactions of queries sharing a connection by day: the distinct transactions of each day, across the tables.
     *
     * @param non-empty-list<Query> $group
     *
     * @return array<string, int>
     */
    private static function countUnionByDay(array $group): array
    {
        [$sql, $params, $types] = self::union($group, static fn (Query $query): QueryBuilder => $query->buildTransactionQueryBuilder()
            ->select(\sprintf('%s, DATE(at.%s) AS day', $query->transactionSelect(), self::CREATED_AT))
            ->distinct(), 'UNION');
        $rows = $group[0]->connection->fetchAllAssociative(\sprintf('SELECT day, COUNT(*) AS actions FROM (%s) u GROUP BY day ORDER BY day', $sql), $params, $types);

        $counts = [];
        foreach ($rows as $row) {
            if (\is_scalar($row['day']) && is_numeric($row['actions'])) {
                $counts[(string) $row['day']] = (int) $row['actions'];
            }
        }

        return $counts;
    }

    /**
     * @return array{\DateTimeImmutable, string, string, int}
     */
    private static function transactionSortKey(TransactionSummary $summary): array
    {
        return [$summary->createdAt, $summary->transactionId ?? '', $summary->table ?? '', $summary->entryId ?? 0];
    }

    /**
     * @return list<string>
     */
    private function columns(): array
    {
        return $this->columns ??= SchemaHelper::getTableColumnNames($this->connection, $this->table);
    }

    /**
     * A table being migrated to schema v2 keeps transaction_hash next to transaction_id until its values are converted.
     */
    private function isBeingMigrated(): bool
    {
        return \in_array(self::TRANSACTION_ID, $this->columns(), true) && \in_array(self::LEGACY_TRANSACTION_HASH, $this->columns(), true);
    }

    /**
     * Expression of the transaction id of an entry: in a table being migrated, the hash of a row not converted yet.
     */
    private function transactionColumn(): string
    {
        return $this->isBeingMigrated()
            ? \sprintf('COALESCE(at.%s, at.%s)', self::TRANSACTION_ID, self::LEGACY_TRANSACTION_HASH)
            : 'at.'.$this->getTransactionColumn();
    }

    /**
     * Id of an entry without transaction id, which is a transaction of its own; null for the others.
     */
    private function entryIdExpression(): string
    {
        return \sprintf('CASE WHEN %s IS NULL THEN at.id END', $this->transactionColumn());
    }

    /**
     * Columns identifying a transaction: its id, or the id and table of an entry without transaction id.
     */
    private function transactionSelect(): string
    {
        $column = $this->transactionColumn();

        return \sprintf('%s AS tx, %s AS entry_id, %s AS entry_table', $column, $this->entryIdExpression(), $this->entryTableExpression());
    }

    /**
     * Table of an entry without transaction id; null for the others.
     */
    private function entryTableExpression(): string
    {
        return \sprintf('CASE WHEN %s IS NULL THEN %s END', $this->transactionColumn(), $this->connection->quote($this->table));
    }

    /**
     * Statement on the audit table with the filters of the query, without its order and limit.
     */
    private function buildTransactionQueryBuilder(): QueryBuilder
    {
        return $this->buildWhere($this->connection->createQueryBuilder()->from($this->table, 'at'));
    }

    private function checkFilter(string $filter): void
    {
        if (!\in_array($filter, $this->getSupportedFilters(), true)) {
            throw new InvalidArgumentException(\sprintf('Unsupported "%s" filter, allowed filters: %s.', $filter, implode(', ', $this->getSupportedFilters())));
        }
    }
}
