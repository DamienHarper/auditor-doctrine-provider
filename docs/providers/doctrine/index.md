---
description: "Overview of the DoctrineProvider: what it tracks on flush, the audit table columns and action types, its architecture, and limitations such as DQL and raw SQL."
---

# DoctrineProvider

> **The Doctrine ORM provider for the auditor library**

The `DoctrineProvider` enables auditing for Doctrine ORM entities. It hooks into Doctrine's event system to detect changes and persist them as audit entries.

## 🔍 Overview

The DoctrineProvider:

- 📝 **Tracks entity changes** — Inserts, updates, and deletes
- 🔗 **Tracks relationships** — Many-to-many associations and dissociations
- 💾 **Persists audit logs** — Stores audits in dedicated audit tables via DBAL prepared statements
- 🔄 **Transactional integrity** — Audit entries are written within the same database transaction as your changes

## ✨ Key Features

### Automatic Change Detection

The provider hooks into Doctrine's `onFlush` event to automatically detect:

- **Insertions** — New entities being persisted and flushed
- **Updates** — Changes to existing entities with a full field-level diff
- **Deletions** — Entities being removed
- **Associations** — Many-to-many relationships being added
- **Dissociations** — Many-to-many relationships being removed

### Audit Table Structure

For each audited entity, a corresponding audit table is created:

| Column           | Type          | Description                                                       |
|------------------|---------------|-------------------------------------------------------------------|
| `id`             | `bigint`      | Auto-increment primary key                                        |
| `schema_version` | `smallint`    | Diffs format version: `1` (legacy) or `2` (current)              |
| `type`           | `string(11)`  | Action type (insert/update/remove/associate/dissociate)           |
| `object_id`      | `string(255)` | ID of the audited entity                                          |
| `discriminator`  | `string(255)` | Entity class (for inheritance hierarchies)                        |
| `transaction_id` | `char(26)`    | ULID grouping related changes from the same flush                 |
| `diffs`          | `json`        | The actual changes — see [schema reference](schema.md)            |
| `extra_data`     | `json`        | Custom extra data (populated via listener)                        |
| `blame_id`       | `string(255)` | User identifier                                                   |
| `blame`          | `json`        | Blame context: `username`, `user_fqdn`, `user_firewall`, `ip`, plus `impersonator` and `via` when set |
| `created_at`     | `datetime`    | When the audit was created                                        |

### Action Types

| Type          | Description                                    |
|---------------|------------------------------------------------|
| `insert`      | A new entity was created                       |
| `update`      | An existing entity was modified                |
| `remove`      | An entity was deleted                          |
| `associate`   | A many-to-many relationship was added          |
| `dissociate`  | A many-to-many relationship was removed        |

### Transactions

The entries are written just before the `COMMIT` of the database transaction of the flush, or of the explicit one around
it (`wrapInTransaction()`, `beginTransaction()`). When writing them fails, the transaction is rolled back: neither the
changes nor their entries are committed. When the transaction is rolled back, its entries are dropped.

A flush can also fail before its transaction begins (an `onFlush` listener that throws, a lost connection): its entries
are dropped at the next flush, or by `reset()`.

> [!CAUTION]
> One case is not covered: when your code catches the exception of such a flush, then begins and commits an explicit
> transaction **without a flush nor a `reset()` in between**, the entries of the failed flush are written with that
> transaction, although its changes never were. After a flush that failed, call `$provider->reset()`, or do not reuse the
> connection (Doctrine closes the entity manager when a flush fails).

## 🏗️ Architecture

```mermaid
flowchart TB
    subgraph DoctrineProvider
        direction TB

        subgraph Configuration
            table_prefix
            table_suffix
            ignored_columns
            entities
            storage_mapper
        end

        subgraph Services
            AS["AuditingService(s)<br>→ EntityManager(s) for detection"]
            SS["StorageService(s)<br>→ EntityManager(s) for storage"]
        end

        subgraph Components
            TM["TransactionManager"]
            TP["TransactionProcessor"]
            SM["SchemaManager"]
            RD["Reader"]
            AL["AttributeLoader"]
            DS["DoctrineSubscriber"]
            MW["AuditorMiddleware (DBAL)"]
        end
    end
```

## ⚠️ Limitations

> [!CAUTION]
> Important limitations to be aware of:

1. **DQL and raw SQL are not tracked** — `UPDATE` or `DELETE` queries executed via DQL (`$em->createQuery(...)`) or raw DBAL bypass the ORM's UnitOfWork and will not be audited. Always use `EntityManager::persist()` and `flush()`.
2. **Composite primary keys** — Not supported for auditing; each entity should have a single primary key. An entity with a composite primary key can still be the target of an association of an audited entity: its identifier is then stored flattened, field names and values joined with `-` (e.g. `"pkName": "article-tag"`, `"article-tag": "12-7"`).

## 📚 Sections

- [Configuration](configuration.md) — Configure the DoctrineProvider
- [Attributes](attributes.md) — Mark entities and fields for auditing
- [Services](services.md) — AuditingService and StorageService
- [Schema Management](schema.md) — Audit table management
- [Multi-Database](multi-database.md) — Store audits in a separate database
- [Performance](performance.md) — Flush benchmarks and schema v2 migration duration

## 🚀 Basic Usage

```php
<?php

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;

// Create configuration
$configuration = new Configuration([
    'table_suffix' => '_audit',
    'entities'     => [
        App\Entity\User::class => ['enabled' => true],
        App\Entity\Post::class => ['enabled' => true],
    ],
]);

// Create provider
$provider = new DoctrineProvider($configuration);

// Register services — typically the same EntityManager for both
$provider->registerAuditingService(new AuditingService('default', $entityManager));
$provider->registerStorageService(new StorageService('default', $entityManager));

// Register with auditor
$auditor->registerProvider($provider);
```

---

## Next Steps

- ⚙️ [Configuration Reference](configuration.md)
- 🏷️ [Attributes Reference](attributes.md)
- 🔍 [Querying Audits](../../querying/index.md)
