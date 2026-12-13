---
description: "Query Doctrine audit entries with the Reader and Query APIs: createQuery() options, pagination by entries or by transactions, entries of a transaction, filters and access control."
---

# Querying Audits

> **Read and query audit entries with the Reader and Query APIs**

This guide covers how to read and query audit entries using the `Reader` and `Query` APIs.

## 🔍 Overview

The DoctrineProvider includes a querying system built on top of Doctrine DBAL:

```mermaid
flowchart LR
    R["Reader"] --> Q["Query"]
    Q --> F["Filters"]
    Q --> E["Entry[]"]
```

- **Reader** — Factory for creating queries and utilities
- **Query** — Builds and executes audit queries against DBAL
- **Filters** — Filter results by various criteria
- **Entry** — Represents a single audit log entry

## 📖 The Reader Class

### Namespace

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
```

### Creating a Reader

```php
$reader = new Reader($provider);
```

### Creating a Query

```php
// Simple query for all audits of an entity
$query = $reader->createQuery(App\Entity\Post::class);
$audits = $query->execute();

// Query with options
$query = $reader->createQuery(App\Entity\Post::class, [
    'object_id' => 42,        // Specific entity ID
    'type'      => 'update',  // Action type
    'page'      => 1,         // Pagination
    'page_size' => 20,
]);
```

### Query Options

| Option             | Type                    | Default | Description                               |
|--------------------|-------------------------|---------|-------------------------------------------|
| `object_id`        | `int\|string\|array`    | `null`  | Filter by entity ID(s)                    |
| `type`             | `string\|array`         | `null`  | Filter by action type(s)                  |
| `blame_id`         | `int\|string\|array`    | `null`  | Filter by user ID(s) who made changes     |
| `user_id`          | `int\|string\|array`    | `null`  | Alias for `blame_id`                      |
| `transaction_id`   | `string\|array`         | `null`  | Filter by transaction ID(s) (ULID)        |
| `changed_field`    | `string\|list<string>`  | `null`  | Entries whose diff touches this field, or one of these fields (see [ChangedFieldFilter](filters.md#-changedfieldfilter)) |
| `blame_origin`     | `string\|BlameOrigin\|array` | `null` | Entries made from these origins (see [BlameOriginFilter](filters.md#-blameoriginfilter)) |
| `page`             | `int\|null`             | `1`     | Page number (1-based)                     |
| `page_size`        | `int\|null`             | `50`    | Number of entries per page                |
| `strict`           | `bool`                  | `true`  | With single table inheritance, keep only the entries of the queried class (filter on the discriminator) |

## 📄 Executing a Query

```php
// Returns an array of Entry objects
$entries = $query->execute();

// Returns the total count (ignoring pagination)
$total = $query->count();

// Yields the raw rows one at a time (created_at is a string), for exports and other large reads
foreach ($query->iterate() as $row) {
    // ...
}
```

`iterate()` keeps memory flat whatever the number of rows: when the order of the query ends with the id (the default
order, `created_at` then `id`, does), it reads the rows by batches of 1,000, each one starting after the last row of the
previous one (on SQLite, MySQL, MariaDB and PostgreSQL). Another order, or another platform, is read in one statement,
which MySQL and PostgreSQL send whole to PHP. Since each batch is a statement of its own, rows written while the
iteration runs are read too when they sort after the last row read; run it in a `REPEATABLE READ` transaction for a
fixed view.

## 📃 Pagination

```php
<?php

$query = $reader->createQuery(App\Entity\Post::class);
$result = $reader->paginate($query, page: 2, pageSize: 25);

// $result contains:
// 'results'         → \ArrayIterator<int|string, Entry>
// 'currentPage'     → int
// 'hasPreviousPage' → bool
// 'hasNextPage'     → bool
// 'previousPage'    → int|null
// 'nextPage'        → int|null
// 'numPages'        → int
// 'haveToPaginate'  → bool
// 'numResults'      → int
// 'pageSize'        → int

