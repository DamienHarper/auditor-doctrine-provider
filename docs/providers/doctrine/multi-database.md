---
description: Store Doctrine audit entries in a separate database with one or more StorageServices and a storage_mapper, and how rollbacks are handled across connections.
---

# Multi-Database Setup

> **Store audit entries in a separate database**

This guide explains how to configure the DoctrineProvider to store audit entries in a dedicated database, separate from your application database.

## 🔍 Why Multi-Database?

There are several reasons to store audits in a separate database:

- **Performance isolation** — Heavy audit write traffic doesn't affect your application DB
- **Security** — Restrict access to audit data independently from application data
- **Retention policies** — Apply different backup and archiving strategies to audits
- **Compliance** — Keep audit data in a separate system with stricter access controls

A dedicated database pays off when the audit has to be administered apart from the application: another team owns
it, the administrators of the application database must not be able to change it, its backups or its retention
differ, or its writes weigh on the main database. Otherwise, keep the audit tables next to the data: one connection,
one transaction, nothing to clean up after a rollback (see the transactions section below).

> [!NOTE]
> A [chained](integrity.md) audit table is always stored on the connection of the entity manager it audits: the provider
> refuses a storage mapper that stores it elsewhere. Chain the entities whose history is evidence and keep their audit
> tables in the application database (with their own permissions, and the checkpoints sent outside of it), and store
> the others in the dedicated one. Two storages, each on the connection it audits, can both hold chained tables, but
> not two chained tables of the same name: the schema update refuses it. See
> [Integrity and a dedicated storage](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#integrity-and-a-dedicated-storage).

## 🏗️ Overview

Multi-database setups involve:

1. **One (or more) `AuditingService`(s)** wrapping the application EntityManager(s) (source of events)
2. **One (or more) `StorageService`(s)** wrapping the audit EntityManager(s)
3. **A `storage_mapper`** callback to route each entity's audits to the right storage service (required when more than one StorageService is registered)

## 🚀 Basic Multi-Database Setup

### Step 1: Configure Both EntityManagers

Set up two EntityManagers: one for your application, one for the audit database.

```php
<?php

// $appEntityManager  → reads/writes your application entities
// $auditEntityManager → writes audit rows to a separate database
```

> [!IMPORTANT]
> The connection of the application EntityManager (the auditing one) must be created with the `AuditorMiddleware`
> (see the [Quick Start](../../getting-started/quick-start.md)): the audit entries are written when its transaction
> is committed.

### Step 2: Configure the Provider

Since there is only one storage service, no storage mapper is needed — all audits go to `'audit'` automatically:

```php
<?php

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;

$configuration = new Configuration([
    'table_suffix' => '_audit',
    'entities'     => [
        App\Entity\User::class => ['enabled' => true],
        App\Entity\Post::class => ['enabled' => true],
    ],
    // No storage_mapper needed when there is only one StorageService
]);

$provider = new DoctrineProvider($configuration);
```

### Step 3: Register Services

```php
<?php

use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;

$provider->registerAuditingService(
    new AuditingService('app', $appEntityManager)
);

$provider->registerStorageService(
    new StorageService('audit', $auditEntityManager)
);
```

### Step 4: Update Audit Schema

```php
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;

(new SchemaManager($provider))->updateAuditSchema();
// Creates tables in the audit EntityManager's database
```

## 🔀 Multiple Storage Services with a Mapper

When you need different entities routed to different storage services:

```php
<?php

use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;

$configuration = new Configuration([
    'entities' => [
        App\Entity\User::class    => ['enabled' => true],
        App\Entity\Payment::class => ['enabled' => true],
        App\Entity\Post::class    => ['enabled' => true],
    ],

    // Required when more than one StorageService is registered
    'storage_mapper' => function (string $entity, array $storageServices): StorageService {
        return match ($entity) {
            App\Entity\User::class,
            App\Entity\Payment::class => $storageServices['audit_sensitive'],
            default                   => $storageServices['audit_general'],
        };
    },
]);

$provider = new DoctrineProvider($configuration);

// Register the auditing service (application EntityManager)
$provider->registerAuditingService(
    new AuditingService('app', $appEntityManager)
);

// Register multiple storage services, keyed by name in $storageServices
$provider->registerStorageService(
    new StorageService('audit_sensitive', $auditSensitiveEntityManager)
);
$provider->registerStorageService(
    new StorageService('audit_general', $auditGeneralEntityManager)
);
```

> [!CAUTION]
> When more than one `StorageService` is registered, a `storage_mapper` **must** be provided. The provider throws a `ProviderException` if it cannot determine which storage service to use.

## 🔧 Setting the Mapper at Runtime

The storage mapper can also be set after the provider is created:

```php
use DH\Auditor\Provider\Doctrine\Service\StorageService;

$provider->getConfiguration()->setStorageMapper(
    function (string $entity, array $services): StorageService {
        return $services['audit_general'];
    }
);
```

## ⚠️ Transactions and Multi-Database

> [!WARNING]
> When using separate databases, the audit write and the application write happen in **different** database connections: the audit entries are written on the storage connection just before the application transaction is committed.

When that transaction turns out to be rolled back (the audit fails, or the server reports a rollback when committing), the provider deletes the audit entries it has just written on the storage connection. This clean-up is best effort:

- when the outcome of the COMMIT is unknown (e.g. the connection is lost), the audit entries are kept: an orphan entry is better than a missing one;
- when the deletion itself fails, the entries are left behind and the failure is reported, without hiding the original error, to the PSR-3 logger of the provider, with the `transaction_id` of the entries and the audit `table`:

```php
$provider->setLogger($logger); // any Psr\Log\LoggerInterface
```

For strict transactional consistency, keep auditing and storage on the same EntityManager/connection.

---

## Next Steps

- 🛠️ [Schema Management](schema.md)
- 🔍 [Querying Audits](../../querying/index.md)
- ⚙️ [Configuration Reference](configuration.md)
