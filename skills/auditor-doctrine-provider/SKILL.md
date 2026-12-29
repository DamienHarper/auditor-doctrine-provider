---
name: auditor-doctrine-provider
description: "Use when auditing Doctrine ORM entities with damienharper/auditor-doctrine-provider 2.x (the Doctrine provider of the auditor audit-log library): standalone setup and configuration, #[Auditable]/#[Ignore]/#[Mask]/#[Security] attributes, audit tables and their schema, migrating audit tables from schema v1 to v2, and reading audits with the Reader, Query and filters. Targets the 2.x line (auditor 5.x); 1.x differs."
---

# auditor-doctrine-provider (2.x)

Doctrine ORM provider of [`damienharper/auditor`](https://github.com/DamienHarper/auditor). On `flush()`, it turns the
UnitOfWork changesets of audited entities into audit entries (insert, update, remove, associate, dissociate) and
writes them to one audit table per entity (`posts` → `posts_audit`), **in the same database transaction**, just before
the `COMMIT`. It also reads them back (`Reader`, `Query`, filters).

Namespace: `DH\Auditor\Provider\Doctrine`; core classes (`Auditor`, `Configuration`, attributes, `Entry`): `DH\Auditor`.

## Symfony application? Use the bundle

In a Symfony app, install `damienharper/auditor-bundle` (8.x for provider 2.x) instead of wiring the provider by hand:
it creates the `Auditor`, the provider, the services, the DBAL middleware, the console commands and a viewer from YAML
configuration. Read the bundle docs; this skill then still applies to attributes, audit tables and the `Reader`.

## Versions

| Provider | auditor (core) | PHP | doctrine/dbal | doctrine/orm | Symfony components |
|---|---|---|---|---|---|
| 2.x (current) | ^5.4 | >= 8.4 | ^4.6 | ^3.7 | ^7.4 (since 2.4) or ^8.1 (`symfony/cache`, `symfony/lock`) |
| 1.x (bug and security fixes) | ^4.1 | >= 8.4 | ^4.3 | ^3.2 | ^8.1 (`symfony/cache`, `symfony/lock`) |

2.x writes **schema v2** audit tables; tables created by 1.x must be migrated (see "Migrating from 1.x").
The console commands extend `Symfony\Component\Console\Command\Command`: outside Symfony, `composer require
symfony/console` to run them.

## Standalone setup

```php
use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\User\User;
use DH\Auditor\Provider\Doctrine\Auditing\DBAL\Middleware\AuditorMiddleware;
use DH\Auditor\Provider\Doctrine\Configuration;
use DH\Auditor\Provider\Doctrine\DoctrineProvider;
use DH\Auditor\Provider\Doctrine\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Doctrine\Service\AuditingService;
use DH\Auditor\Provider\Doctrine\Service\StorageService;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\EventDispatcher\EventDispatcher;

// 1. The DBAL connection of every auditing entity manager MUST have the AuditorMiddleware,
//    set before the connection is created: it writes the audits at COMMIT. Without it, nothing is audited.
$dbalConfiguration = new DbalConfiguration();
$dbalConfiguration->setMiddlewares([new AuditorMiddleware()]);
$connection = DriverManager::getConnection($connectionParams, $dbalConfiguration);
// ... build $entityManager on $connection

// 2. Core auditor: blame (user, IP, firewall) comes from callables
$auditorConfiguration = new AuditorConfiguration(['timezone' => 'UTC']);
$auditorConfiguration->setUserProvider(fn (): ?User => new User('42', 'alice', App\Entity\User::class)); // id, username, class (user_fqdn); 4th: impersonator
$auditorConfiguration->setSecurityProvider(fn (): array => [$clientIp, $firewallName]);   // [ip, firewall]
$auditor = new Auditor($auditorConfiguration, new EventDispatcher());

// 3. Provider
$provider = new DoctrineProvider(new Configuration([
    'table_suffix' => '_audit',
    'entities' => [App\Entity\Post::class => ['enabled' => true]], // merged with #[Auditable] entities
]));
$provider->registerAuditingService(new AuditingService('default', $entityManager)); // attaches the Doctrine listeners
$provider->registerStorageService(new StorageService('default', $entityManager));   // where audit rows are written
$auditor->registerProvider($provider);

// 4. Create / update the audit tables (NEW install only: on 1.x tables it drops the legacy columns unconverted;
//    migrate them with audit:schema:migrate first, see "Migrating from 1.x")
(new SchemaManager($provider))->updateAuditSchema();
```

- Same entity manager for both services = single database. A different `StorageService` entity manager = audits in
  another database (see "Several databases").
- `registerAuditingService()` attaches the listeners immediately; a DI container can call
  `$provider->disableListenerAttachment()` first and declare `$provider->getDoctrineSubscriber()` (preFlush, onFlush,
  postFlush, and Gedmo's postSoftDelete when soft-deleteable is used)
  and `new CreateSchemaListener($provider)` (postGenerateSchemaTable) itself.
- Long-running workers (Messenger): call `$provider->reset()` between messages (it implements `ResetInterface`).

### Provider options (`DH\Auditor\Provider\Doctrine\Configuration`)

| Option | Default | Use |
|---|---|---|
| `table_prefix` / `table_suffix` | `''` / `'_audit'` | Audit table name = prefix + entity table + suffix |
| `ignored_columns` | `[]` | PHP **property** names never audited, all entities |
| `entities` | `[]` | `FQCN => options` (below) |
| `storage_mapper` | `null` | Callable (or invokable class name) `fn (string $entity, array $storageServices): StorageService` |
| `batch_size` | `'auto'` | Multi-row INSERTs at commit by 500 unless a later `LifecycleEvent` listener or storage provider could read the `id`; `0` = one INSERT per entry; > 0 = that batch size (payload then has no `id`) |
| `full_snapshot_on_remove` | `false` | `remove` entries record every audited field's last value |
| `skip_disabled_entities` | `false` | No audit table for entities disabled by configuration |
| `compression` | `false` | `JSON COMPRESSED` diffs/extra_data on MariaDB only |
| `direct_queries` | `'ignore'` | Per entity too: entity option `direct_queries` or `#[Auditable(directQueries: 'audit')]` (config wins; STI table = strongest mode). Global: `'warn'`: a `warning` on the provider logger (context `rows`) after each UPDATE/DELETE/TRUNCATE/INSERT that changed rows, run outside of a flush on an audited table (DQL, DBAL, raw SQL); `'audit'`: rows read before (`FOR UPDATE`) and after, INSERT rows by an added `RETURNING *` (PG, SQLite 3.35+, MariaDB 10.5+) or by generated ids (MySQL: VALUES rows, INSERT … SELECT only with innodb_autoinc_lock_mode 0/1), entries marked `"direct": true`; `lastInsertId()` kept for the app. Not the DELETE of a replaced `orphanRemoval` collection: whatever the mode, its elements are read (no row limit) and get the flush's `remove` entries (not marked direct); JOINED or derived-identity elements: warning, no entry |
| `direct_queries_max_rows` | `1000` | With `'audit'`: a statement changing more rows cannot be audited |
| `direct_queries_unsupported` | `'throw'` | With `'audit'`: `'throw'` refuses an unauditable statement (`UnauditableQueryException`, nothing written: JOINED tables, composite or association ids, SET of the id/discriminator, multi-table, CTE, TRUNCATE, over max_rows, PG `ONLY`, SQLite `OR REPLACE` / `OR FAIL` and `RETURNING` outside of a transaction; REPLACE, upserts, an INSERT with its own RETURNING, on MySQL an INSERT that sets the id, INSERT IGNORE, INSERT … SELECT in lock mode 2; once run, more rows changed than read: thrown, transaction rolled back or rollback-only); `'log'` runs it unaudited with a warning |
| `utf8_convert` | `false` | Convert strings to UTF-8 before storing |
| `mask_secret` | `null` | Key of the `#[Mask(strategy: MaskStrategy::KeyedHash)]` HMACs, 32 bytes min.; changing it changes later hashes |
| `ignored_columns_resolver`, `root_resolver`, `entity_label_resolver`, `read_scope` | `null` | Callables, see docs |
| `integrity` | `false` | Chain the entries of every audited entity (hash chain, see Integrity) |
| `integrity_signing_key` | `null` | Base64 Ed25519 secret key signing the checkpoints (`audit:integrity:keygen`) |
| `integrity_verify_keys` | `[]` | Base64 Ed25519 public keys of former signing keys, still accepted |
| `viewer` | `true` | Used by the bundle viewer (`page_size` also defaults `paginate()`); auditor-bundle defaults it to `false` |

Entity options: `enabled`, `ignored_columns`, `audited_columns` (allowlist), `roles` (`['view' => [...]]`),
`max_age` (ISO 8601 duration) / `max_entries` (retention for `audit:clean`), `roots`, `integrity` (`?bool`, wins over
`#[Auditable(integrity:)]` and the provider option; entities sharing an audit table must agree).
Runtime: `$provider->getConfiguration()->enableAuditFor(Post::class)` / `disableAuditFor()`.
Checks: `$provider->isAuditable($e)`, `isAudited($e)`, `isAuditedField($e, 'title')`; `getNotAuditedReason($e, 'title')` says why not
(`NotAuditedReason`, null when audited). Nothing is audited? Run `audit:doctor` first.

## Entity attributes (from the core, `DH\Auditor\Attribute`)

```php
use DH\Auditor\Attribute\{Auditable, Ignore, Mask, Security, DiffLabel, AuditRoot};
use DH\Auditor\Masking\MaskStrategy;

#[ORM\Entity]
#[Auditable]                               // enabled: true, maxAge: 'P7Y', maxEntries: 10_000, integrity: true optional
#[Security(view: ['ROLE_ADMIN'])]          // only declares roles: your core role_checker must enforce them (null = everyone reads)
#[Ignore(field: 'inheritedSecret')]        // class-level form needs field:
class Post
{
    #[ORM\Column] #[Ignore] private string $password;                          // never in diffs
    #[ORM\Column] #[Mask(strategy: MaskStrategy::KeyedHash)] private string $email; // change kept, value = HMAC
    #[ORM\Column(nullable: true)] #[Mask] private ?string $pin = null;          // change kept, value = "***"
    #[ORM\Column] #[DiffLabel(resolver: CategoryLabel::class)] private int $categoryId;
}
```

- Attributes are only read on classes mapped with the `#[ORM\Entity]` attribute; XML/PHP-mapped entities must be
  listed in the `entities` option.
- Attribute values are cached in the ORM metadata cache: clear it after changing them.
- Configuration and attributes merge: config `enabled: false` wins, config `roles` override `#[Security]` per scope,
  config `ignored_columns` / `roots` are added. Ignoring always beats `audited_columns`.
- `#[DiffLabel]` resolvers implement `DH\Auditor\Contract\DiffLabelResolverInterface` and are fetched from a PSR-11
  container set with `$provider->setDiffLabelResolverLocator($container)`.
- `#[Mask]`: values compared first, then masked (`"1234"` → `"5678"` is recorded `"***"` → `"***"`); applies to
  `insert`, `update` and (with `full_snapshot_on_remove`) `remove` entries, columns and to-one associations. A masked
  field gets no `#[DiffLabel]` label and a masked JSON field no deep diff. `#[Mask]` on an identifier or a
  collection, or `KeyedHash` without `mask_secret`, throws when the attributes are loaded. The label of the entity (its `__toString()` or a label resolver) is written in clear in the `source` of every entry: never build it from a masked field.
- `#[AuditRoot('visit.property')]` (repeatable) indexes entries under another entity's history (see Histories).

## Audit tables (schema v2)

One table per audited entity (single table inheritance: one table for the hierarchy, `discriminator` tells the class).

| Column | Content |
|---|---|
| `id` | BIGINT autoincrement |
| `schema_version` | `2` for current rows, `1` for legacy (1.x) rows |
| `type` | `insert`, `update`, `remove`, `associate`, `dissociate` |
| `object_id` | identifier of the audited entity (string) |
| `discriminator` | entity class in inheritance hierarchies |
| `transaction_id` | ULID (CHAR 26) shared by the entries of one database transaction (all its flushes) |
| `diffs` | JSON: `{"source": {...}, "changes": {"field": {"old": ..., "new": ...}}}`; associations: `source`, `target`, `is_owning_side`, `join_table` |
| `extra_data` | JSON, custom data (`extra_data_provider` or a `LifecycleEvent` listener) |
| `blame_id` | user id |
| `blame` | JSON: `username`, `user_fqdn`, `user_firewall`, `ip` (+ `impersonator` `{id, username, fqdn}` on switch user, + `via` with a blame context) |
| `created_at` | datetime (to the second in a chained table) |
| `hash`, `previous_hash` | CHAR(64), chained tables only: SHA-256 of the entry linked to the previous one |

JSON columns are native JSON on MySQL/MariaDB, JSONB on PostgreSQL, TEXT on SQLite. When an entity has roots, one
`{table_prefix}audit_root` table per storage indexes entries under their roots. With integrity, `{table_prefix}audit_chain`
(head of each chained table), `{table_prefix}audit_checkpoint` (seals, prunes, redactions) and
`{table_prefix}audit_verification` (verification records) are created too.

Create/update tables with **one** of:
- `(new SchemaManager($provider))->updateAuditSchema()`, or `getUpdateAuditSchemaSql()` to get the SQL (no v1 guard,
  unlike the command);
- `audit:schema:update --dump-sql` / `--force`;
- `doctrine:schema:update` / Doctrine Migrations: the provider adds the audit tables to the Doctrine schema
  (`postGenerateSchemaTable`), so `doctrine:migrations:diff` generates them. When upgrading 1.x tables managed this
  way, follow "Audit tables managed by Doctrine Migrations" in the upgrade guide (replayable migration, deployment
  order).

Adding or removing entity fields needs no audit schema change (diffs are JSON). Removing an entity from auditing does
not drop its audit table.

### Console commands (`DH\Auditor\Provider\Doctrine\Persistence\Command`)

| Command | Class | Purpose |
|---|---|---|
| `audit:doctor` | `DoctorCommand` | Explain why changes are not audited (`[entity]`: field by field); exit 1 on an error |
| `audit:schema:update` | `UpdateSchemaCommand` | Create/update audit tables; refuses while a v1 table exists |
| `audit:schema:migrate` | `MigrateSchemaCommand` | Migrate v1 tables to v2 |
| `audit:clean` | `CleanAuditLogsCommand` | Delete entries older than `keep` (default `P12M`), `--date`, `-x`/`-i`, `--dry-run`, `--no-confirm` |
| `audit:export` | `ExportAuditLogsCommand` | NDJSON/JSON/CSV export, `--id`, `--from`, `--to`, `--blame-id`, `--anonymize`, `--output` |
| `audit:snapshot` | `SnapshotCommand` | Record the current state of existing entities (`--all`, `--batch-size`, `--force`, `--dry-run`) |
| `audit:revert` | `RevertCommand` | Revert whole actions: `transactions...` or `--agent-run`, `--conflict=refuse\|skip\|overwrite`, `--dry-run`, `--no-confirm` |
| `audit:roots:rebuild` | `RebuildRootsCommand` | Rebuild the `audit_root` index (`--entity`, `--dry-run`) |
| `audit:verify` | `VerifyAuditLogsCommand` | Verify the chained tables (`entities...`, `--from-last-seal`, `--format=json`); exit 1 on a finding |
| `audit:checkpoint` | `CreateCheckpointCommand` | Seal each chained table with a signed checkpoint (needs `integrity_signing_key`); schedule it |
| `audit:integrity:keygen` | `GenerateIntegrityKeyCommand` | Print a new Ed25519 key pair (`ext-sodium`); stores nothing |

Standalone: `$application->addCommand((new UpdateSchemaCommand())->setAuditor($auditor));` for each command.
They hold a host-local lock (Symfony Lock). A concurrent run prints "already running in another process": the schema
and roots commands exit with a failure, `audit:clean`, `audit:export` and `audit:snapshot` with 0 (watch the output
in cron jobs). `audit:export` takes an optional `entity` argument and `--format` (`ndjson` default, `json`, `csv`);
`audit:snapshot` takes entities as arguments or `--all`; `audit:clean` also has `--dump-sql`.

## Reverting an action

`(new Reverter($provider))->plan($transactionId)` / `->revert($transactionId, ConflictStrategy::Refuse)`
(`Persistence\Revert`) puts back everything a transaction wrote, on an entity manager of its own (same connection, event
manager): clear the application's one afterwards. Deleted entities come back with their identifier; `prePersist` /
`preRemove` listeners also run for `plan()`. Turn `full_snapshot_on_remove` on to revert deletions of entities older than
their audit. Rows deleted by the database (`ON DELETE CASCADE`) and the many-to-many links of a deleted entity are not
audited, so they do not come back.

## Integrity (hash chain)

- `integrity` chains the entries at the commit of the audited transaction: the heads are locked (`SELECT … FOR UPDATE`,
  sorted) before the first entry, +2 statements per transaction (+3 on SQLite). Run `audit:schema:update` after enabling it.
- Isolation: PostgreSQL READ COMMITTED (default); MariaDB 11.6+ READ COMMITTED or `innodb_snapshot_isolation=OFF`;
  MySQL any level. MySQL, MariaDB, PostgreSQL and SQLite only. An audit table stored on another connection than its
  entity manager (`storage_mapper`) is refused, and so are two storages with a chained audit table of the same name
  (schema update, integrity commands). A chained table stays chained: `audit:schema:update` refuses to turn its
  `integrity` off (to stop chaining it, seal it and keep a copy of its checkpoints and verification records, then drop
  its `hash`/`previous_hash` columns, its head and its rows of the verification table).
- `IntegrityManager` (`Persistence\Integrity`): `getChainedTables()`, `verify($auditTable, fromLastSeal: …)` →
  `IntegrityReport` (`isValid()`, `getViolations()`), `seal()`, `recordRedaction($auditTable, $id)` after a GDPR
  erasure (the chain is not rewritten); `recordVerification($report)` stores a verification record (signed with the
  signing key), `getLastVerification($auditTable)` reads the one that tells the state (a failure stays until a
  verification of the whole table passes), `getIntegrityStatus($auditTable, $entity)` the `IntegrityStatus` (state,
  last seal, entries written since), as the `Reader` does for the entities (`IntegrityStatusReaderInterface`). `audit:clean` / retention delete only the start of a chain (`prune` checkpoint).
- `CheckpointCreatedEvent` (core) is dispatched after each committed checkpoint: copy it outside the database.

## Migrating from 1.x (schema v1 → v2)

v1 tables have `transaction_hash`, `blame_user`, `blame_user_fqdn`, `blame_user_firewall`, `ip`; v2 replaces them with
`transaction_id` (ULID) and `blame` (JSON). Follow the upgrade guide; the core sequence is:

1. Back up the audit tables (no rollback: legacy columns are dropped). Rehearse on a copy.
2. Stop every writer of audited entities (maintenance mode, workers, crons).
   From auditor 3.x / auditor-bundle 6.x on Symfony 7.4, upgrade directly to >= 2.4 (1.x needs Symfony 8): same sequence,
   but replace `DH\Auditor\Provider\Doctrine\Auditing\Annotation\*` with `DH\Auditor\Attribute\*`: PHP silently ignores
   the former attributes, and `audit:schema:migrate` refuses to start while an entity has them. It also lists the legacy
   audit tables that belong to no audited entity: check that they were left out on purpose.
3. Install 2.x. Do **not** run `doctrine:schema:update` or a generated Doctrine migration on audit tables yet: on v1
   tables they drop the legacy columns without converting their data.
4. `audit:schema:migrate --dump-sql --convert-all` (preview), then `audit:schema:migrate --force --convert-all`.
   `--limit=N` converts a sample and keeps legacy columns (resumable); `--drop-transaction-hash` drops
   `transaction_hash` without conversion (loses grouping, only on request).
5. `audit:schema:update --force` (v2 indexes, column types).
6. Check: `audit:schema:migrate` (no option) and `audit:schema:update --dump-sql` report nothing left.
7. `audit:roots:rebuild` if entities declare roots. Update code reading `$entry->transactionHash` (removed) and raw
   SQL using the legacy columns (`blame_user` → `blame` JSON `username`, `transaction_hash` → `transaction_id`).

The `Reader` reads migrated and non-migrated tables alike.

## Reading audits

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Reader;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\{DateRangeFilter, JsonFilter, NullFilter, SimpleFilter};

$reader = new Reader($provider);
$query = $reader->createQuery(Post::class, [
    'object_id' => 42,            // int|string|array
    'type' => ['insert', 'update'],
    'blame_id' => '7',            // 'user_id' is an alias
    'transaction_id' => null,
    'changed_field' => 'title',   // string|list, needs native JSON + v2 table
    'blame_origin' => null,       // 'http'|'console'|'messenger'|'agent'|'system'
    'page' => 1, 'page_size' => 50, // page_size null = no limit
]);
$query->addFilter(new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('-30 days'), null));
$entries = $query->execute();   // list<DH\Auditor\Model\Entry>, newest first
$total = $query->count();

$page = $reader->paginate($reader->createQuery(Post::class), page: 2, pageSize: 25);
// keys: results (ArrayIterator of Entry), currentPage, numPages, numResults, hasNextPage, nextPage, ...

$byEntity = $reader->getAuditsByTransactionId($ulid);   // [FQCN => list<Entry>]
```

- Filters: `SimpleFilter` (= / IN), `DateRangeFilter`, `RangeFilter`, `NullFilter` (IS NULL only),
  `JsonFilter($column, $path, $value, $operator, $strict)` (`=`, `!=`, `<>`, `LIKE`, `NOT LIKE`, `IN`, `NOT IN`,
  `IS NULL`, `IS NOT NULL`), `ChangedFieldFilter`, `BlameOriginFilter`, `RootFilter`,
  `ImpersonatorFilter(?string $impersonatorId = null)` (native JSON). Filters are ANDed, except the `SimpleFilter`s of
  one column (including the `object_id` / `type` options), merged into one `IN` (ORed).
- `page_size` defaults to 50: `createQuery(X)->execute()` returns the 50 most recent entries only; pass
  `'page_size' => null` or use `iterate()` to read everything (`count()` ignores the limit).
- `DateRangeFilter` bounds are formatted in their own timezone while `created_at` is stored in the auditor timezone:
  build the bounds in the auditor timezone.
- Column constants: `Query::ID`, `TYPE`, `OBJECT_ID`, `DISCRIMINATOR`, `TRANSACTION_ID`, `USER_ID` (= `blame_id`),
  `CREATED_AT`. The default order is `created_at DESC, id DESC`: for oldest first, `resetOrderBy()` then
  `addOrderBy(Query::CREATED_AT, 'ASC')->addOrderBy(Query::ID, 'ASC')`. Raw paging: `limit($limit, $offset)`.
- `count()` throws on database errors (1.x returned 0); `getAuditsByTransactionId()` silently skips the entities
  the role checker denies.
- `Query::JSON` is the filter slot name of `JsonFilter`, **not a column**: `new NullFilter(Query::JSON)` produces
  `json IS NULL` and fails. Test JSON content with `JsonFilter('extra_data', 'key', null, 'IS NULL')`, or check
  `$entry->extraData === null` in PHP.
- Without native JSON (MySQL < 5.7, MariaDB < 10.2.3, PostgreSQL < 9.4, SQLite < 3.38), `JsonFilter` falls back to
  `LIKE` with a warning (`$strict = true` throws instead); `ChangedFieldFilter` and `BlameOriginFilter` throw.
- `createQuery()` throws `AccessDeniedException` when the core `role_checker` denies the `view` role, and
  `InvalidArgumentException` for a non-audited entity. Single table inheritance: `'strict' => true` (default) keeps
  only the queried class.
- `Query::iterate()` streams raw rows (`created_at` is a string) for large exports, by batches of 1,000 (keyset on
  SQLite, MySQL/MariaDB and PostgreSQL when the order ends with `id`, memory stays flat).

### Pages of transactions (actions)

One transaction (one action: the flushes of one database transaction share its id) often writes several entries, so
**a page of entries (`execute()`, `paginate()`) cuts actions and holds a varying number of them**. To show N whole
actions per page, page the transactions instead (the query's filters apply, its order and limit do not; most recent
first):

```php
$query = $reader->createQuery(Post::class, ['page_size' => null]);
$total = $query->countTransactions();
$transactions = $query->transactions(limit: 25, offset: 25);   // list<TransactionSummary>, page 2
$ids = array_values(array_filter(array_map(static fn ($t) => $t->transactionId, $transactions)));
$entries = $query->transactionEntries($ids);                    // same filters, most recent first
```

- `TransactionSummary` (`DH\Auditor\Provider\Doctrine\Persistence\Reader\TransactionSummary`): `transactionId`,
  `createdAt` (its most recent entry), `entries` (count). An entry written without transaction id is a transaction
  of its own: `transactionId` is null and `entryId` + `table` identify it (`transactionEntries()` does not return it:
  read it with a `SimpleFilter(Query::ID, …)`).
- Several audit tables: `Query::transactionsOf($queries, $limit, $offset)` and `Query::countTransactionsOf($queries)`
  (one query per table; a transaction that wrote in several tables counts once, twice across two connections).
- Histories: `RootQuery::fetchTransactions($limit, after: $cursor)` returns a `RootPage` of exactly `$limit` whole
  actions (except the last page); `RootQuery::countTransactions()` counts them.
- Deep pages: `$query->transactionsAfter($lastSummaryOfThePage, 25)` returns the next page from a cursor (the last
  `TransactionSummary` shown) at the cost of the page, not of the offset.
- Without a selective filter, offset pages far from the top and `countTransactions()` cost a pass over the table.
- Activity graph: `$query->countTransactionsByDay()` returns `['Y-m-d' => count]` (days of `created_at` as stored,
  ascending, days without any left out; a transaction spanning midnight counts on each of its days).

### `Entry` (`DH\Auditor\Model\Entry`)

Virtual properties: `id`, `schemaVersion`, `type` (plain string), `objectId`, `discriminator`, `transactionId`,
`userId`, `blame` (array), `username`, `userFqdn`, `userFirewall`, `ip`, `impersonator`, `via`, `extraData`
(**already decoded `?array`: never `json_decode()` it**), `createdAt` (`DateTimeImmutable` in the auditor timezone),
`entity` and `rootPath` (set by root queries).
Methods: `getDiffs()` (the `changes` of a v2 diff, the whole diff for associations, raw diff for v1),
`getDiffSource()`, `getDiffTarget()`, `isDeepDiff($field)`, `isSnapshot()`.

### Histories

`$reader->createRootQuery(Property::class, 42)->fetch(20)` returns a `RootPage` (cursor pagination: `after:`,
`since:`) merging the root's entries and those of entities declaring it with `#[AuditRoot]` / `roots`. By default a
page goes past its size to finish the transaction of its last entry (`groupKey: false` cuts it exactly); an invalid
cursor throws `InvalidArgumentException` (check with `RootQuery::isCursor()`); `iterate()` and `count()` also exist.
`Reader` also implements the core `AuditReaderInterface`: `$reader->find(new EntryCriteria(entities: [Post::class],
objectId: '42'), 20, $after)` returns an `EntryPage` (`entries`, `nextCursor`) across audit tables (`blameIds`,
`types`, `transactionId`, `since`/`until`, `rootClass`/`rootId`, and with auditor 5.2 `origins`, `anonymous`,
`impersonated`/`impersonatorId`, `fieldValues` (`new FieldValue('status', 'cancelled')`) and `extraData` criteria);
`getReadableEntities()` lists the entities the current user can read; `count($criteria)` (an `EntryCount`: entries,
actions, per entity) and `countActionsByDay($criteria)` count with the same criteria.

Blame contexts (`via`, `DH\Auditor\Blame\BlameContext`): wrap the work in `$auditorConfiguration->getBlameContextStack()->run(new BlameContext('import',
'Batch #42'), fn () => $em->flush())`; the context is captured at flush time, and a context carrying a user blames
that user. A custom DBAL type whose value needs converting implements
`DH\Auditor\Provider\Doctrine\Transaction\NeedsConversionToAuditableType` (moved from the core).
`$reader->getLastChanges(Post::class, 42, ['title'])` gives the last `Change` per field;
`$reader->getFieldHistory(Post::class, 42, 'title')` returns a `Query`.

## Several databases

Register one `AuditingService` per application entity manager and one `StorageService` per audit database. With more
than one `StorageService`, `storage_mapper` is **required** (otherwise `ProviderException`):

```php
$provider = new DoctrineProvider(new Configuration([
    'storage_mapper' => fn (string $entity, array $services): StorageService =>
        $entity === User::class ? $services['audit_sensitive'] : $services['audit_general'],
]));
$provider->registerStorageService(new StorageService('audit_sensitive', $sensitiveEm));
$provider->registerStorageService(new StorageService('audit_general', $generalEm));
```

Audit writes to another connection are not atomic with the application transaction: on rollback the provider deletes
them best effort and logs failures to `$provider->setLogger($psrLogger)`.

## What is NOT audited

- DQL `UPDATE`/`DELETE` (`$em->createQuery()`), query builder bulk updates and raw DBAL/SQL: they bypass the
  UnitOfWork. Only changes flushed through `persist()` / `remove()` / `flush()` are audited. `direct_queries: 'warn'`
  logs a warning for each of them, `'audit'` audits the rows they change or insert (not join tables, DB cascades, MERGE,
  nor SQL run outside the connection); a `DirectQueryEvent` (outcome `Reported`, `Audited`,
  `NotAudited`) is dispatched on the auditor's event dispatcher after each of them.
- Entities with a composite primary key (they can still be association targets).
- Anything flushed on a connection without `AuditorMiddleware`.
- To-many association changes are `associate`/`dissociate` entries, not field diffs; an association listed in
  `ignored_columns` (global, per entity, `#[Ignore]`, resolver) writes none, but `audited_columns` does not
  filter them.

## Common mistakes

- Forgetting `AuditorMiddleware` on the connection: tables exist, flushes succeed, no audit row is written.
- Putting SQL column names in `ignored_columns` / `audited_columns` / `#[Ignore(field:)]`: they take **property** names.
- Paginating entries to show N actions per page: use `transactions()` / `fetchTransactions()`.
- Calling `json_decode()` on `$entry->extraData`, or reading `$entry->transactionHash` (removed in auditor 5.0, required by 2.x).
- `new NullFilter(Query::JSON)`: there is no `json` column.
- Reading `$payload['id']` in a `LifecycleEvent` listener with `batch_size > 0`: buffered entries have no id yet.
  With `'auto'`, register the listener with a priority below `AuditEventSubscriber::PRIORITY` (or add it after the
  auditor's subscriber at the same priority) so that the provider sees it and writes one by one.
- Running `doctrine:schema:update --force` on 1.x audit tables before `audit:schema:migrate`: data loss.
- Expecting the `extra_data_provider` to be called per entry: it is called once per flush; use a `LifecycleEvent`
  listener (`$event->entity`) for per-entity data.
- Registering several `StorageService`s without `storage_mapper`.
- Adding `#[Auditable]` to an XML-mapped entity, or changing attributes without clearing the metadata cache.

## Documentation

Published docs (https://damienharper.github.io/auditor-docs/auditor-doctrine-provider):

- Quick start: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/getting-started/quick-start
- Configuration: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/configuration
- Attributes: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/attributes
- Schema and commands: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/schema
- Services and workers: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/services
- Multi-database: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/multi-database
- Querying: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/querying
- Filters: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/querying/filters
- Entry: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/querying/entry
- Histories: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/querying/history
- Extra data: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/extra-data
- Upgrade guides (`docs/upgrade/` in the repository): https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/upgrade
- Upgrade 1.x to 2.0: https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/upgrade/v2