foreach ($result['results'] as $entry) {
    echo $entry->type . ': ' . $entry->objectId . "\n";
}
```

### Pages of transactions

A transaction (an action: the flushes of one database transaction share its id) often writes several entries, so pages of entries cut actions and hold a varying
number of them. `transactions()` pages the transactions the query reads instead, with its filters (its order and limit
do not apply), most recent first:

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

$query = $reader->createQuery(App\Entity\Post::class, ['page_size' => null]);

$total = $query->countTransactions();
$transactions = $query->transactions(limit: 25, offset: 25);   // list<TransactionSummary>, page 2

// then the entries of these transactions, with the same filters, most recent first
$ids = array_values(array_filter(array_map(static fn ($transaction) => $transaction->transactionId, $transactions)));
$entries = $query->transactionEntries($ids);                    // or transactionEntries($ids, limit: 1000)

// an entry without transaction id is a transaction of its own
foreach ($transactions as $transaction) {
    if (null === $transaction->transactionId && $transaction->table === $query->getTable()) {
        $entries = [...$entries, ...(clone $query)->addFilter(new SimpleFilter(Query::ID, (string) $transaction->entryId))->execute()];
    }
}
```

A `TransactionSummary` tells its `transactionId`, the date of its most recent entry (`createdAt`) and its number of
`entries`. Transactions are ordered by that date, then by transaction id (both descending). An entry written without
transaction id is a transaction of its own: `transactionId` is null, `entryId` and `table` identify it. A table not
migrated to schema v2 is read through its `transaction_hash` column; in a table being migrated (`audit:schema:migrate`
without `--convert-transaction-hash`), a row not converted yet stands for its transaction by its hash, as
`$entry->transactionId` does, and `transactionEntries()` reads it too.

`Query::transactionsOf($queries, $limit, $offset)` and `Query::countTransactionsOf($queries)` do the same across
several audit tables (one query per table): a transaction that wrote in several tables is one transaction. The tables
of one connection are read in one statement; across connections, each one is read for `$offset + $limit`
transactions. A transaction stored on two connections is listed once but counted twice (the last page may come out
short), and its number of `entries` only counts the part read on each connection.

When the transactions are read on one audit table (a query alone, or the only table of its connection), a page that
ends within the first 10,000 transactions walks the entries most recent first, on the `created_at` index, until it has
found them. Measured with 3,000,000 entries in 750,000 transactions, by pages of 50: page 1 in 2 to 6 ms, page 100 in
40 to 100 ms, instead of 1.3 to 25 s. A deep page with a very selective filter that the date order does not serve (one
user, anonymous entries) can be slower than grouping: up to 1.4 s instead of 75 ms on PostgreSQL. The other pages group
the entries the filters keep, in the database:
- deeper pages;
- a page whose walk reads, or would read, more than 50,000 entries (very large transactions);
- a table being migrated;
- several tables of one connection, read in one statement.

On a large table without a selective filter, such a page costs a pass over the table, and so does
`countTransactions()`.

To read deep pages without that pass, page by cursor: `transactionsAfter($after, $limit)` returns the transactions
that come after the `TransactionSummary` `$after`, in the same order, as a "show older actions" link does. The walk
starts at `$after`, so every page costs about as much as the first one, at any depth:

```php
$page = $query->transactions(limit: 25);
while ([] !== $page) {
    // ...
    $page = $query->transactionsAfter(end($page), limit: 25);
}
```

The cursor stands where `$after` was listed: at its `createdAt`, then its transaction id (or its `entryId`, for an
entry without transaction id), so a transaction written again or pruned since does not move it. `$after` must come
from the same audit table: an entry of another table is refused. A cursor page groups
the table, like an offset page, when the table is being migrated, or when its walk reads more than 50,000 entries
(very large transactions). It reads one audit table: `transactionsOf()` has no cursor variant.

`countTransactionsByDay()` counts the transactions the query reads by day of their entries, for an activity graph:

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;

$query = $reader->createQuery(App\Entity\Post::class, ['page_size' => null])
    ->addFilter(new DateRangeFilter(Query::CREATED_AT, new DateTimeImmutable('-29 days midnight')));

