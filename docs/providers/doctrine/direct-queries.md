---
description: "UPDATE and DELETE statements run outside of a flush (DQL, DBAL, raw SQL) on the tables of the audited entities: how the provider reports or audits them, the direct_queries options, their limits and their measured cost."
---

# Direct queries

> **Report or audit the `UPDATE` and `DELETE` statements that change audited entities behind the back of the unit of work**

The provider audits what the unit of work of Doctrine sees: the entities changed, persisted and removed before a
`flush()`. A statement that changes their rows without the unit of work is not audited:

```php
// DQL
$entityManager->createQuery('UPDATE App\Entity\Post p SET p.published = false WHERE p.author = :author')
    ->setParameter('author', $author)
    ->execute();

// the query builder of DBAL, or SQL run on the connection
$connection->executeStatement('DELETE FROM post WHERE created_at < ?', [$date]);
```

These are **direct queries**. With the `direct_queries` option, the DBAL middleware of the provider, which already
sees every statement of the connection, looks for them, and reports each one or audits the rows it changes.

## ⚙️ The `direct_queries` option

| Value                | What is done with a direct query on the table of an audited entity |
|----------------------|--------------------------------------------------------------------|
| `'ignore'` (default) | nothing: the statements are not looked at                          |
| `'warn'`             | a `warning` is logged once the statement has run, when it changed rows |
| `'audit'`            | each row it changes gets an entry, as if a flush had changed it    |

```php
use DH\Auditor\Provider\Doctrine\Configuration;

$configuration = new Configuration([
    'direct_queries' => 'audit',
    'direct_queries_max_rows' => 1000,          // default
    'direct_queries_unsupported' => 'throw',    // default; 'log' runs such a statement without audit
]);
```

