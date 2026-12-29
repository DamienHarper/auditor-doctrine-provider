---
description: "All DoctrineProvider options: audit table prefix and suffix, ignored and audited columns, entity options, batch INSERT, compression, mask secret, integrity, storage mapper."
---

# DoctrineProvider Configuration

> **All configuration options for the DoctrineProvider**

This page covers all configuration options for the DoctrineProvider.

## ⚙️ Configuration Options

```php
<?php

use DH\Auditor\Provider\Doctrine\Configuration;

$configuration = new Configuration([
    'table_prefix'    => '',
    'table_suffix'    => '_audit',
    'ignored_columns' => [],
    'entities'        => [],
    'viewer'          => true,
    'storage_mapper'  => null,
    'utf8_convert'    => false,
    'full_snapshot_on_remove' => false,
    'mask_secret'     => null,
    'integrity'       => false,
    'integrity_signing_key' => null,
    'integrity_verify_keys' => [],
    'batch_size'      => 'auto',
    'skip_disabled_entities' => false,
    'compression'     => false,
    'ignored_columns_resolver' => null,
    'root_resolver'   => null,
    'entity_label_resolver' => null,
    'read_scope'      => null,
]);
```

### Options Reference

<!-- reference:options -->
| Option | Type | Default | Description |
|---|---|---|---|
| `table_prefix` | `string` | `''` | Prefix of the audit table names |
| `table_suffix` | `string` | `'_audit'` | Suffix of the audit table names |
| `ignored_columns` | `array` | `[]` | Properties ignored in every entity (see [Ignored Properties](#-ignored-properties)) |
| `entities` | `array` | `[]` | Audited entities and their options, keyed by FQCN (see [Entity Configuration](#-entity-configuration)) |
| `storage_services` | `array` | `[]` | Services (entity managers) where audit entries can be written |
| `auditing_services` | `array` | `[]` | Services (entity managers) whose changes are audited |
| `viewer` | `bool\|array` | `true` | Enables the audit viewer of an integration, or configures it (see [Viewer Configuration](#-viewer-configuration)) |
| `storage_mapper` | `null\|string\|callable` | `null` | Callable, or class name of an invokable class without constructor arguments, choosing the storage service of an entity; required with several storage services (see [Storage Mapper](#-storage-mapper)) |
| `utf8_convert` | `bool` | `false` | Converts string values to UTF-8 before storing them (see [UTF-8 Conversion](#-utf-8-conversion)) |
| `full_snapshot_on_remove` | `bool` | `false` | Records every audited field of a removed entity (see [Full Snapshot on Remove](#-full-snapshot-on-remove)) |
| `mask_secret` | `null\|string` | `null` | Secret of the `#[Mask(strategy: MaskStrategy::KeyedHash)]` fields, at least 32 bytes (see [Masked Values](#-masked-values)) |
| `integrity` | `bool` | `false` | Chains the audit entries of every entity, unless its own `integrity` option says otherwise, so that a modified, deleted or inserted entry is detected (see [Integrity](integrity.md)) |
| `integrity_signing_key` | `null\|string` | `null` | Base64 encoded Ed25519 secret key signing the integrity checkpoints (see [Integrity](integrity.md#-signed-checkpoints)) |
| `integrity_verify_keys` | `string[]` | `[]` | Base64 encoded Ed25519 public keys accepted when verifying the checkpoints, besides the one of the signing key (see [Integrity](integrity.md#-signed-checkpoints)) |
| `integrity_timestamp_authorities` | `DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface[]` | `[]` | Authorities (`TimestampAuthorityInterface`, such as `Rfc3161TimestampAuthority`) that timestamp each checkpoint with `audit:checkpoint` (see [Integrity](integrity.md#-timestamps)) |
| `integrity_timestamp_trusted_certificates` | `string[]` | `[]` | PEM files of the root certificates of the timestamp authorities, to verify the timestamps (see [Integrity](integrity.md#-timestamps)) |
| `integrity_timestamp_untrusted_certificates` | `string[]` | `[]` | PEM files of intermediate certificates the timestamps do not include (see [Integrity](integrity.md#-timestamps)) |
| `batch_size` | `int\|string` | `'auto'` | Rows buffered in a transaction before they are written with multi-row `INSERT` statements (0 or more), 0 for one `INSERT` per entry, `'auto'` for 500 unless something can read the `id` of an entry (see [Batch INSERT](#-batch-insert)) |
| `skip_disabled_entities` | `bool` | `false` | No audit table for the entities disabled by their configuration (see [Skipping Disabled Entities](#-skipping-disabled-entities)) |
| `compression` | `bool` | `false` | Stores the `diffs` and `extra_data` columns compressed, MariaDB only (see [Compression](#-compression)) |
| `direct_queries` | `mixed` | `'ignore'` | What is done with the `UPDATE`, `DELETE` and `INSERT` statements run outside of a flush on the tables of the audited entities: `'ignore'`, `'warn'` (a warning is logged) or `'audit'` (their changes are audited) (see [Direct Queries](direct-queries.md)) |
| `direct_queries_max_rows` | `int` | `1000` | Rows a direct `UPDATE`, `DELETE` or `INSERT` statement may change with `direct_queries: 'audit'` (1 or more) (see [Direct Queries](direct-queries.md#-limits-of-the-audit)) |
| `direct_queries_unsupported` | `mixed` | `'throw'` | What is done with a direct statement that cannot be audited, with `direct_queries: 'audit'`: `'throw'` (refused before it runs) or `'log'` (run without audit, a warning is logged when it changed rows) (see [Direct Queries](direct-queries.md#-statements-that-cannot-be-audited)) |
| `ignored_columns_resolver` | `null\|callable` | `null` | Callable returning the properties to ignore for an entity object (see [Ignoring Properties per Object](#ignoring-properties-per-object)) |
| `root_resolver` | `null\|callable` | `null` | Callable returning extra audit roots of an entity object (see [Histories](../../querying/history.md#-declaring-roots)) |
| `entity_label_resolver` | `null\|callable` | `null` | Callable building the label of an entity written in the diffs (see [Entity labels](../../querying/history.md#-entity-labels)) |
| `read_scope` | `null\|callable` | `null` | Callable applied to every query the reader creates, to restrict what can be read (see [Read scope](../../querying/history.md#-read-scope)) |
<!-- /reference -->

## 📛 Table Naming

Audit tables are named based on the original entity table name with optional prefix and suffix:

```
[table_prefix] + [entity_table_name] + [table_suffix]
```

### Examples

```php
// Default: posts → posts_audit
$configuration = new Configuration([
    'table_suffix' => '_audit',
]);

// Custom prefix: posts → audit_posts
$configuration = new Configuration([
    'table_prefix' => 'audit_',
    'table_suffix' => '',
]);

// Both: posts → audit_posts_log
$configuration = new Configuration([
    'table_prefix' => 'audit_',
    'table_suffix' => '_log',
]);
```

## 🚫 Ignored Properties

> [!NOTE]
> `ignored_columns` expects mapped **PHP property names** (e.g. `createdAt`), not SQL column names (e.g. `created_at`).
> A column name that differs from its property name is silently not ignored.

### Global Ignored Properties

Properties that should never be audited across all entities:

```php
$configuration = new Configuration([
    'ignored_columns' => [
        'createdAt',
        'updatedAt',
    ],
]);
```

### Per-Entity Ignored Properties

Ignore additional properties for specific entities (combined with the global list):

```php
$configuration = new Configuration([
    'entities' => [
        App\Entity\User::class => [
            'ignored_columns' => ['password', 'salt'],
        ],
    ],
]);
```

### Ignored Associations

Ignoring an association property also silences its `associate` / `dissociate` entries. This matters for the
inverse side of a bidirectional relation: when an audited entity owns a collection of children that are not audited
themselves, every child created, moved or removed would otherwise write an entry on the parent.

```php
// Invoice::$lines is the inverse side of InvoiceLine::$invoice (ManyToOne), and InvoiceLine is not audited.
$configuration = new Configuration([
    'entities' => [
        App\Entity\Invoice::class => [
            'ignored_columns' => ['lines'],
        ],
    ],
]);
```

Only the ignored side is silenced: for a many-to-many relation, the other side is still audited unless it is ignored
too. The `audited_columns` allowlist does not apply to association entries.

### Audited Properties (Allowlist)

When only a few properties of an entity matter, list them with `audited_columns` instead of ignoring all the others:

```php
$configuration = new Configuration([
    'entities' => [
        App\Entity\Order::class => [
            'audited_columns' => ['status', 'total', 'customer'],
        ],
    ],
]);
```

- Only the listed properties (fields and to-one associations) appear in the diffs; an update that only changes
  other properties writes no audit entry. Inserts and removals are still audited.
- `null` or no `audited_columns` (the default) audits every property; `[]` audits no property, so only inserts and
  removals are recorded (with empty diffs, or the allowlisted properties with `full_snapshot_on_remove`).
- The identifier is not audited as a field unless it is listed, but every entry still records it (`object_id` and
  the diff `source`).
- An allowlist cannot audit an ignored property: global and per-entity `ignored_columns`, `#[Ignore]` and the
  `ignored_columns_resolver` always win (see [Which properties are audited](#which-properties-are-audited)).

### Ignoring Properties per Object

`ignored_columns` and `audited_columns` apply to every object of an entity class. To decide per object (e.g. skip
a field while a document is a draft), give `ignored_columns_resolver` a callable that receives the entity object
and returns the properties to ignore for it:

```php
use App\Entity\Document;
use DH\Auditor\Provider\Doctrine\Auditing\IgnoredColumnsResolverInterface;

final class DocumentIgnoredColumnsResolver implements IgnoredColumnsResolverInterface
{
    public function __invoke(object $entity): array
    {
        if ($entity instanceof Document && $entity->isDraft()) {
            return ['content'];
        }

        return [];
    }
}

$configuration = new Configuration([
    'ignored_columns_resolver' => new DocumentIgnoredColumnsResolver(),
]);

// or later, with any callable (null removes it)
$configuration->setIgnoredColumnsResolver(static fn (object $entity): array => []);
```

- The resolver is called for every audited entity object, once per insert, update and (with
  `full_snapshot_on_remove`) removal, with the entity as it is when the flush is processed: keep it cheap.
- It must return a list of property names; anything else throws an `UnexpectedValueException`.
- Its result is added to the ignored properties: a resolver can ignore more properties, never audit a property that
  the configuration ignores or leaves out of `audited_columns`.
- `isAuditedField()` applies it when given an entity object, not a class name.

### Which Properties Are Audited

A property is audited when its entity is audited and the property is:

1. not in the global `ignored_columns`,
2. not in the entity `ignored_columns` nor marked with `#[Ignore]`,
3. listed in the entity `audited_columns`, when the entity has one,
4. not returned by the `ignored_columns_resolver` for that object, when one is set.

Ignoring always wins: a property listed in `audited_columns` but ignored by any other rule is not audited.

> [!NOTE]
> These rules apply to fields and to-one associations, which are recorded in the diffs. Changes of to-many
> associations are recorded as `associate` / `dissociate` entries and are not filtered by property.

## 🏷️ Entity Configuration

Configure entities programmatically instead of (or in addition to) using attributes:

```php
$configuration = new Configuration([
    'entities' => [
        App\Entity\User::class => [
            'enabled'         => true,
            'ignored_columns' => ['password', 'salt'],
            'roles'           => [
                'view' => ['ROLE_ADMIN'],  // Who can view these audits
            ],
        ],
        App\Entity\Post::class => [
            'enabled' => true,
        ],
        App\Entity\Draft::class => [
            'enabled' => false,  // Disabled even if has #[Auditable]
        ],
    ],
]);
```

### Entity Options

| Option            | Type       | Default | Description                                     |
|-------------------|------------|---------|-------------------------------------------------|
| `enabled`         | `bool`     | `true`  | Whether auditing is enabled for this entity     |
| `ignored_columns` | `array`    | `[]`    | Properties to ignore for this entity            |
| `audited_columns` | `?array`   | `null`  | Allowlist: only these properties are audited (`null`: all) |
| `roles`           | `array`    | `null`  | View permissions (`['view' => ['ROLE_X']]`)     |
| `max_age`         | `?string`  | `null`  | Retention: ISO 8601 duration applied by `audit:clean` instead of the global cutoff |
| `max_entries`     | `?int`     | `null`  | Retention: number of most recent entries kept by `audit:clean` |
| `roots`           | `list<string>` | `[]` | Audit root paths, merged with `#[AuditRoot]` (see [Histories](../../querying/history.md)) |
| `integrity`       | `?bool`    | `null`  | Chains the entries of this entity, or not, whatever the `integrity` option of the provider (see [Integrity](integrity.md)) |
| `direct_queries`  | `?string`  | `null`  | `'ignore'`, `'warn'` or `'audit'` for the direct queries on the table of this entity, whatever the `direct_queries` option of the provider (see [Direct Queries](direct-queries.md#-per-entity)) |

`max_age` and `max_entries` take precedence over the `#[Auditable(maxAge: ..., maxEntries: ...)]` values, key by key:
setting only `max_age` keeps the attribute `maxEntries`, and an explicit `null` disables the attribute value.
They are validated (positive ISO 8601 duration, positive integer) before `audit:clean` deletes anything.

For an entity marked `#[Auditable]`, the configured options combine with the attributes:

- `enabled: false` disables the entity despite `#[Auditable]`; `enabled: true` does not re-enable an
  `#[Auditable(enabled: false)]` entity.
- `roles` take precedence over `#[Security]`, scope by scope (`view`): `roles: null`, an empty array or a missing
  `view` key keeps the attribute value.
- `ignored_columns` and `roots` are added to the `#[Ignore]` and `#[AuditRoot]` ones; `audited_columns` only exists
  in the configuration.
- `integrity: true` or `false` takes precedence over `#[Auditable(integrity: ...)]`; `null` keeps the attribute value,
  then the `integrity` option of the provider.
- `direct_queries` takes precedence over `#[Auditable(directQueries: ...)]` the same way.

## 👁️ Viewer Configuration

The `viewer` option controls the built-in audit viewer (when integrated with a UI layer):

```php
// Enable with defaults
$configuration = new Configuration([
    'viewer' => true,
]);

// Disable
$configuration = new Configuration([
    'viewer' => false,
]);

// Custom page size
$configuration = new Configuration([
    'viewer' => [
        'enabled'   => true,
        'page_size' => 25,  // Default is 50
    ],
]);
```

In the array form, the viewer is enabled only when `enabled` is the boolean `true`. `page_size` must be an integer:
another type falls back to the default (50). A value below 1, in the option or `setViewerPageSize()`, is deprecated
since 2.1 and will throw an exception in 3.0: `0` falls back to the default, a negative value counts as its absolute
value. `Reader::paginate()` throws an `InvalidArgumentException` (`DH\Auditor\Exception`) on a page size below 1.

## 🌐 UTF-8 Conversion

The `utf8_convert` option ensures string values are converted to valid UTF-8 before being stored in the `diffs` JSON column. Useful when your database or entities may contain non-UTF-8 encoded data:

```php
$configuration = new Configuration([
    'utf8_convert' => true,
]);
```

## 📸 Full Snapshot on Remove

By default, a `remove` entry only identifies the deleted entity: its diff holds the `source` block (id, class, label,
table) and an empty `changes`. With `full_snapshot_on_remove`, it also records the value of every audited field
before the deletion, as `old` (with `new` set to `null`), so that the last state of a deleted entity can be read
from its audit history. A generated identifier is left out of these fields, as in an `insert` entry: Doctrine resets
it on deletion, and the `source` block holds it. The owning-side to-one associations (`ManyToOne`, owning `OneToOne`)
are recorded as in an `insert` entry, with the summary of their target (id, class, label, table) as `old`; a null
association is left out, and so are to-many associations. The targets that are not loaded yet are loaded with one
query per target class, and a target deleted in the same flush keeps the identifier it had before the deletion.

```php
$configuration = new Configuration([
    'full_snapshot_on_remove' => true,
]);
```

The snapshot makes `remove` entries larger, and lets `ChangedFieldFilter` match them on any of their fields.

## 🎭 Masked Values

`mask_secret` keys the HMAC-SHA256 that `#[Mask(strategy: MaskStrategy::KeyedHash)]` stores instead of a value
(see [Attributes](attributes.md#-mask)). It must be at least 32 bytes long. Without it, an entity with a keyed hash
mask fails when the attributes are loaded.

```php
$configuration = new Configuration([
    'mask_secret' => $_ENV['AUDIT_MASK_SECRET'],
]);
```

Changing the secret changes the hashes of the values recorded from then on: the entries recorded before can no
longer be matched with the new ones. Where to keep the secret: [The mask secret](https://damienharper.github.io/auditor-docs/auditor/concepts/masking#-the-mask-secret).

## 📦 Batch INSERT

The audit entries of a database transaction can be written one `INSERT` statement each, as soon as they are produced,
or buffered and written with multi-row `INSERT` statements, which saves round trips to the database when a transaction
changes many entities. `batch_size` chooses:

| `batch_size`       | Audit entries of a transaction                                                                     |
|--------------------|----------------------------------------------------------------------------------------------------|
| `'auto'` (default) | buffered by 500, unless something can read their `id` (below): then one `INSERT` each              |
| `0`                | one `INSERT` each; the `id` of each entry is added to its `LifecycleEvent` payload                 |
| `100` to `1000`    | buffered by that number, whatever reads them                                                       |

```php
$configuration = new Configuration([
    'batch_size' => 0,      // one INSERT per audit entry, always
]);
```

> [!TIP]
> With 500 to 1,000 audited entities per flush, buffering made a flush 10 to 18 % faster on SQLite, 19 to 51 % faster
> on MySQL and 44 to 67 % faster on PostgreSQL in our measurements: see [Performance](performance.md) for the method,
> the full results and how to reproduce them.

**What `'auto'` looks at.** A buffered entry has no `id` yet when its `LifecycleEvent` is dispatched, so the provider
buffers only when nothing could read that `id`. It writes the entries one by one when, at the commit:
- a `LifecycleEvent` listener runs after the auditor's subscriber (priority below `AuditEventSubscriber::PRIORITY`,
  -1,000,000, or at that priority), since the `id` is added to the payload when the subscriber persists the entry;
- another storage provider is registered after this one, since it gets the payload once this provider has added the
  `id`.

A listener with the default priority runs before the subscriber and does not stop the buffering: it changes the payload
before the entry is written, and has never seen the `id`. Code that reads `$event->getPayload()['id']` in another way
(after dispatching a `LifecycleEvent` itself, for instance) should set `batch_size: 0`.

- **When**: the buffered audit entries are written right before the `COMMIT` of the audited transaction, or as soon
  as `batch_size` entries are buffered. Values between `100` and `1000` are a good start: the larger the value, the
  fewer statements, but the more memory the buffer holds for a large transaction.
- **Per-statement limit**: whatever `batch_size`, a single statement holds at most 99 rows on SQLite (bound parameter
  limit of older SQLite versions) and 500 rows on MySQL, MariaDB and PostgreSQL. Other platforms are limited to 99 rows
  per statement and must support the multi-row `INSERT INTO … VALUES (…), (…)` syntax. A statement is also closed
  before its string values (diffs, extra data, blame…) exceed 1 MiB, a larger audit entry being written alone: MySQL
  and MariaDB reject a statement larger than their `max_allowed_packet` setting (64 MiB by default since MySQL 8.0,
  as low as 1 MiB on older or tuned servers). Keep `max_allowed_packet` comfortably above 1 MiB, and above the size
  of your largest audit entry (as with `batch_size: 0`).
- **A single row**: a statement of one row (the flush of a single entity, mostly) runs a single-row `INSERT` prepared
  once per connection and table and kept across transactions, as with `batch_size: 0`: on PostgreSQL, whose driver
  prepares statements on the server, preparing a statement for every flush cost two more round trips (2.2.0). At most
  100 such statements are kept (the least recently used is dropped first), and those of a connection closed or
  reconnected since are dropped at the next audit write.
- **No `id` in the payload**: the `LifecycleEvent` payload of a buffered audit entry has no `id` key, since the entry is
  not written yet when it is persisted. With `batch_size: 0`, the provider adds the `id` of the inserted row to the
  payload once the entry is written (on PostgreSQL, through `INSERT … RETURNING id`, in the same round trip).
- **Failures fail the commit**: if an audit entry cannot be buffered (e.g. the storage mapper throws) or the buffered
  audit entries cannot be written, the commit fails with the first of these failures and the audited transaction is
  rolled back, so that no change is committed without its audit entries (as with `batch_size: 0`, where a failure to
  write an audit entry also fails the flush). This includes audit entries
  stored on another connection (see [Multi-Database Configuration](multi-database.md)): those already written by an
  early batch are deleted when the audited transaction is rolled back, as they are with `batch_size: 0`.
- **Outside of a commit**: `DoctrineProvider::persist()` called directly, outside of the commit of an audited
  transaction, still writes the audit entry immediately.
## 🗜️ Compression

On MySQL and MariaDB, audit tables can become the largest tables of a database: almost all of their size is the
`diffs` column (and `extra_data` when used). The `compression` option stores these two columns compressed:

```php
$configuration = new Configuration([
    'compression' => true,
]);
```

| Platform   | Effect                                                                                       |
|------------|----------------------------------------------------------------------------------------------|
| MariaDB    | `diffs` and `extra_data` are declared `JSON COMPRESSED` (transparent column compression)      |
| PostgreSQL | None: large `JSONB` values are already compressed by PostgreSQL (TOAST)                      |
| MySQL      | None: MySQL has no column compression (see [Schema Management](schema.md#mysql--mariadb))     |
| SQLite     | None                                                                                          |

MariaDB compresses and decompresses the values transparently: reading audit entries, `JsonFilter` and JSON functions in
SQL work unchanged. Values shorter than `column_compression_threshold` (100 bytes by default) are stored as is.

Compression trades CPU for disk space and I/O. Reading a large history whose pages are already in memory gets slower,
since every value has to be decompressed: in the contributor's measurements (34,279 audit rows, MariaDB 11.8), reading
an entity with ~510 changes took 16.0 ms instead of 7.5 ms (median, warm cache). Reads that hit the disk get faster
(59.8 ms instead of 138.6 ms, cold cache) and writes are not slower, since there is much less data to read and write.

New audit tables are created with compressed columns. Existing audit tables are converted by
`audit:schema:update --force` (or by a migration containing the SQL shown by `audit:schema:update --dump-sql`):
altering the columns rewrites the table and compresses existing entries. Disabling the option and running
`audit:schema:update` again converts the columns back, without losing data.

> [!NOTE]
> The schema comparator of Doctrine DBAL does not see the `COMPRESSED` attribute, so `doctrine:schema:update` and
> `doctrine:migrations:diff` neither report nor change the compression of existing audit tables: use
> `audit:schema:update` for that. Conversely, they never report a difference for compressed columns.

> [!WARNING]
> Converting existing tables rewrites them (`ALTER TABLE ... MODIFY`), which takes time on large tables. Before
> MariaDB 11.2, writes to the audit table are also locked for the duration of the rewrite, so audited flushes wait for
> it; since MariaDB 11.2, the rewrite runs online by default (`ALGORITHM=COPY, LOCK=NONE`). Plan it like any other
> large schema migration.

## ⏭️ Skipping Disabled Entities

An entity disabled by its configuration (`#[Auditable(enabled: false)]`, or `'enabled' => false`, also on an `#[Auditable]` entity) is not audited, but
it still gets an audit table: auditing can be enabled for it at runtime with `enableAuditFor()`, and the audit
entries need somewhere to go. When you never enable such entities at runtime, `skip_disabled_entities` leaves them
without an audit table:

```php
$configuration = new Configuration([
    'skip_disabled_entities' => true,
]);
```

- `audit:schema:update`, `doctrine:schema:update` and `doctrine:migrations:diff` all skip these entities, so the
  result does not depend on the tool that manages your schema. Existing audit tables of these entities are left as
  they are: drop them yourself if you no longer need them.
- `enableAuditFor()` throws a `LogicException` for these entities, instead of a failing flush later on. Entities
  enabled by their configuration and disabled at runtime with `disableAuditFor()` keep their audit table.
- `enableAuditFor()` and `disableAuditFor()` called before the provider has loaded the attributes (before it is
  built, or before an auditing service is registered) are applied once they are loaded, also to the entities that
  only `#[Auditable]` declares; the configuration, attributes included, still decides which entities have an audit
  table. Enabling that way an entity that `#[Auditable(enabled: false)]` disables is left out, with a warning in the
  logger of the provider.
- The `Reader` refuses to query these entities and ignores them when reading a transaction.
- Entities configured without an `enabled` key are enabled, so they are never skipped.

## 🗄️ Storage Mapper

When using multiple storage EntityManagers, the storage mapper determines where to store audits for each entity.

> [!NOTE]
> See [Multi-Database Configuration](multi-database.md) for detailed information.

```php
use DH\Auditor\Provider\Doctrine\Service\StorageService;

$configuration = new Configuration([
    'storage_mapper' => function (string $entity, array $storageServices): StorageService {
        // Route User audits to a dedicated storage
        if ($entity === App\Entity\User::class) {
            return $storageServices['users_audit_storage'];
        }

        // Default storage for everything else
        return $storageServices['default'];
    },
]);
```

## 🔍 Checking Audit Status

```php
// Check if an entity class is configured for auditing
$provider->isAuditable(App\Entity\Post::class);  // bool

// Check if auditing is currently active (respects enabled flag)
$provider->isAudited(App\Entity\Post::class);  // bool

// Check if a specific field is being audited
$provider->isAuditedField(App\Entity\Post::class, 'title');    // true
$provider->isAuditedField(App\Entity\Post::class, 'password'); // false (if ignored)
```

## 🔀 Configuration Merging

> [!TIP]
> Configuration from PHP attributes and programmatic config are merged intelligently.

1. PHP attributes on entities are loaded first (via `AttributeLoader`): for an entity with `#[Auditable]`, they
   provide `enabled`, `roles` (`#[Security]`) and the `#[Ignore]` properties
2. `enabled: false` in the programmatic configuration disables the entity despite `#[Auditable]` (`enabled: true`
   cannot re-enable an `#[Auditable(enabled: false)]` entity), and its `roles` take precedence over `#[Security]`,
   scope by scope
3. The entity `ignored_columns` and `roots` of the programmatic configuration are added to the `#[Ignore]` properties
   and `#[AuditRoot]` paths
4. The entity `audited_columns` and the retention options (`max_age`, `max_entries`, key by key) of the programmatic
   configuration are kept
5. Global `ignored_columns` and the `ignored_columns_resolver` apply on top of the entity options

```php
// Given this entity with attributes:
#[Auditable]
#[Security(view: ['ROLE_USER'])]
class Post
{
    #[Ignore]
    private string $cached = '';
}

// And this programmatic config:
$configuration = new Configuration([
    'ignored_columns' => ['updatedAt'],
    'entities' => [
        Post::class => [
            'ignored_columns' => ['slug'],
            'audited_columns' => ['title', 'slug', 'cached', 'updatedAt'],
        ],
    ],
]);

// Final configuration for Post:
// - entity ignored_columns: ['cached', 'slug'] (+ the global 'updatedAt')
// - audited_columns: ['title', 'slug', 'cached', 'updatedAt'] => only 'title' is audited
// - roles: ['view' => ['ROLE_USER']]
```

## 📄 Complete Example

```php
<?php

use DH\Auditor\Provider\Doctrine\Configuration;
use App\Entity\{User, Post, Comment, Order, Payment};

$configuration = new Configuration([
    'table_prefix' => '',
    'table_suffix' => '_audit',

    'ignored_columns' => [
        'createdAt',
        'updatedAt',
    ],

    'entities' => [
        User::class => [
            'enabled'         => true,
            'ignored_columns' => ['password', 'salt'],
            'roles'           => ['view' => ['ROLE_ADMIN']],
        ],
        Post::class => [
            'enabled' => true,
        ],
        Comment::class => [
            'enabled' => true,
            'roles'   => ['view' => ['ROLE_MODERATOR', 'ROLE_ADMIN']],
        ],
        Order::class => [
            'enabled' => true,
        ],
        Payment::class => [
            'enabled' => true,
            'roles'   => ['view' => ['ROLE_ACCOUNTANT', 'ROLE_ADMIN']],
        ],
    ],

    'viewer' => [
        'enabled'   => true,
        'page_size' => 50,
    ],

    'storage_mapper' => null,  // Single database, no mapper needed

    'compression' => true,     // MariaDB only, ignored on other platforms
]);
```

---

## Next Steps

- 🏷️ [Attributes Reference](attributes.md)
- 🗄️ [Multi-Database Setup](multi-database.md)
- 🛠️ [Schema Management](schema.md)
- 📊 [Performance](performance.md)