$query->countTransactionsByDay();   // ['2026-11-24' => 13, '2026-11-25' => 4]
```

Days are those of the `created_at` column as stored (`DATE(created_at)`), in ascending order; days without any
transaction are left out. A transaction whose entries span midnight counts on each of its days, as a filter on either
day finds it.

## 🔎 Querying by Transaction

Retrieve all audit entries related to the same database transaction across all configured entities:

```php
<?php

// Get all entries that belong to the same transaction
$byEntity = $reader->getAuditsByTransactionId('01JH8Z6Q3C2V5W7X9Y0A1B2C3D');

// Returns: ['App\Entity\Post' => [Entry, ...], 'App\Entity\Comment' => [Entry, ...]]
foreach ($byEntity as $entityClass => $entries) {
    echo "Entity: $entityClass\n";
    foreach ($entries as $entry) {
        echo '  ' . $entry->type . ' #' . $entry->objectId . "\n";
    }
}
```

> [!NOTE]
> `getAuditsByTransactionId()` silently skips entities for which the current user does not have the `view` role.
> `getAuditsByTransactionHash()` is deprecated: it forwards to `getAuditsByTransactionId()`, which also finds the
> rows of tables not migrated yet by their legacy `transaction_hash`.

## 🧩 Provider-agnostic reading (`find()`)

`Reader` implements the core read contract `DH\Auditor\Reader\AuditReaderInterface`: code that must work with any
provider (such as an MCP server) reads entries by criteria, across audit tables, most recent first, by
cursor pages.

```php
<?php

use DH\Auditor\Reader\EntryCriteria;

$reader->getReadableEntities(); // audited entities whose "view" role the current user has, sorted

// what a user did last week, across all readable entities
$criteria = new EntryCriteria(blameIds: ['42'], since: new \DateTimeImmutable('-7 days'));
$page = $reader->find($criteria, limit: 20);

while (true) {
    foreach ($page->entries as $entry) { /* Entry */ }
    if (!$page->hasMore()) {
        break;
    }
    $page = $reader->find($criteria, 20, $page->nextCursor);
}

// history of an object, or of an audit root
$reader->find(new EntryCriteria(entities: [Post::class], objectId: '42', types: ['update']));
$reader->find(new EntryCriteria(rootClass: Author::class, rootId: '1', rootPaths: ['post.author']));

// who, how and what (auditor 5.2)
$reader->find(new EntryCriteria(origins: ['console', 'messenger']));       // changes made by commands and workers
$reader->find(new EntryCriteria(anonymous: true));                         // changes made without user
$reader->find(new EntryCriteria(impersonatorId: '1'));                     // changes made while user 1 impersonated someone
$reader->find(new EntryCriteria(entities: [Order::class], fieldValues: [
    new FieldValue('status', 'cancelled'),                                 // changed to "cancelled"
    new FieldValue('total', 0, ValueSide::Old),                            // from 0
]));
$reader->find(new EntryCriteria(extraData: ['route' => 'app_order_cancel']));
```

The `Reader` also implements `DH\Auditor\Reader\AuditStatisticsInterface`, with the same criteria:

```php
<?php

use DH\Auditor\Reader\EntryCriteria;

$count = $reader->count(new EntryCriteria(since: new \DateTimeImmutable('-30 days')));
$count->entries;                       // number of entries
$count->actions;                       // number of actions (transactions), each counted once
$count->entities[Post::class];         // ['entries' => …, 'actions' => …]

