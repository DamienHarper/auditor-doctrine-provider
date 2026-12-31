---
description: "Reference of the console commands of the Doctrine provider: audit schema update and migration, cleaning and retention, snapshots, export, root indexing and integrity verification."
---

# Console Commands

> **Manage audit data via the command line**

> [!NOTE]
> These commands are Symfony Console commands of this package. auditor-bundle registers them in a Symfony
> application; for programmatic usage and standalone registration, see [Schema Management](providers/doctrine/schema.md).
> In a Laravel application, auditor-laravel ships the Artisan equivalents.

When using auditor-bundle or the standalone `auditor-doctrine-provider`, these console commands are available:

## 📋 Available Commands

| Command                  | Description                                          |
|--------------------------|------------------------------------------------------|
| `audit:doctor`           | Explain why changes are not audited                  |
| `audit:schema:update`    | Create or update audit tables to the current schema  |
| `audit:schema:migrate`   | Migrate legacy v1 audit tables to schema v2          |
| `audit:clean`            | Remove old audit entries                             |
| `audit:snapshot`         | Record the current state of existing entities        |
| `audit:revert`           | Revert whole actions (transactions, or an agent run) |
| `audit:export`           | Export audit entries as NDJSON, JSON or CSV          |
| `audit:roots:rebuild`    | Index existing entries under their audit roots       |
| `audit:verify`           | Verify the chained audit tables (integrity)          |
| `audit:checkpoint`       | Seal the chained audit tables with a signed checkpoint |
| `audit:integrity:adopt`  | Chain the entries written before integrity was enabled |
| `audit:integrity:keygen` | Generate the key pair of the checkpoints             |

## 🩺 `audit:doctor`

Looks for what prevents changes from being audited, and says what to do about it. It writes nothing to the database.

### Usage

```bash
php bin/console audit:doctor [entity]
```

### Arguments and options

<!-- reference:command audit:doctor -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `entity` |  |  | Entity to explain field by field (FQCN, or short name when unique) |
<!-- /reference -->

### Examples

```bash
# Check the whole setup, in the environment that has the problem
php bin/console audit:doctor --env=prod

# Explain one entity, field by field (its class name, or its short name when it is unique)
php bin/console audit:doctor Post
```

### What it checks

