---
description: Upgrade guides between major versions of auditor-doctrine-provider, the support status of the 1.x and 2.x lines, and the general upgrade procedure.
---

# Upgrade Guide

> **Navigate between major versions of auditor-doctrine-provider**

This section contains the upgrade guides between versions.

## 📚 Upgrade Guides

- ⬆️ [Upgrading to 2.0](v2.md) - From 1.x to 2.0
- ⬆️ Upgrading to 2.1 - From 2.0 to 2.1, below
- ⬆️ Upgrading to 2.2 - From 2.1 to 2.2, below
- ⬆️ Upgrading to 2.3 - From 2.2 to 2.3, below
- ⬆️ Upgrading to 2.4 - From 2.3 to 2.4, below
- ⬆️ [From auditor 3.x on Symfony 7.4](v2.md) - From 3.x directly to 2.4 or later, see its prerequisites

## ⬆️ Upgrading to 2.1

2.1 needs `damienharper/auditor` 5.1 and no schema change: update the packages, then check the points below.

### Behaviour changes

- **Ignored association fields**: an association field listed in `ignored_columns` (global, per entity,
  `#[Ignore]`, `ignored_columns_resolver`) no longer writes associate and dissociate entries, including on the inverse
  side of a bidirectional association.
- **`audit:export`**: the CSV follows RFC 4180 (a backslash is no longer an escape character), `--from` and `--to` are
  read in the auditor timezone and `--from` after `--to` is refused, the entities the user cannot read are left out
  with a warning instead of stopping the export, and the messages go to stderr (see
  [Console Commands](../providers/doctrine/schema.md#console-commands)).
- **`DateRangeFilter`**: the bounds are compared to the microsecond, so a `to` bound of `23:59:59` takes the whole last
  second (see [DateRangeFilter](../querying/filters.md#-daterangefilter)).
- **Read scope**: the filters added by the `read_scope` callable are ANDed apart from the filters of the query (a
  `SimpleFilter` of the scope is no longer merged with one of the query on the same column), and kept by
  `Query::resetQueryPart('filters')` (see [Read scope](../querying/history.md#-read-scope)).
- **`enableAuditFor()` / `disableAuditFor()`** called before the provider has loaded the attributes are applied once
  they are loaded, instead of being lost (see
  [Configuration](../providers/doctrine/configuration.md)).
- **`JsonFilter`**: the path is bound as a parameter and the value at the path is compared as text, the same way on
  every platform: numbers now match on PostgreSQL, booleans on SQLite, a JSON `null` only matches `IS NULL`. A column
  that is not an identifier and a path with brackets (`items[0]`), double quotes or backslashes throw an
  `InvalidArgumentException`. The LIKE fallback (databases without JSON support) escapes its patterns. See
  [JsonFilter](../querying/filters.md#-jsonfilter).

### Deprecations

Each triggers an `E_USER_DEPRECATED` and will throw or be removed in 3.0:

- A viewer page size below 1 (`viewer.page_size`, `setViewerPageSize()`).
- A `null` value, a `null` item of `IN` / `NOT IN` and an empty list given to `JsonFilter`: use `IS NULL` or
  `IS NOT NULL`.
- `JsonPlatformHelper::buildJsonExtractSql()` and `JsonPlatformHelper::buildFallbackLikePattern()`: use `JsonFilter`.

### New

`Reader` implements the core read contract `DH\Auditor\Reader\AuditReaderInterface` (see
[Querying](../querying/index.md)).

## ⬆️ Upgrading to 2.2

2.2 needs `damienharper/auditor` 5.2 and no schema change: update the packages, then check the points below.

### Behaviour changes

- **`batch_size` defaults to `'auto'`** (it was `0`): the audit entries of a database transaction are written with
  multi-row `INSERT` statements, by 500, unless a `LifecycleEvent` listener runs after the auditor's subscriber or a
  storage provider is registered after this one; they are then written one by one, as before. A listener that runs
  before the subscriber (any priority above `AuditEventSubscriber::PRIORITY`, the default `0` included) no longer finds
  the `id` in the payload: give it a lower priority, or set `batch_size` to `0` (see
  [Batch INSERT](../providers/doctrine/configuration.md#-batch-insert)).
- **`Query::iterate()`** reads the rows by batches of 1,000 instead of one statement when the order ends with the id
  (the default order does), on SQLite, MySQL, MariaDB and PostgreSQL: rows written while the iteration runs can be read
  too; run it in a `REPEATABLE READ` transaction for a fixed view (see
  [Executing a Query](../querying/index.md#-executing-a-query)).
- **`ReaderInterface`** extends the core `AuditStatisticsInterface`: a class that implements it must add `count()` and
  `countActionsByDay()` (the `Reader` does).

### New

- `Query::transactionsAfter()` reads the page of transactions after a `TransactionSummary`, at the cost of the page
  instead of the offset (see [Pages of transactions](../querying/index.md#pages-of-transactions)).
- `Reader::find()` reads the criteria of auditor 5.2: `origins`, `anonymous`, `impersonated` / `impersonatorId`,
  `fieldValues` and `extraData`; `Reader::count()` and `Reader::countActionsByDay()` count the entries and the actions
  with the same criteria (see [Provider-agnostic reading](../querying/index.md#-provider-agnostic-reading-find)).
- `FieldValueFilter` keeps the entries that changed a field from or to a value (see
  [FieldValueFilter](../querying/filters.md#-fieldvaluefilter)).

## ⬆️ Upgrading to 2.3

2.3 needs `damienharper/auditor` 5.3. The schema only changes when [integrity](../providers/doctrine/integrity.md) is
turned on (it is off by default): then run `audit:schema:update`, which adds the hash columns to the chained audit
tables and creates the tables of the chain heads, the checkpoints and the verification records.

### New

- Verifiable integrity: hash chain per audit table, signed checkpoints, `audit:verify`, `audit:checkpoint`,
  `audit:integrity:keygen` and `audit:integrity:adopt` (see [Integrity](../providers/doctrine/integrity.md)).
  `audit:verify` stores a verification record per table: run it with `--no-record` on a host that has the verify keys
  only, or with a read-only database user, where storing it fails the command.
- `Reader` implements the core `IntegrityStatusReaderInterface`: the integrity status of each chained table, as the
  last verification record left it (see [Verification records](../providers/doctrine/integrity.md#-verification-records)).

### Before turning integrity on

- **Isolation level**: PostgreSQL needs `READ COMMITTED` (its default), MariaDB 11.6 and later `READ COMMITTED` or
  `innodb_snapshot_isolation=OFF` (see [Isolation level](../providers/doctrine/integrity.md#isolation-level)).
- **`created_at`** is stored to the second for the chained tables.
- **ext-sodium** is needed to sign and verify.

## ⬆️ Upgrading to 2.4

2.4 needs `damienharper/auditor` 5.4 and no schema change.

- **Symfony 7.4 (LTS)** is supported.
- **Migration from auditor 3.x**: `audit:schema:migrate` converts its tables directly, which have no `extra_data` column.
- **Attributes of a previous version**: `audit:schema:migrate` refuses to start while an entity still has the ones of
  auditor 3.x or of 1.x, which PHP ignores, and `audit:schema:update` warns about them. If the warning appears after this
  update, the entities it names are not audited as you expect: see
  [`audit:schema:migrate`](../commands.md#before-it-migrates).
- `blame_origin` and `BlameOriginFilter` take `BlameOrigin::Agent`: the changes made by the tools of AI agents, written
  in a `BlameContext::agent()` context.
- `Reverter` and the `audit:revert` command revert whole actions (see
  [Reverting an action](../providers/doctrine/revert.md)).
- **Direct queries**: the `direct_queries` option reports (`'warn'`) or audits (`'audit'`) the `UPDATE`, `DELETE` and
  `INSERT` statements run outside of a flush, for every entity or entity by entity (`#[Auditable(directQueries:)]`). The
  default, `'ignore'`, changes nothing. With `'audit'`, a statement that cannot be audited is refused, unless
  `direct_queries_unsupported` is `'log'` (see [Direct queries](../providers/doctrine/direct-queries.md)).
- **Collections with `orphanRemoval`**: when such a collection of an audited entity is replaced by another one, the
  elements that the ORM deletes now get their `remove` entries, which were missing, whatever `direct_queries` says. It
  costs one `SELECT` per collection replaced, and has [limits](../providers/doctrine/direct-queries.md#-collections-replaced-with-orphanremoval).
- The entries of a transaction tell the identifier of an entity that the same transaction deletes, by this flush or a later
  one, when that identifier is generated by the database: it was `null` in the entries that refer to the entity, and in
  the ones of the entity itself (`object_id` was empty) when several flushes shared the transaction.
- A JSON document replaced by `null` is recorded with what it held (`{"key": {"old": …}}`), as in the Eloquent provider:
  its change was empty, and the former document was lost.

## 📋 Version Support

| Version | Status                | Support Until |
|:--------|:----------------------|:--------------|
| 2.x     | Active development 🚀 | Current       |
| 1.x     | Bug and security fixes | Until next major |

## ✅ General Upgrade Process

> [!IMPORTANT]
> Always follow these steps when upgrading:

1. 📖 **Read the upgrade guide** for your target version
2. 📦 **Update dependencies** in `composer.json`
3. 🔄 **Run Composer update**
4. 🗄️ **Run schema migration** (if upgrading from 1.x)
5. ✅ **Run tests**

> [!CAUTION]
> Upgrading from 1.x migrates every audit table and drops the legacy columns: back up the audit tables
> and follow the [step-by-step procedure](v2.md#-upgrade-steps), in its order.

```bash
# Update dependencies
composer require damienharper/auditor-doctrine-provider:^2.0

# Migrate existing audit tables (after a backup, with audit writes stopped)
bin/console audit:schema:migrate --force --convert-all

# Add the indexes of the v2 schema
bin/console audit:schema:update --force

# Run tests
bin/phpunit
```