$reader->countActionsByDay(new EntryCriteria(entities: [Post::class])); // ['2026-12-01' => 4, …]
```

- A page is extended past `limit` to keep its last transaction whole.
- Without `entities`, the entities the current user cannot read are skipped, in the history of a root too; naming one
  throws `AccessDeniedException`. The read scope applies to every audit table read.
- The audit tables read must be migrated to schema v2 (`audit:schema:migrate`), otherwise `find()` throws an
  `InvalidArgumentException`; during the migration, `transactionId` also finds the rows not converted yet. The
  history of a root reads the table of the root (without `rootPaths`) and those of the entities with roots only.
- `since` is inclusive and `until` exclusive, compared to the microsecond in the auditor timezone. `changedFields`,
  `impersonated` / `impersonatorId`, `fieldValues` and `extraData` need a platform with JSON search, like
  `ChangedFieldFilter`, `ImpersonatorFilter`, `FieldValueFilter` and `JsonFilter` on which they rest; `origins` rests on
  `BlameOriginFilter`, `anonymous` on a `NullFilter` of `blame_id`.
- A `FieldValue` compares the old or new value recorded in the diff as text, as JSON writes it (`42` and `"42"` match
  the number and the string, `true` the boolean and `1`): the raw value of a `#[DiffLabel]` field, the id of a to-one
  association. A `#[Mask]` field only matches its masked value. Several criteria must all match.
- `count()` counts an action that wrote in the audit tables of several entities once (twice when these tables are on
  two connections), and once for each of these entities in `entities`. `countActionsByDay()` gives the days as
  stored, in the auditor timezone; an action whose entries span midnight counts on each of its days.
- An entity of a single table inheritance hierarchy reads its own entries only. With a root, `entities` narrows the
  entities read (the root's own included), as the `include` option of `createRootQuery()`.

## 🔍 Filtering Examples

### Filter by Entity ID

```php
// Single ID
$query = $reader->createQuery(Post::class, ['object_id' => 42]);

// Multiple IDs
$query = $reader->createQuery(Post::class, ['object_id' => [1, 2, 3]]);
```

### Filter by Action Type

```php
// Single type
$query = $reader->createQuery(Post::class, ['type' => 'update']);

// Multiple types
$query = $reader->createQuery(Post::class, ['type' => ['insert', 'update']]);
```

### Filter by User

```php
$query = $reader->createQuery(Post::class, ['blame_id' => 'user-123']);
```

### Filter by Transaction ID

```php
$query = $reader->createQuery(Post::class, ['transaction_id' => '01HXYZ1234567890ABCDEFGHIJ']);
```

### Advanced Filtering

For advanced filtering not covered by the `createQuery` options, add filters directly on the `Query` object:

```php
<?php

use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

$query = $reader->createQuery(Post::class);

// Filter by date range
$query->addFilter(new DateRangeFilter(
    Query::CREATED_AT,
    new \DateTimeImmutable('2024-01-01'),
    new \DateTimeImmutable('2024-12-31')
));

$entries = $query->execute();
```

See [Filters Reference](filters.md) for all available filters.

## 📦 Working with Entries

`Entry` objects use virtual properties (not getter methods):

```php
foreach ($entries as $entry) {
    $entry->id;               // int - audit entry ID
    $entry->type;             // string - 'insert', 'update', 'remove', 'associate', 'dissociate'
    $entry->objectId;         // string - entity primary key
    $entry->transactionId;    // string|null - ULID
    $entry->extraData;        // array|null - already decoded from JSON
    $entry->userId;           // int|string|null - blame_id
    $entry->username;         // string|null - from blame JSON
    $entry->userFqdn;         // string|null - from blame JSON
    $entry->userFirewall;     // string|null - from blame JSON
    $entry->ip;               // string|null - from blame JSON
    $entry->createdAt;        // \DateTimeImmutable
}
```

> [!IMPORTANT]
> `$entry->extraData` is **already decoded**: it returns `?array`, not a JSON string. Do not call `json_decode()`
> on it. Read the diffs with `$entry->getDiffs()`.

See [Entry Reference](entry.md) for a complete description.

## 🔐 Access Control

`Reader::createQuery()` automatically checks the role checker before returning the query:

```php
use DH\Auditor\Exception\AccessDeniedException;

try {
    $query = $reader->createQuery(App\Entity\Payment::class);
} catch (AccessDeniedException $e) {
    // Current user does not have permission to view Payment audits
}
```

---

## Next Steps

- 🔧 [Filters Reference](filters.md)
- 🌳 [Histories](history.md): the history of a root across tables, last change of each field
- 📦 [Entry Reference](entry.md)
- 💡 [Extra Data](../extra-data.md)