| Check | Problems reported |
|---|---|
| Auditor | Auditing disabled (`enabled: false`), or for the provider; no listener storing the entries |
| Services | No auditing or storage service, several storage services without a `storage_mapper` |
| Entity managers | DBAL connection without the `AuditorMiddleware`, Doctrine listeners missing or declared twice |
| Audited entities | None declared, classes that do not exist or are not mapped, subclasses of an audited entity left out; the mapped entities that are not audited are listed |
| Auditing attributes | Attributes changed since the metadata cache was filled; `#[Auditable]` on a class that is not mapped with `#[ORM\Entity]`, or on a mapped superclass whose entities do not have it; attributes of a previous version, which PHP ignores (see [`audit:schema:migrate`](#before-it-migrates)) |
| Audited fields | Entities whose fields are all ignored, unknown properties in `audited_columns` |
| Audit tables | Missing, still on the v1 schema, or not up to date |

An **error** means that changes are not audited or cannot be written, a **warning** that some are likely left out by
mistake, a **note** recalls a choice of the configuration. The exit code is `1` when there is an error, or when the
given entity is not audited: `audit:doctor 'App\Entity\Invoice'` can guard a deployment. Warnings do not change it.

> [!NOTE]
> What the command cannot tell:
>
> - **The code that makes the changes** is not read: DQL `UPDATE` / `DELETE` and raw SQL are only audited with
>   the [`direct_queries`](providers/doctrine/direct-queries.md) option (see the
>   [limitations](providers/doctrine/index.md#-limitations) of the DoctrineProvider). The command ends with what is never
>   seen, according to that option.
> - **Whether an entry can really be written**: it reads the schema of the audit tables, it does not try the rights of the
>   database user on them.
> - **Another process** may run with another configuration: another environment, or a worker started before the last
>   deployment.
> - **The entities of the other entity managers**: only those of the auditing services are known.
>
> With an entity, the findings about another one are left out. A finding about several entities, such as the list of the
> missing audit tables, is still shown, and still counts for the exit code.

In code, `DoctrineProvider::getNotAuditedReason($entity, $field)` gives the reason behind `isAudited()` and
`isAuditedField()`: a `NotAuditedReason`, `null` when the entity (or the field) is audited.

## 🛠️ `audit:schema:update`

Creates new audit tables and updates existing ones to match the current schema. It warns about the entities that still have
the attributes of a previous version (see [`audit:schema:migrate`](#before-it-migrates)).

### Usage

```bash
php bin/console audit:schema:update [options]
```

### Arguments and options

<!-- reference:command audit:schema:update -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `--dump-sql` |  |  | Show the SQL statements without executing them |
| `--force` | `-f` |  | Execute the SQL statements |
<!-- /reference -->

### Examples

```bash
# Preview the SQL that would be executed
php bin/console audit:schema:update --dump-sql

# Output:
# The following SQL statements will be executed:
#
#     CREATE TABLE users_audit (...);
#     CREATE INDEX idx_type_xxx ON users_audit (type);
#     ...

# Execute the changes
php bin/console audit:schema:update --force

# Both: show SQL and execute
php bin/console audit:schema:update --dump-sql --force
```

### When to Run

Run this command:

- After adding `#[Auditable]` to a new entity
- After updating auditor to a new version
- During deployment to ensure schema is up-to-date

> [!TIP]
> The command is safe to run multiple times. Existing tables are updated (not recreated), existing data is preserved, and only necessary changes are applied.

### Exit Codes

| Code | Meaning                                          |
|------|--------------------------------------------------|
| 0    | Success (including "nothing to update")          |
| 1    | Error or missing required options                |

## 🔄 `audit:schema:migrate`

Migrates legacy v1 audit tables to schema v2 (ULID `transaction_id`, unified `blame` JSON column).
Safe to run multiple times; skips already-migrated tables.

> [!CAUTION]
> `audit:schema:update` refuses to run while any audit table still has the legacy v1 schema.
> Always run `audit:schema:migrate --force` first when upgrading from auditor-bundle 7.x or earlier.

### Before It Migrates

The command only migrates the tables of the audited entities. It tells you what it would leave out:

- **Attributes of a previous version**: it fails, and changes nothing, while they change what is audited: an entity marked
  with `DH\Auditor\Provider\Doctrine\Auditing\Annotation\{Auditable,Ignore,Security}` (auditor 3.x) or
  `DH\Auditor\Provider\Doctrine\Auditing\Attribute\{Auditable,Ignore,Security}` (auditor 4.x, provider 1.x). Their classes are
  gone, so PHP ignores them. Replace them with `DH\Auditor\Attribute\*`.
- **Legacy tables without audited entity**: it lists them, and migrates the others. Either the entity is no longer audited
  on purpose, or its configuration got lost (`#[Auditable]`, `entities`, `table_prefix`, `table_suffix`).

### Usage

```bash
php bin/console audit:schema:migrate [options]
```

### Arguments and options

<!-- reference:command audit:schema:migrate -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `--dump-sql` |  |  | Print the SQL statements without executing them |
| `--force` | `-f` |  | Execute the migration against the database |
| `--convert-diffs` |  |  | Convert legacy diffs JSON to the new {source, changes} envelope (sets schema_version=2 on migrated rows) |
| `--convert-transaction-hash` |  |  | Convert legacy transaction_hash (SHA1) values to transaction_id (ULID), preserving transactional grouping across all audit tables |
| `--convert-all` |  |  | Shorthand for --convert-diffs --convert-transaction-hash (recommended) |
| `--drop-transaction-hash` |  |  | Drop transaction_hash WITHOUT converting it: the legacy rows lose their transaction grouping for good |
| `--limit=LIMIT` |  |  | Limit conversions to N unique transaction hashes (--convert-transaction-hash) or N total rows (--convert-diffs). Prints an estimate of the remaining time. When set, legacy columns are NOT dropped so the run can be resumed |
<!-- /reference -->

> [!WARNING]
> `--drop-transaction-hash` drops `transaction_hash` **without** converting it: the legacy rows lose their
> transaction grouping for good.

### Examples

```bash
# Preview the DDL that would be executed
php bin/console audit:schema:migrate --dump-sql

# Full migration in one pass (recommended)
php bin/console audit:schema:migrate --force --convert-all

# Estimate the duration on a copy of the production data
php bin/console audit:schema:migrate --force --convert-all --limit=10000
```

---

## 🧹 `audit:clean`

Removes audit entries older than a specified retention period.

### Usage

```bash
php bin/console audit:clean [options] [keep]
```

### Arguments and options

<!-- reference:command audit:clean -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `keep` |  | `P12M` | Audits retention period (must be expressed as an ISO 8601 date interval, e.g. P12M to keep the last 12 months or P7D to keep the last 7 days). Entities with a "max_age" retention policy use their own period instead |
| `--no-confirm` |  |  | Skip the confirmation question |
| `--dry-run` |  |  | Do not execute the statements (with --dump-sql, show them) |
| `--dump-sql` |  |  | Show the SQL statements |
| `--exclude=EXCLUDE` | `-x` |  | Entities (FQCN) left out of the cleaning (repeatable) |
| `--include=INCLUDE` | `-i` |  | Entities (FQCN) to clean, all by default (repeatable) |
| `--date=DATE` | `-d` |  | Specify a custom date to clean audits until (must be expressed as an ISO 8601 date, e.g. 2023-04-24). Entities with a "max_age" retention policy use their own cutoff instead |
<!-- /reference -->

### Retention Period Format

The `keep` argument uses ISO 8601 duration format:

| Format  | Meaning              |
|---------|----------------------|
| `P12M`  | 12 months            |
| `P1Y`   | 1 year               |
| `P6M`   | 6 months             |
| `P30D`  | 30 days              |
| `P7D`   | 7 days               |
| `P1D`   | 1 day                |
| `PT12H` | 12 hours             |

### Per-Entity Retention Policies

An entity can define its own retention policy, either with `#[Auditable]` or in the bundle configuration
(see the `auditor-bundle` documentation):

```php
use DH\Auditor\Attribute\Auditable;

#[Auditable(maxAge: 'P7Y')]               // keep 7 years of history
class Payment {}

#[Auditable(maxEntries: 10_000)]          // keep the 10,000 most recent entries
class Session {}

#[Auditable(maxAge: 'P1Y', maxEntries: 500)]
class User {}
```

- `maxAge` is an ISO 8601 duration greater than zero; `maxEntries` is a positive integer. Invalid values make the
  attribute fail as soon as it is loaded.
- For an entity with a `maxAge`, that value **replaces** the global cutoff (`keep` argument or `--date` option),
  whether it is shorter or longer.
- Entities without a `maxAge` keep using the global cutoff, exactly as before.
- `maxEntries` applies on top of the age rule: an entry is deleted when it is older than the cutoff **or** not among
  the `maxEntries` most recent entries of the entity (most recent first, ties broken by insertion order).
- With single-table inheritance, the classes of a hierarchy share one audit table: each rule only deletes the
  entries of its own class (`discriminator` column). Entries without a discriminator are left untouched.
- Every policy is validated before anything is deleted: one invalid policy makes the command fail without
  deleting anything.
- Cutoffs are computed in the auditor timezone (the one audit entries are written in).

The policies in use are listed before the confirmation prompt:

```
Per-entity retention policies (they override the global cutoff for these entities):
 --------------------- --------- -------------
  Entity                Max age   Max entries
 --------------------- --------- -------------
  App\Entity\Payment    P7Y       -
  App\Entity\Session    -         10000
 --------------------- --------- -------------
```

### Examples

#### Basic Cleanup

```bash
# Keep last 12 months (default)
php bin/console audit:clean

# Keep last 6 months
php bin/console audit:clean P6M

# Keep last 30 days
php bin/console audit:clean P30D
```

#### Preview Mode

```bash
# Show the statements without executing them
php bin/console audit:clean P6M --dry-run --dump-sql

# See the SQL statements
php bin/console audit:clean P6M --dump-sql
```

#### Non-Interactive

```bash
# Skip confirmation (useful for cron jobs)
php bin/console audit:clean P12M --no-confirm
```

#### Custom Date

```bash
# Delete audits before a specific date
php bin/console audit:clean --date=2024-01-01

# Combine with no-confirm for scripts
php bin/console audit:clean --date=2023-12-31 --no-confirm
```

#### Entity Filtering

```bash
# Exclude specific entities from cleanup
php bin/console audit:clean -x App\\Entity\\User -x App\\Entity\\Payment

# Include only specific entities
php bin/console audit:clean -i App\\Entity\\Log -i App\\Entity\\Session

# Long form
php bin/console audit:clean --exclude=App\\Entity\\User --include=App\\Entity\\Post
```

### Output

```
You are about to clean audits created before 2024-01-15 14:30:45: 12 classes involved.
 Do you want to proceed? (yes/no) [no]:
 > yes

Starting...
Cleaning audit tables... (App\Entity\User)
 12/12 [============================] 100%
Cleaning audit tables... (done)

 [OK] Success.
```

### Scheduling

For automated cleanup, add to your crontab:

```bash
# Clean up audits older than 12 months, daily at 2 AM
0 2 * * * /path/to/php /path/to/bin/console audit:clean P12M --no-confirm >> /var/log/audit-clean.log 2>&1
```

With `auditor-bundle`, pruning can also be scheduled with Symfony Scheduler (opt-in, see the bundle configuration).
Unlike `audit:clean`, a scheduled run only applies explicit retention policies: entities without a policy are left
untouched unless a default max age is configured.

> [!TIP]
> Use Symfony Messenger Scheduler if available for more robust scheduling.

### Exit Codes

| Code | Meaning                                                                                              |
|------|------------------------------------------------------------------------------------------------------|
| 0    | Success or cancelled by user                                                                         |
| 1    | Error, or an entity that could not be cleaned (a chained table being adopted), the others being cleaned; or a chained table cleaned whose `prune` checkpoint could not be published (a listener of `CheckpointCreatedEvent` failed: its entries are deleted, the checkpoint stored) |

## 📸 `audit:snapshot`

Records the current state of existing entities in their audit tables. Run it once auditing is enabled on a
database that already holds data: the history of each entity then starts with its state at that time
instead of its first change.

### Usage

```bash
php bin/console audit:snapshot [options] [--] [<entities>...]
```

### Arguments and options

<!-- reference:command audit:snapshot -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `entities...` |  |  | Audited entities to snapshot (FQCN), or --all |
| `--all` | `-a` |  | Snapshot every audited entity |
| `--batch-size=BATCH_SIZE` | `-b` | `500` | Number of entities read and written per database transaction |
| `--force` | `-f` |  | Also snapshot entities that already have an audit history |
| `--dry-run` |  |  | Count the entities to snapshot without writing anything |
<!-- /reference -->

### What is written

One `insert` entry per entity, whose diffs carry `"snapshot": true` (`Entry::isSnapshot()` returns `true`):
every audited field with `old: null` and its current value as `new`, as for an insertion. Its `created_at`
is the date of the snapshot and its blame comes from the user provider (with auditor-bundle, the name of the
command).

Entities that already have an audit entry are skipped, so the command can be run again safely.
To-many associations are not snapshotted, and enabled Doctrine filters (e.g. soft-delete) apply.

### Examples

```bash
# Preview: how many entities would be snapshotted
php bin/console audit:snapshot --all --dry-run

# Snapshot two entities
php bin/console audit:snapshot 'App\Entity\Post' 'App\Entity\Author'

# Snapshot everything with bigger batches
php bin/console audit:snapshot --all --batch-size=2000
```

### Exit Codes

| Code | Meaning                                         |
|------|-------------------------------------------------|
| 0    | Success (or already running)                    |
| 1    | Error (e.g. entity not audited)                 |
| 2    | Invalid arguments                               |

## 🔁 `audit:revert`

Puts back what an action changed: everything that one or several transactions wrote, together, all of it or nothing.
See [Reverting an action](providers/doctrine/revert.md) for what can and cannot be reverted.

### Usage

```bash
php bin/console audit:revert [options] [--] [<transactions>...]
```

### Arguments and options

<!-- reference:command audit:revert -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `transactions...` |  |  | Ids of the transactions to revert, together |
| `--agent-run=AGENT_RUN` |  |  | Revert everything that a run of an AI agent changed (the "run" of its blame context) |
| `--conflict=CONFLICT` |  | `refuse` | What to do with a value changed since: "refuse" the revert, "skip" the value, or "overwrite" it |
| `--dry-run` |  |  | Show what the revert would do without writing anything |
| `--no-confirm` |  |  | Skip the confirmation question |
<!-- /reference -->

### Examples

```bash
# What would be done, and what prevents it
php bin/console audit:revert 01JGM3Q4T8Z7V5N2K6X9B1C0DE --dry-run

# Revert, after a confirmation
php bin/console audit:revert 01JGM3Q4T8Z7V5N2K6X9B1C0DE

# Everything an AI agent changed in one run, except what was changed since
php bin/console audit:revert --agent-run=0197c1f0-6f0e-7b1c-9a52-3f1f7f0f4a11 --conflict=skip
```

The command reads the entries whatever the roles and the read scope. Without interaction (`-n`, a cron job), it needs
`--no-confirm`.

### Exit Codes

| Code | Meaning                                                                      |
|------|------------------------------------------------------------------------------|
| 0    | Reverted, nothing to revert, dry run without obstacle, or cancelled by user  |
| 1    | An obstacle prevents the revert (nothing is written), or no entry was found  |
| 2    | Invalid arguments, or no confirmation possible                               |

## 📤 `audit:export`

Exports audit entries as NDJSON (default, recommended for large exports), JSON or CSV, streamed to the standard
output or to a file. Each line or row is an `Entry::toArray()`.

```bash
php bin/console audit:export [options] [entity]
```

<!-- reference:command audit:export -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `entity` |  |  | Entity FQCN to export. Omit to export all auditable entities |
| `--id=ID` |  |  | Filter by object ID |
| `--from=FROM` |  |  | Export entries created on or after this date (ISO 8601, e.g. 2025-01-01) |
| `--to=TO` |  |  | Export entries created on or before this date (ISO 8601, e.g. 2025-12-31: the whole day) |
| `--blame-id=BLAME_ID` |  |  | Filter by blame/user ID |
| `--format=FORMAT` |  | `ndjson` | Output format: ndjson, json, csv. NDJSON is recommended for large exports |
| `--anonymize` |  |  | Mask the blame fields (blame_id and the blame context: user, firewall, IP) in the output |
| `--output=OUTPUT` |  |  | Write output to this file path. Defaults to stdout |
<!-- /reference -->

```bash
php bin/console audit:export App\\Entity\\Post --format=csv --from=2026-01-01 --output=posts.csv
```

---

## 🌳 `audit:roots:rebuild`

Indexes the existing audit entries under their audit roots (`#[AuditRoot]`), after declaring a new root or after
migrating audit tables to schema v2. Only missing index rows are written, so the command can be run again.

### Usage

```bash
php bin/console audit:roots:rebuild [--entity=FQCN ...] [--dry-run]
```

### Arguments and options

<!-- reference:command audit:roots:rebuild -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `--entity=ENTITY` |  |  | Entities whose entries are indexed (FQCN), all by default (repeatable) |
| `--dry-run` |  |  | Count the index rows without writing anything |
<!-- /reference -->

See [Histories](https://damienharper.github.io/auditor-docs/auditor/history) and the
[Doctrine provider history page](querying/history.md#rebuilding-the-index).

---

## 🔐 `audit:verify`

Verifies the chained audit tables (see [Integrity](providers/doctrine/integrity.md)): every entry is hashed again
and compared with the chain, the checkpoints are checked (signatures included when verify keys are configured), and
the end of each chain is compared with its head. It changes no entry nor checkpoint: it only stores the result of each
table in `{table_prefix}audit_verification` (see
[Verification records](providers/doctrine/integrity.md#-verification-records)), unless `--no-record` is given.

### Usage

```bash
php bin/console audit:verify [<entities>...] [--from-last-seal] [--anchor=FILE] [--format=text|json] [--no-record]
```

### Arguments and options

<!-- reference:command audit:verify -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `entities...` |  |  | Entities (FQCN) whose audit table is verified, every chained audit table by default |
| `--from-last-seal` |  |  | Verify the entries written after the last seal of each table only (faster; the seal itself is checked) |
| `--anchor=ANCHOR` |  |  | Copy of the checkpoints kept outside the database (an NDJSON file): every checkpoint it holds must be in the database, unchanged |
| `--format=FORMAT` |  | `text` | Output format: "text" or "json" |
| `--no-record` |  |  | Do not store the result of the verification of each table (by default, a verification record is stored, signed when the signing key is configured) |
<!-- /reference -->

### Exit Codes

| Code | Meaning |
|------|---------|
| 0    | Every chain is intact (notices, such as entries written before the table was chained, do not count) |
| 1    | A finding: a modified, deleted, inserted or unchained entry, a broken or unsigned checkpoint…; or an anchored copy that cannot be read (the tables are verified without it), or that does not exist although a table has checkpoints (`anchor_unavailable`); or a table that cannot be verified (`unverifiable`: the others are verified); or a verification record that cannot be stored (the verification is reported as usual) |
| 2    | Invalid `--format` |

```bash
# Every chained table, from the start of each chain
php bin/console audit:verify

# Only what was written since the last seal of each table (fast enough for a cron job)
php bin/console audit:verify --from-last-seal

# Machine-readable report, for monitoring
php bin/console audit:verify --format=json

# Compared with the copy of the checkpoints kept outside the database
php bin/console audit:verify --anchor=/mnt/worm/checkpoints.ndjson
```

---

## ✍️ `audit:checkpoint`

Seals each chained audit table: a checkpoint of the id and hash of its last entry, signed with the
`integrity_signing_key` option and linked to the previous checkpoint of the table. A table whose last checkpoint
already seals its last entry is left as it is. Without signing key, the command fails: an unsigned seal proves
nothing. Each checkpoint dispatches a `CheckpointCreatedEvent`, to publish it outside the database. A table that cannot
be sealed is reported and does not stop the others, and so is a table whose checkpoint is stored but whose
`CheckpointCreatedEvent` listener failed (it is listed with its checkpoint); the command then exits with a failure.
With `integrity_timestamp_authorities`, each checkpoint of the table without a timestamp of an authority is then
timestamped (see [Timestamps](providers/doctrine/integrity.md#-timestamps)); an authority that fails makes the
command exit with a failure, the next run tries again, and so does a checkpoint that does not verify (it is not
timestamped: run `audit:verify`).

### Usage

```bash
php bin/console audit:checkpoint [<entities>...]
```

### Arguments and options

<!-- reference:command audit:checkpoint -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `entities...` |  |  | Entities (FQCN) whose audit table is sealed, every chained audit table by default |
<!-- /reference -->

Run it on a schedule (every five minutes, every hour…): an entry can only be removed without a trace after the last
checkpoint, by someone who can also rewrite the head of its table.

---

## 📥 `audit:integrity:adopt`

Chains the entries written before a table was chained, then links the entries chained since after them (see
[Adopting existing entries](providers/doctrine/integrity.md#-adopting-existing-entries)). Refused on a table that has
a checkpoint, or whose chain is broken. An interrupted run goes on where it stopped; `--abandon` gives up an
adoption that cannot finish. Locked: one run at a time.

### Usage

```bash
php bin/console audit:integrity:adopt [<entities>...] [--batch-size=1000] [--seal] [--dry-run] [--abandon]
```

### Arguments and options

<!-- reference:command audit:integrity:adopt -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
| `entities...` |  |  | Entities (FQCN) whose audit table is adopted, every chained audit table by default |
| `--batch-size=BATCH_SIZE` |  | `1000` | Entries chained (or unchained, with --abandon) per transaction |
| `--seal` |  |  | Seal each adopted table right away (needs the signing key) |
| `--dry-run` |  |  | Count the entries to chain, change nothing |
| `--abandon` |  |  | Abandon the adoption in progress: the old entries it chained are unchained again |
<!-- /reference -->

---

## 🔑 `audit:integrity:keygen`

Generates an Ed25519 key pair (needs `ext-sodium`): the signing key goes in a secret of the application
(`integrity_signing_key`), the verify key to whoever verifies the audit tables (`integrity_verify_keys`; without the
signing key, they run `audit:verify --no-record`). Nothing is stored.

### Usage

```bash
php bin/console audit:integrity:keygen
```

### Arguments and options

<!-- reference:command audit:integrity:keygen -->
| Argument / option | Shortcut | Default | Description |
|---|---|---|---|
<!-- /reference -->

---

## 🔒 Command Locking

These commands use Symfony's Lock component to prevent concurrent execution:

```
The command is already running in another process.
```

> [!NOTE]
> This ensures data integrity when running commands in parallel or from cron jobs.

## ✅ Best Practices

1. **Always preview first** - Use `--dump-sql` and `--dry-run` before executing
2. **Backup before cleanup** - Especially for large deletions
3. **Schedule regular cleanups** - Prevent unlimited growth
4. **Monitor disk space** - Audit tables can grow quickly
5. **Consider retention policies** - Different entities may need different retention
6. **Test in staging** - Verify commands work as expected before production

## 🔧 Troubleshooting

### Changes are not audited

Run [`audit:doctor`](#-auditdoctor), with the name of the entity.

### "The command is already running"

> [!WARNING]
> Wait for the other instance to finish, or check for stuck processes.

### Schema update has no changes

> [!NOTE]
> This means your audit tables are already up-to-date.

### Permission denied

> [!IMPORTANT]
> Ensure the database user has CREATE TABLE and ALTER TABLE permissions.

### Timeout during large cleanup

For very large tables, consider:
- Running during off-peak hours
- Increasing PHP timeout
- Breaking into smaller date ranges
