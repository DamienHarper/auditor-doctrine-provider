---
description: "UPDATE and DELETE statements run outside of a flush (DQL, DBAL, raw SQL) on the tables of the audited entities: how the provider tells them apart, the direct_queries option, its limits and its cost."
---

# Direct queries

> **Know when an `UPDATE` or a `DELETE` changes audited entities behind the back of the unit of work**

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
sees every statement of the connection, looks for them and reports each one.

## ⚙️ The `direct_queries` option

| Value                | What is done with a direct query on the table of an audited entity |
|----------------------|--------------------------------------------------------------------|
| `'ignore'` (default) | nothing: the statements are not looked at                          |
| `'warn'`             | a `warning` is logged before the statement runs                    |

```php
use DH\Auditor\Provider\Doctrine\Configuration;

$configuration = new Configuration([
    'direct_queries' => 'warn',
]);
```

The `AuditorMiddleware` must be configured on the connection (it already must be for anything to be audited), and the
connection must be the one of an auditing entity manager.

## 📣 The warning

The warning goes to the logger of the provider (`DoctrineProvider::setLogger()`, the `auditor` channel in a Symfony
application), before the statement runs:

```
A direct {type} statement on "{table}" changes {entities} outside of a flush: its changes are not audited.
```

| Context key | Value                                                                                 |
|-------------|---------------------------------------------------------------------------------------|
| `type`      | `UPDATE` or `DELETE` (a `TRUNCATE` is a `DELETE`)                                     |
| `table`     | the table written to, lowercase, without quotes (with its schema when written so)     |
| `entities`  | the audited entities stored in that table, comma-separated (subclasses of a single table inheritance included) |
| `sql`       | the statement, with `?` for its literals (strings, numbers) and without its comments; the values bound to it are not logged |

Use it to find the code that changes audited data without the unit of work, before deciding whether to rewrite it
with `persist()` and `flush()`, or to accept that it is not audited.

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

A statement run by a flush is told apart by the call stack: the entity persisters of the ORM (namespace
`Doctrine\ORM\Persisters\Entity`) run the `UPDATE` of the changed entities and the `DELETE` of the removed ones, which
the unit of work audits, and `ManyToManyPersister` the statements on the join tables. A DQL query never runs there.

One statement of a flush is reported: the `DELETE … WHERE <foreign key> = ?` that the ORM runs when a collection with
`orphanRemoval` is replaced by another one (`$bundle->setItems(new ArrayCollection())`). It deletes the elements of the
former collection without removing them from the unit of work, so they get no `remove` entry: it is a direct query.

## ⚠️ Limits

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
- **The warning comes before the statement runs**: it is logged even when the statement fails or changes no row, and
  it does not say how many rows changed.
- **Doctrine Migrations and the purgers of Doctrine Fixtures** run their statements on the same connection: a
  migration that updates an audited table, or a purge of the database (`DELETE FROM` each table), is reported.
- **Several entity managers on one connection**: the table is told under the entity manager registered first.

## ⏱️ Cost

With `'ignore'` (the default), nothing is looked at. Otherwise:

- every statement prepared or run on the connection costs a test of its first letter (after its comments);
- an `UPDATE` or a `DELETE` costs a look at the call stack (30 frames at most), which tells the statements of a
  flush; nothing more is done for them;
- a direct query is cut into tokens, then its table is looked up among the tables of the audited entities, computed
  once per connection and set of audited entities.
