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
]);
```

### Options Reference

| Option           | Type              | Default    | Description                                      |
|------------------|-------------------|------------|--------------------------------------------------|
| `table_prefix`   | `string`          | `''`       | Prefix for audit table names                     |
| `table_suffix`   | `string`          | `'_audit'` | Suffix for audit table names                     |
| `ignored_columns`| `array`           | `[]`       | Properties to ignore globally across all entities |
| `entities`       | `array`           | `[]`       | Entity-specific configuration                    |
| `viewer`         | `bool\|array`     | `true`     | Enable/configure the audit viewer                |
| `storage_mapper` | `callable\|null`  | `null`     | Callback to route audits to storage services     |
| `utf8_convert`   | `bool`            | `false`    | Convert string values to UTF-8 before storing   |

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
too.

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
| `roles`           | `array`    | `null`  | View permissions (`['view' => ['ROLE_X']]`)     |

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

## 🌐 UTF-8 Conversion

The `utf8_convert` option ensures string values are converted to valid UTF-8 before being stored in the `diffs` JSON column. Useful when your database or entities may contain non-UTF-8 encoded data:

```php
$configuration = new Configuration([
    'utf8_convert' => true,
]);
```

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
> Configuration from PHP attributes and programmatic config are merged.

1. PHP attributes on entities are loaded first (via `AttributeLoader`): for an entity with `#[Auditable]`, they
   provide its options, including `ignored_columns` (`#[Ignore]`)
2. For such an entity, only two options of the programmatic configuration (the `entities` array) are read:
   `enabled: false` disables it despite `#[Auditable]` (`enabled: true` cannot re-enable an
   `#[Auditable(enabled: false)]` entity), and `roles` take precedence over `#[Security]`, scope by scope (`roles:
   null`, an empty array or a missing `view` key keeps the attribute value). Its other configured options, such as
   `ignored_columns`, are not read: use `#[Ignore]`
3. Global `ignored_columns` are combined with entity-specific ones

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
            'roles' => ['view' => ['ROLE_ADMIN']],  // Overrides attribute
        ],
    ],
]);

// Final configuration for Post:
// - ignored_columns: ['cached'] (+ the global 'updatedAt')
// - roles: ['view' => ['ROLE_ADMIN']]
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
]);
```

---

## Next Steps

- 🏷️ [Attributes Reference](attributes.md)
- 🗄️ [Multi-Database Setup](multi-database.md)
- 🛠️ [Schema Management](schema.md)