| Option                       | Default   | Used with `'audit'`                                                                                          |
|------------------------------|-----------|--------------------------------------------------------------------------------------------------------------|
| `direct_queries_max_rows`    | `1000`    | rows a statement may change; above, the statement [cannot be audited](#-statements-that-cannot-be-audited)    |
| `direct_queries_unsupported` | `'throw'` | `'throw'`: a statement that cannot be audited is refused before it runs; `'log'`: it runs without audit and a `warning` is logged when it changed rows |

The `AuditorMiddleware` must be configured on the connection (it already must be for anything to be audited), and the
connection must be the one of an auditing entity manager.

### 🎯 Per entity

An entity can set its own mode, whatever the option of the provider: its `direct_queries` option, or the
`directQueries` argument of `#[Auditable]` (auditor 5.4). The configured option takes precedence over the attribute;
`null` (the default of both) leaves the choice to the provider option. Auditing the direct queries of one entity
only, the one that a bulk statement changes, costs nothing to the others:

```php
#[Auditable(directQueries: 'audit')]
class Price {}
```

```php
$configuration = new Configuration([
    'direct_queries' => 'ignore',      // the default
    'entities' => [
        Price::class => ['direct_queries' => 'audit'],
        Stat::class => ['direct_queries' => 'ignore'],   // with 'audit' or 'warn' for the provider
    ],
]);
```

- **A table shared by several entities** (a single table inheritance) takes the strongest mode of its audited entities
  (`'audit'`, then `'warn'`, then `'ignore'`): a statement on the table is audited when one of them is.
- **A statement on several tables** (refused, see [below](#-statements-that-cannot-be-audited)) is looked at for the
  first of its tables whose entities do not ignore it.
- **`direct_queries_max_rows` and `direct_queries_unsupported`** stay options of the provider.
- **With `'ignore'` for the provider**, the middleware looks at the first statement that may write (an `UPDATE`,
  `DELETE`, `TRUNCATE` or `WITH` on the connection), which reads the options of the entities; when none sets another
  mode, it stops looking at anything. An invalid value throws then (`InvalidArgumentException`), and when the
  attribute is read for `#[Auditable]`. Once the middleware has stopped looking, an option set at runtime
  (`setEntities()`) is seen only when the provider is built again (registered again, as in the next request of a
  container).

## 📣 The warning

The warning goes to the logger of the provider (`DoctrineProvider::setLogger()`, the `auditor` channel in a Symfony
application), once the statement has run, and only when it changed rows:

```
A direct {type} statement on "{table}" changed rows of {entities} outside of a flush: its changes are not audited.
```

| Context key | Value                                                                                 |
|-------------|---------------------------------------------------------------------------------------|
| `type`      | `UPDATE` or `DELETE` (a `TRUNCATE` is a `DELETE`)                                     |
| `table`     | the table written to, lowercase, without quotes (with its schema when written so)     |
| `entities`  | the audited entities stored in that table, comma-separated (subclasses of a single table inheritance included) |
| `rows`      | the number of rows the statement changed, as the database tells it; `null` for a `TRUNCATE`, which does not tell it (always reported) |
| `sql`       | the statement, with `?` for its literals (strings, numbers) and without its comments; the values bound to it are not logged |

Nothing is logged for a statement that changed no row, nor for a statement that failed. The number of rows is the
database's: MySQL and MariaDB count the rows whose values changed (an `UPDATE` that writes the same values counts 0,
and is not reported), PostgreSQL and SQLite the rows the condition selected.

Use it to find the code that changes audited data without the unit of work, before deciding whether to rewrite it
with `persist()` and `flush()`, to audit it (`'audit'`), or to accept that it is not audited.

## 📝 Auditing the changes

With `'audit'`, a direct query on the table of an audited entity runs in four steps:

1. the rows it is about to change are read, with its own condition (`SELECT … WHERE <its WHERE> FOR UPDATE`, with its
   `ORDER BY` and `LIMIT` on MySQL, MariaDB and SQLite), and locked until the end of the transaction (no `FOR UPDATE` on
   SQLite, which locks the whole database for writing);
2. the statement runs;
3. for an `UPDATE`, the rows are read again by identifier (500 per statement, `FOR UPDATE` too: under
   `REPEATABLE READ`, a plain read would give the snapshot of the transaction, older than the first read); for a `DELETE` that removed fewer rows
   than were read (`DELETE IGNORE`, a trigger that keeps a row) or whose count is not told (`RETURNING` on SQLite),
   too: the rows still there get no entry;
4. each row changed gives an `update` (the columns whose value changed) or a `remove` entry, written with the entries
   of the flushes when the database transaction is committed.

When the database says that the statement changed more rows than were read (rows started matching its condition in
between, see [the limits](#-limits-of-the-audit)), its changes cannot be described: with
`direct_queries_unsupported: 'throw'`, an `UnauditableQueryException` is thrown once it has run, and its transaction
is rolled back (its own one) or marked rollback-only (that of the application; not for a statement of an `onFlush`
listener outside of a transaction, see the limits); with `'log'`, it runs without any entry, and the warning gives the
reason.

The entries are those a flush would write: same diff format, labels (`entity_label_resolver`, `__toString()`,
`#[DiffLabel]`), masks, ignored and allowlisted properties, roots, `full_snapshot_on_remove`, blame and blame context,
`extra_data`, integrity chain and `batch_size`. They are marked in their diffs:

```json
{"source": {"id": 1, "class": "App\\Entity\\Post", "label": "New title", "table": "post"},
 "changes": {"title": {"old": "Old title", "new": "New title"}},
 "direct": true}
```

`Entry::isDirect()` (auditor 5.4) tells them apart, as `Entry::isSnapshot()` tells the snapshots.

**Transactions.** A statement run outside of a transaction runs in one, opened and committed around it, so that its
changes are never committed without their entries (except one run by an `onFlush` listener, see the limits below). Inside a transaction, its entries share the transaction id of the
flushes of that transaction, and are dropped if the transaction, or a savepoint created before the statement, is
rolled back. If the statement ran but its changes could not be recorded (a `root_resolver` that throws, a read that
fails), the exception is thrown and the transaction is marked rollback-only: its `commit()` fails
(`CommitFailedRollbackOnly`), so the statement is never committed without its entries. As in DBAL, rolling back a
savepoint does not clear that mark: only the rollback of the whole transaction does.

**The objects described.** The code of the flush describes objects: each row is turned into a new object of its
entity (the class its discriminator names in a single table inheritance), never managed by the entity manager, filled
with the columns of the row converted by the types of the mapping. Its owning to-one associations are references of
the entity manager (a label read through them loads the target), its to-many associations are empty collections, and
its properties without mapping keep their default. A label resolver, a `__toString()` or a root resolver that reads a
collection or an unmapped property sees that. The roots are resolved when the statement runs, with the former target
of a changed association (as a flush does at `onFlush`); the labels when the transaction is committed: a target
deleted in between (by another direct `DELETE` of the transaction) cannot be loaded, and its label falls back to
`__toString()`, then to `Class#id` (a `__toString()` that reads it is caught too).

## 🚫 Statements that cannot be audited

These statements are refused before they run (`UnauditableQueryException`, nothing is written) with
`direct_queries_unsupported: 'throw'`, or run without audit with `'log'`. The `warning` then comes once the statement
has run, when it changed rows (as for `'warn'`, with the same `rows` key), and gives the reason:

```
A direct {type} statement on "{table}" changed rows of {entities} outside of a flush and could not be audited ({reason}): it ran without audit.
```

The statements concerned:

- a statement that changes more than `direct_queries_max_rows` rows (counted by the first read, limited to that
  number plus one);
- a statement on the tables of a class table inheritance (`JOINED`), whose rows span several tables (a DQL `UPDATE` or
  `DELETE` of such an entity is one of them: the ORM runs it through a temporary table);
- a statement on an entity with a composite identifier, or whose identifier is an association (derived identity);
- an `UPDATE` that changes the identifier or the discriminator of the rows;
- the statements that are not read further: several tables (MySQL multi-table `UPDATE` and `DELETE`), `UPDATE … FROM`,
  `DELETE … USING`, a CTE (`WITH …`), several statements in one string, `TRUNCATE`, a row assignment
  (`SET (a, b) = …`), a table name that cannot be read;
- the statements whose rows differ from those its condition reads: `UPDATE ONLY` and `DELETE FROM ONLY` (PostgreSQL:
  the read would include the rows of the inheriting tables), `UPDATE OR REPLACE` (SQLite: it deletes the rows its
  changes conflict with) and `UPDATE OR FAIL` (SQLite: it keeps the changes made before an error);
- on SQLite, a statement with a `RETURNING` clause outside of a transaction: SQLite cannot commit the transaction it
  would run in while its rows are left to read. Run it inside a transaction;
- a statement that changed more rows than were read (see [auditing the changes](#-auditing-the-changes)): refused once
  it has run.

To run such a statement on purpose, disable auditing for its entities first
(`$provider->getConfiguration()->disableAuditFor(Post::class)`, or `Auditor::disableAuditing()`), and enable it back
afterwards.

## 📡 The `DirectQueryEvent`

Once a statement has run, with `'warn'` or `'audit'`, a `DirectQueryEvent` is dispatched on the event dispatcher of
the auditor: what became of it. The profiler panel of auditor-bundle reads it to tell the direct queries audited
from the others; an application can listen to it to count them, or to send them to its monitoring.

```php
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Doctrine\Auditing\DirectQuery\DirectQueryOutcome;

$auditor->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event): void {
    if (DirectQueryOutcome::Audited !== $event->outcome) {
        // $event->table, $event->entities, $event->reason, $event->sql (with its literals)
    }
});
```

| Property | |
|---|---|
| `connection` | the DBAL connection that ran it |
| `sql` | the statement as run, **with its literals**: do not log it as is where they may be secrets |
| `table`, `entities` | the audited table it writes to, and the audited entities stored there |
| `outcome` | `Reported` (`'warn'`: a warning was logged), `Audited` (`'audit'`: its changes are recorded), `NotAudited` (`'audit'` with `direct_queries_unsupported: 'log'`: it ran without audit) |
| `reason` | why it could not be audited, with `NotAudited` |
| `changes` | with `Audited`: the number of rows whose changes are recorded, one entry each (0 for a statement that changes nothing) |

- `Audited` tells that the changes are recorded, not that the entries are written: they are written when the
  transaction is committed, and not at all when it is rolled back.
- A statement that fails, or that is refused (`'throw'`), dispatches no event.
- The event is dispatched after the statement ran, inside the transaction of the application when there is one
  (after the commit of its own transaction otherwise): a listener that throws makes the call fail for the
  application, but does not undo the statement.

## 🔎 What is reported

A statement is reported when all of these hold:

1. it is an `UPDATE`, a `DELETE` or a `TRUNCATE`, or a statement starting with a CTE (`WITH …`) that holds an `UPDATE`
   or a `DELETE`;
2. it is run through the DBAL connection of an auditing entity manager (`executeStatement()`, `executeQuery()`,
   a prepared statement, a DQL `UPDATE` or `DELETE` query, the query builder of DBAL);
3. it writes to the table of an audited entity: the table of the entity, the table of its root for a single table
   inheritance, or any table of the hierarchy for a class table inheritance (`JOINED`). For a statement that writes to
   several tables (a MySQL multi-table `UPDATE` or `DELETE`, several statements in one string, a CTE), every table it
   mentions counts;
4. it is not run by a `flush()` for changes the unit of work audits;
5. auditing is enabled, for the provider and for one of the entities stored in the table (`isAudited()`).

A table named with its schema (`main.post` on SQLite, `public.post` on PostgreSQL, `database.post` on MySQL) is the
table of an entity mapped without schema when that schema is the one of the connection: `current_schema()` on
PostgreSQL (the first schema of the search path that exists: a table found in a later one, named with its schema, is
not recognized), `DATABASE()` on MySQL and MariaDB, read at the first such statement of the connection and kept until
`$provider->reset()` (a `USE` or a `SET search_path` run later is not seen).

A statement run by a flush is told apart by the call stack: the entity persisters of the ORM (namespace
`Doctrine\ORM\Persisters\Entity`) run the `UPDATE` of the changed entities and the `DELETE` of the removed ones, which
the unit of work audits, and `ManyToManyPersister` the statements on the join tables. A DQL query never runs there.

One statement of a flush is reported: the `DELETE … WHERE <foreign key> = ?` that the ORM runs when a collection with
`orphanRemoval` is replaced by another one (`$bundle->setItems(new ArrayCollection())`). It deletes the elements of the
former collection without removing them from the unit of work, so they get no `remove` entry: it is a direct query.

## ⚠️ Limits of the detection

- **Statements not run through the connection are not seen**: SQL run on another connection (one without the
  middleware, or of an entity manager that does not audit), by a database client, a stored procedure (`CALL`), a
  trigger, or a foreign key `ON DELETE CASCADE` / `ON UPDATE CASCADE`.
- **`INSERT` statements are not looked at**, nor `REPLACE`, upserts (`INSERT … ON DUPLICATE KEY UPDATE`,
  `INSERT … ON CONFLICT`) and `MERGE`.
- **The join tables of many-to-many associations are not watched**: a direct statement on them is not reported.
- **DQL run during a flush is reported**: a listener that runs a DQL `UPDATE` in `onFlush` or `postFlush` (Gedmo
  Sortable and Tree do) is not a persister of the ORM, so its statements are direct queries.
- **The tables are recognized by their name**: through a view, a synonym or a name built at run time by the database
  (dynamic SQL), a statement is not recognized. A quoted name containing a dot is not supported.
- **The statement is not parsed by a SQL parser**: it is cut into tokens (words, quoted names, string literals,
  comments, parameters), which is enough to find the table and the clauses of the statements of DQL and of most
  statements written by hand, on MySQL, MariaDB, PostgreSQL and SQLite. A statement too unusual to be read is
  reported with every table it mentions.
- **The warning comes after the statement**: a statement that fails, or changes no row, is not reported, and the
  warning is not logged when the process stops during the statement. The number of rows is the database's (see
  [the warning](#-the-warning)).
- **Doctrine Migrations and the purgers of Doctrine Fixtures** run their statements on the same connection: a
  migration that updates an audited table, or a purge of the database (`DELETE FROM` each table), is reported; with
  `'audit'`, it is audited, or refused when it changes more than `direct_queries_max_rows` rows (a purge of a large
  table, a `TRUNCATE`). Disable auditing around them, or use `'log'`.
- **Several entity managers on one connection**: the table is told under the entity manager registered first.

## ⚠️ Limits of the audit

- **Rows changed by another transaction between the read and the statement.** The rows read first are locked
  (`FOR UPDATE`), but a row that starts matching the condition in between (inserted, or changed, by a transaction
  committed meanwhile) can be changed by the statement: under `READ COMMITTED` (the default of PostgreSQL), the
  statement sees it, the read did not. The statement then changed more rows than were read (the rows read are locked:
  none can stop matching), and it is refused once it has run (see [auditing the changes](#-auditing-the-changes)).
  MySQL and MariaDB under `REPEATABLE READ` lock the ranges read (next-key locks) when the condition uses an index.
  SQLite allows one writer at a time, but the first read does not take the write lock. SQL Server is not locked at all
  (no `FOR UPDATE`). The count is the database's: MySQL and MariaDB count the rows an `UPDATE` changed, which can only
  be fewer than those it matched. MariaDB 11.6+ (`innodb_snapshot_isolation=ON`) refuses the read of a row changed
  since the snapshot of a `REPEATABLE READ` transaction (error 1020, the statement would be refused as well).
- **An `ORDER BY … LIMIT` without a total order** (MySQL, MariaDB, SQLite) may select other rows in the read than in
  the statement: order by a unique column.
- **Changes made by the database itself** are not seen: triggers (a row a trigger keeps from a `DELETE` is read again,
  and gets no entry), `ON UPDATE CURRENT_TIMESTAMP` columns (they are
  read again for an `UPDATE`, so a changed value does show, but as a change of the statement), foreign keys
  `ON DELETE CASCADE` / `ON UPDATE CASCADE` on the rows of other tables.
- **A replaced collection with `orphanRemoval`** whose elements are also removed explicitly in the same flush gets
  two `remove` entries for those elements: one from the unit of work, one from the `DELETE` of the collection.
- **A statement run by an `onFlush` listener outside of a transaction** runs before the flush opens its own: its
  changes join the entries of that flush (same transaction id), written when the flush's transaction is committed. The
  statement itself is committed at once (autocommit), so its entries are lost if the flush then fails, its rows are
  not locked between the read and the statement, and a statement refused once it has run (more rows changed than were
  read) stays committed without entry. Run it inside a transaction (`wrapInTransaction()` around the flush) to keep
  them together.
- **Values compared as read**: a column whose value is written again unchanged gives no entry, a column whose stored
  form changes without its PHP value changing (trailing spaces of a `CHAR`, a float rounded by the database) gives one.
- **One `SELECT` per to-one target to label**, as for a flush: a target not loaded in the entity manager is read when
  its label is needed (`entity_label_resolver`, `__toString()`).
- **Memory**: the rows read (two copies for an `UPDATE`) and their objects are kept until the statement is described,
  which is what `direct_queries_max_rows` bounds.

## ⏱️ Cost

With `'ignore'` (the default) for the provider and every entity, only the first statement that may write is looked
at (the options of the entities are read then), and nothing afterwards. Otherwise, even when a single entity sets
another mode, every statement of the connection pays the first two steps below, and every direct query the third:

- every statement prepared or run on the connection costs a test of its first letter (after its comments);
- an `UPDATE` or a `DELETE` costs a look at the call stack (30 frames at most), which tells the statements of a
  flush; nothing more is done for them;
- a direct query is cut into tokens (once per SQL string, the last 100 are kept), then its table is looked up among
  the tables of the audited entities, computed once per connection and set of audited entities;
- with `'audit'`, a direct query on an audited table costs one `SELECT` (two for an `UPDATE`), plus the entries, as
  for a flush.

Measured with `benchmarks/DirectQueryBench.php` (`composer bench:direct-queries`), 500 posts, `batch_size: 'auto'`,
PHP 8.4, median of 5 iterations, in a cloud container (MySQL 8.4 and PostgreSQL 17 in Docker on the same host, a noisy
machine: ±10 to 20 %):

| Scenario (500 rows)                              | Mode     | SQLite (memory) | MySQL 8.4 | PostgreSQL 17 |
|--------------------------------------------------|----------|----------------:|----------:|--------------:|
| one DQL `UPDATE` of the 500 posts                | `ignore` |          10.9 ms |   14.0 ms |       11.6 ms |
|                                                  | `warn`   |          10.8 ms |   13.4 ms |       11.3 ms |
|                                                  | `audit`  |          26.9 ms |   59.8 ms |       55.5 ms |
| one DQL `DELETE` of the 500 posts                | `ignore` |           7.6 ms |   12.3 ms |       34.9 ms |
|                                                  | `warn`   |           7.7 ms |   12.2 ms |       33.8 ms |
|                                                  | `audit`  |          20.9 ms |   43.1 ms |       76.0 ms |
| 500 single-row `UPDATE` statements, one transaction | `ignore` |        2.2 ms |   90.4 ms |       93.8 ms |
|                                                  | `warn`   |           5.7 ms |  106.4 ms |      137.9 ms |
|                                                  | `audit`  |          74.7 ms |  359.9 ms |      489.7 ms |
| a flush of the 500 posts changed                 | `ignore` |          21.5 ms |  119.1 ms |      143.3 ms |
|                                                  | `warn`   |          23.6 ms |  137.2 ms |      142.2 ms |
|                                                  | `audit`  |          22.6 ms |  133.4 ms |      168.5 ms |

- **Auditing a bulk statement** costs about 0.03 ms per row on SQLite and 0.1 ms per row on MySQL and PostgreSQL:
  the two reads and the multi-row `INSERT` of the entries. With `batch_size: 0` (one `INSERT` per entry), the same
  `UPDATE` took 154 ms on MySQL and 206 ms on PostgreSQL.
- **A single-row statement** costs 0.15 ms more on SQLite, 0.5 to 0.8 ms more on MySQL and PostgreSQL: three round
  trips to the database (two reads, one `INSERT`) instead of one.
- **`'warn'`** costs about 6 µs per statement on SQLite; on the servers, the differences are within the noise.
- **The flushes** are not slower within the noise of these runs: their statements cost a look at the call stack each.
