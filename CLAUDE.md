# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

`auditor-doctrine-provider` (namespace `DH\Auditor\Provider\Doctrine`) is the Doctrine ORM provider of the [`damienharper/auditor`](https://github.com/DamienHarper/auditor) audit-log library: it detects entity changes on flush, writes them to audit tables in the same database transaction, and reads them back. Active development targets **2.x** on `main` (PHP ≥ 8.4, Doctrine ORM ^3.7, DBAL ^4.6, Symfony ^7.4 || ^8.1 components, PHPUnit 13).

## auditor family

| Package | Repository | Default branch | Role |
|---|---|---|---|
| `damienharper/auditor` | `DamienHarper/auditor` | `master` | Core: contracts, models, events |
| `damienharper/auditor-doctrine-provider` | `DamienHarper/auditor-doctrine-provider` | `main` | Doctrine ORM provider: change detection, storage, reader, schema |
| `damienharper/auditor-bundle` | `DamienHarper/auditor-bundle` | `master` | Symfony bundle: configuration, viewer, export |

- Dependency order: core → provider → bundle. Downstream packages require the upstream ones at `@dev`, so their CI runs against the upstream default branch.
- A change spanning several packages lands as one PR per repository, in that order; a downstream PR goes green once the upstream one is merged.
- Each repository has its own `CLAUDE.md`, `Makefile` (`wt-*` worktree targets, Docker matrix) and `composer agent-*` scripts.

## Commands

### Run tests locally
```bash
composer test                                  # all tests, in-memory SQLite, no coverage
composer test:coverage                         # with Xdebug coverage
vendor/bin/phpunit --filter=ReaderTest         # single test class
DATABASE_URL="mysql://…" composer test         # another database (see "Databases" below)
composer docs:reference                        # rewrite the generated blocks of docs/ (options and commands tables)
```

### Code quality
```bash
composer cs-fix      # fix style (php-cs-fixer)
composer cs-check    # dry-run style check
composer phpstan     # static analysis (level max)
composer rector      # automated refactorings (rector-check: dry run)
composer qa          # rector + cs-fix + phpstan
```

### Agent commands (token-efficient, silent output)
When running as an AI agent, use these variants instead — they suppress progress bars and
verbose output while still surfacing errors:
```bash
composer agent-cs-fix      # php-cs-fixer --quiet
composer agent-phpstan     # phpstan --no-progress
composer agent-rector      # rector --no-progress-bar
composer agent-test        # phpunit --no-progress
composer agent-qa          # agent-rector + agent-cs-fix + agent-phpstan
```

### Docker matrix (Makefile)
```bash
make tests php=8.5 db=pgsql             # PHPUnit in Docker; db: sqlite (default), mysql, pgsql, mariadb
make tests args='--filter=ReaderTest'
make qa                                 # rector + cs-fix + phpstan in Docker
make migration-e2e db=mysql             # end-to-end test of the 1.x → 2.x migration (see below)
make help                               # all targets and options
```
CI runs PHP 8.4/8.5/8.6 (Symfony 8.2 and 7.4, plus 8.1 on PHP 8.4/SQLite) on SQLite, MySQL, MariaDB and PostgreSQL. With MariaDB, `serverVersion`
must name it (`11.8.2-MariaDB`): with a bare `11`, DBAL takes the server for MySQL.

### Migration end-to-end test (`tests/MigrationE2E`)
Provider 1.x, installed as its own Composer project in `tools/migration-e2e/v1` (default `1.x-dev`), writes audit
entries (`generate.php`, shared fixtures and `Scenario` in `tests/MigrationE2E/Fixtures`); `MigrationEndToEndTest`
then runs `audit:schema:migrate` on the same databases and compares every row with what 1.x wrote. It is excluded
from the default suite (group `migration-e2e`):
```bash
composer install --working-dir=tools/migration-e2e/v1
E2E_DATABASE_URL=… vendor/bin/phpunit --group migration-e2e   # SQLite files without it; the secondary storage is always an SQLite file
```
The generator drops every table of the `E2E_DATABASE_URL` database (never `DATABASE_URL`). `E2E_VOLUME` sets the size of
the volume table, to time the migration.
CI: `.github/workflows/migration-e2e.yml`, on changes to the migration, schema or reader code, nightly and on demand
(input `v1_version` to start from a given 1.x release), from provider 1.x and from auditor 3.x (provider built in, no
`extra_data` column: the version an application on Symfony 7.4 upgrades from). The console lock needs semaphores: in a sandbox where they
are denied, the commands print "already running in another process" and fail.

### Git worktrees (Makefile)
Parallel work happens in worktrees under `.claude/worktrees/<name>/` (git-ignored), each with its
own `vendor/` and `tools/`. The `wt-*` targets run the `composer agent-*` scripts with the host
PHP; `wt=<name>` can be omitted when `make` runs from inside the worktree.
```bash
make wt-create branch=feature/my-feature   # new branch from the freshly fetched origin/HEAD, then install
make wt-qa wt=feature-my-feature           # composer agent-qa
make wt-test wt=feature-my-feature args='--filter=ReaderTest'
make wt-clean wt=feature-my-feature confirm=yes   # refused while the worktree has uncommitted changes
```
Other targets: `wt-init`, `wt-list`, `wt-exec args=<cmd>`, `wt-phpstan`. The Docker targets also
work from a worktree (`make -C .claude/worktrees/<name> tests db=pgsql`).

### Benchmarks and profiling
```bash
composer bench:baseline     # on the base branch: store a "before" run
composer bench:compare      # on the branch: compare with "before" (negative % = faster)
make bench                  # PHPBench in Docker (BENCH_N entities per flush, default 50)
make profile                # Blackfire, needs the BLACKFIRE_* credentials
```
Compare back to back, with the same `BENCH_N` and `XDEBUG_MODE=off`. See `docs/contributing.md`.

### GitHub Actions
In `.github/workflows/`, every action is pinned to a full commit SHA with its version in a comment (`@<sha> # v7.0.1`),
updated by Dependabot after a cooldown of 7 days (security fixes too: GitHub raises no alert for a SHA, update the pin by
hand when one is announced): never a tag nor a branch. The reusable workflow of auditor-docs is pinned the same way and
updated by hand.

## Architecture

### How auditing works

`DoctrineProvider` (`src/Provider/Doctrine/DoctrineProvider.php`) extends the core `AbstractProvider` and registers, on each auditing entity manager, `DoctrineSubscriber` (`preFlush`, `onFlush`, `postFlush`, and Gedmo's `postSoftDelete` when Gedmo is installed) plus two schema listeners. One subscriber (`getDoctrineSubscriber()`) is shared by all the auditing entity managers: its state is keyed by `spl_object_id()` of the entity manager and cleared by `reset()`. After `disableListenerAttachment()`, `registerAuditingService()` attaches nothing and the caller declares the listeners (the bundle does it, as lazy Doctrine listeners, so that flushes made before the provider is built are audited).

1. `onFlush`: `TransactionManager::populate()` → `TransactionHydrator` turns the UnitOfWork changesets into insert / update / remove / associate / dissociate entries on the entity manager's `Transaction` model.
2. On the first flush of a database transaction, the subscriber registers a flusher with `AuditorDriver::addFlusher()`.
3. `AuditorConnection::commit()` runs the flushers before the real COMMIT: `TransactionManager::process()` → `TransactionProcessor` builds the audit rows (`schema_version` 2, blame computed once per flush) and dispatches a `LifecycleEvent` per entry, persisted by `DoctrineProvider::persist()`. Audits are therefore written in the same database transaction.
4. If a flusher throws, the connection rolls back; `rollBack()` clears the flushers. A flush that fails before its transaction begins gets no rollback: the next `preFlush` drops its entries (outside of a transaction, and not for a flush called by a listener of another one, whose entries are kept), as `reset()` does.

The DBAL `AuditorMiddleware` must be configured on the connection, otherwise nothing is written (the test `ConnectionTrait` does it).

Direct queries (`direct_queries` option, per entity too: entity option or `#[Auditable(directQueries:)]`, a table takes the strongest mode of its entities, `Configuration::getDirectQueriesFor()`; `docs/providers/doctrine/direct-queries.md`): `AuditorConnection::prepare()` / `query()` / `exec()` hand the UPDATE, DELETE, TRUNCATE and INSERT statements to the `DirectQueryAuditor` (`Auditing/DirectQuery/`) that `registerAuditingService()` attaches to the `AuditorDriver` (also with `disableListenerAttachment()`; with `'ignore'` for the provider and every entity, a statement that may write is looked at no further), unless a frame of `Doctrine\ORM\Persisters\Entity\` or `ManyToManyPersister` is in the call stack (a flush; the `OneToManyPersister` DELETE of a replaced orphanRemoval collection is not: `DoctrineSubscriber::onFlush()` arms the driver with the flushing entity manager (`armCollectionDeletions()`, cleared at `postFlush` and by a rollback) when the flush deletes such a collection of an audited entity or subclass; a DELETE run by that persister then goes through the auditor whatever the mode, as a `DirectWrite::$collectionDeletion` of that entity manager, and its rows get the remove entries of the flush (skipped when the flush removes the entity itself: `DoctrineSubscriber::removesItself()`), not marked direct, no event, no row limit, never refused: logged); `SqlStatement` is a tokenizer, not a parser (table, alias, WHERE and its parameters, ORDER BY / LIMIT, assigned columns; other shapes marked `unsupported` with the tables they may write to); `AuditorStatement` keeps the bound values. With `'audit'`, `DirectQueryAuditor` reads the rows first (`SELECT alias.* … WHERE <same> [tail|LIMIT max+1] FOR UPDATE`), runs the statement (in its own transaction under autocommit), reads an UPDATE's rows again by id (`FOR UPDATE`: a plain read under REPEATABLE READ gives the old snapshot), reads an INSERT's rows through an added `RETURNING *` (`DirectWrite::$runSql`, the caller gets `InsertedRows`: count, no row) or, on MySQL, by the generated ids (`lastInsertId()` + `rowCount()`, `auto_increment_increment`; `INSERT … SELECT` only with `innodb_autoinc_lock_mode` 0/1), `AuditorConnection` keeping the statement's `lastInsertId()` until the app's next INSERT (not those of the commit's flushers), turns them into detached objects (`RowHydrator`) and hands them to `DoctrineSubscriber::addDirectChanges()`: a `Transaction` marked direct (`"direct": true` in the diffs) joins the confirmed ones of the flusher (`registerFlusher()`), so chain heads, batch buffer and savepoints apply. Refusals: `UnauditableQueryException` (`direct_queries_unsupported`). Once a statement has run, `DirectQueryAuditor::dispatch()` sends a `DirectQueryEvent` (`DirectQueryOutcome`: `Reported`, `Audited` with the number of rows, `NotAudited` with the reason) on the auditor's dispatcher; none for a refused or failed statement (the bundle's profiler reads it). The optional loader closure of `AuditorMiddleware` runs once at the first statement that may write, so that a container builds the provider then (the bundle).

### Generated documentation

`tests/Provider/Doctrine/Docs/` rewrites the blocks of `docs/` between `<!-- reference:… -->` and `<!-- /reference -->`: the options table of `docs/providers/doctrine/configuration.md` (from `Configuration::configureOptions()`, descriptions in `setInfo()`, Markdown with links to the sections of the page; a lazy or nested default is refused) and the arguments and options of each command in `docs/commands.md` (from the command definitions). Run `composer docs:reference` after changing an option or a command: `DocsReferenceTest` fails otherwise.

### Key classes

| Class | Path (under `src/Provider/Doctrine/`) | Purpose |
|---|---|---|
| `DoctrineProvider` | `DoctrineProvider.php` | Registers listeners, persists audit rows, auditable checks |
| `Configuration` | `Configuration.php` | Entities, table prefix/suffix, ignored columns, storage mapper, viewer |
| `DoctrineSubscriber` | `Auditing/Event/DoctrineSubscriber.php` | `preFlush` / `onFlush` / `postFlush` entry point |
| `TransactionHydrator` / `TransactionProcessor` | `Auditing/Transaction/` | Changesets → entries → audit rows |
| `AuditorMiddleware` / `AuditorDriver` / `AuditorConnection` | `Auditing/DBAL/Middleware/` | Write the audits at commit, hand the direct queries to the `DirectQueryAuditor` |
| `DirectQueryAuditor` / `SqlStatement` / `DirectWrite` / `RowHydrator` / `DirectQueryEvent` | `Auditing/DirectQuery/` | `UPDATE` / `DELETE` run outside of a flush on audited tables (`direct_queries`); `benchmarks/DirectQueryBench.php` (`composer bench:direct-queries`) |
| `AttributeLoader` | `Auditing/Attribute/AttributeLoader.php` | Reads `#[Auditable]`, `#[Ignore]`, `#[Security]`, `#[DiffLabel]`, `#[Mask]` (not on identifiers nor collections; applied by `AuditTrait` through the core `Masker`, keyed with `mask_secret`) |
| `ObsoleteAttributeFinder` | `Auditing/Attribute/ObsoleteAttributeFinder.php` | Entities still marked with the attributes of auditor 3.x or provider 1.x, which PHP ignores (classes gone): `audit:schema:migrate` refuses to start, `audit:schema:update` warns |
| `SchemaManager` | `Persistence/Schema/SchemaManager.php` | Creates and updates the audit tables |
| `Reader` / `Query` / `Filter\*` | `Persistence/Reader/` | Read model: queries, filters, pagination (of entries, or of transactions with `transactions()` / `TransactionSummary`); implements the core `AuditReaderInterface` (`getReadableEntities()`, `find(EntryCriteria)`, on `RootQuery` sources; `FieldValueFilter` for `fieldValues`) and `AuditStatisticsInterface` (`count()`, `countActionsByDay()`, through `RootQuery::countByEntity()` / `countTransactionsByDay()`) |
| `RootResolver` / `ObjectIdentifier` / `RootIndexRebuilder` | `Auditing/Root/` | Audit roots (`#[AuditRoot]`, `roots`, `root_resolver`) resolved at onFlush, root ids written like `object_id`; `audit:roots:rebuild` |
| `RootQuery` / `RootPage` | `Persistence/Reader/` | History of a root across audit tables (`Reader::createRootQuery()`), cursor pagination by entries or transactions (`fetchTransactions()`) |
| `RetentionPruner` | `Persistence/Retention/RetentionPruner.php` | Audit retention (a chained table: its start only, `prune` checkpoint, through `IntegrityManager::prunePrefix()`) |
| `ChainHeads` / `KnownHeads` | `Auditing/Integrity/` | Integrity (`integrity` option, `#[Auditable(integrity:)]`): heads of the chained tables in `{prefix}audit_chain` created by upsert until a process finds the head existing (one created by a transaction rolled back would be missing), then locked in one `SELECT … FOR UPDATE` before the first entry of a flush, names in byte order (`audit_table` has a binary collation on MySQL/MariaDB, so that upserts and the locking read lock in one order), linked in `persist()`, saved by one prepared `UPDATE` (+2 statements per transaction; on SQLite, which has no `FOR UPDATE`, the heads are first written unchanged to take the write lock, +3); `created_at` truncated to the second for chained tables (in `persist()`); a single-row entry moves the head after its INSERT. MySQL, MariaDB, PostgreSQL and SQLite only; turning `integrity` off for a chained table is refused by the schema update. PostgreSQL needs READ COMMITTED, MariaDB 11.6+ READ COMMITTED or `innodb_snapshot_isolation=OFF` |
| `IntegrityManager` | `Persistence/Integrity/IntegrityManager.php` | `getChainedTables()`, `verify()`, `seal()`, `recordRedaction()`, `prunePrefix()`; checkpoints in `{prefix}audit_checkpoint`; `audit:verify`, `audit:checkpoint`, `audit:integrity:keygen` |
| `Reverter` / `RevertStore` / `AssignedIdentifiers` | `Persistence/Revert/` | Reverts whole transactions (core `ReverterInterface`): the plan of the core `RevertPlanner` applied to an entity manager of its own (same connection, configuration and event manager), flushed in a `BlameContext::revert()` context; `prepare()` finds the last obstacles on the unit of work (cascades, referrers, missing values); `AssignedIdentifiers` switches the metadata to assigned identifiers while entities are created again, and must always be restored; the values of the plan are written back after the `prePersist` listeners of an entity created again; an entry whose entity is not audited any more is an `Unsupported` obstacle; entries read without roles nor read scope, those of a chained table checked against their hash (`RevertStore::altered()`); `audit:revert` |
| `Doctor` | `Diagnostic/Doctor.php` | Checks of `audit:doctor` (`DoctorCommand`): what prevents changes from being audited, read only; a new way for an entity not to be audited gets a check there and, when `isAudited()` / `isAuditedField()` answer from it, a `NotAuditedReason` (`DoctrineProvider::getNotAuditedReason()`, also read by the profiler panel of the bundle) |
| Commands | `Persistence/Command/` | `audit:doctor`, `audit:schema:update`, `audit:schema:migrate`, `audit:clean`, `audit:revert`, export |

### Audit tables (schema v2)

- `transaction_id` (ULID), `blame` (JSON: `username`, `user_fqdn` from `UserInterface::$fqdn`, `user_firewall`, `ip`, plus `impersonator` `{id, username, fqdn}` and `via` when set), `diffs` and `extra_data` (JSON), `schema_version` (`1` legacy, `2` current). `audit:schema:migrate` upgrades v1 tables (`--convert-diffs` rewrites legacy diffs); `audit:schema:update` refuses v1 tables.
- JSON columns: native JSON on MySQL/MariaDB, JSONB on PostgreSQL (inserts need the `::jsonb` cast), TEXT where the platform has no JSON support. JSON search and `ChangedFieldFilter` need native JSON and a v2 table.
- Charset/collation column options are applied on MySQL/MariaDB only: on PostgreSQL they cause false schema diffs.
- `{table_prefix}audit_root` (one per storage, created when an entity has roots) indexes entries under their roots: `root_class` (root entity name), `root_id`, `root_path`, `audit_table`, `object_id`, `transaction_id`, `created_at`. Written by `DoctrineProvider::persist()` (buffered with `batch_size`), read through `RootFilter` (an `EXISTS` subquery, needs `Query::setRootIndexTable()`).

## Testing conventions

### Test structure
- `tests/Provider/Doctrine/` mirrors `src/Provider/Doctrine/`; fixtures in `tests/Provider/Doctrine/Fixtures/` (entities under `Entity/Standard`, `Entity/Standard/Blog`, `Entity/Inheritance`…).
- Issue reproductions: `tests/Provider/Doctrine/Issues/Issue<N>Test.php`, entities in `tests/Provider/Doctrine/Fixtures/Issue<N>/` (see `Issue37Test`).
- Every test class: `/** @internal */`, `#[Small]`, `final class …Test extends TestCase`, assertions through `$this->assert…()`.
- `createStub()` by default; `createMock()` only in a test that sets an `expects()`.

### Schema traits (`tests/Provider/Doctrine/Traits/Schema/`)
- `SchemaSetupTrait::setUp()` runs `parent::setUp()`, then the private hooks `createAndInitDoctrineProvider()` → `configureEntities()` → `setupEntitySchemas()` → `setupAuditSchemas()` → `setupEntities()`; `tearDown()` drops the entity and audit tables.
- `DefaultSchemaSetupTrait`: provider only, no audited entity. `BlogSchemaSetupTrait`: Author/Post/Comment/Tag audited and seeded with five transactions.
- A test class changes a hook by declaring a **private** method of the same name (`configureEntities()`, `setupEntities()`, `createAndInitDoctrineProvider()`).
- **Never override `setUp()`** in a class that uses a schema trait: the class method replaces the trait's, and `parent::setUp()` then calls `TestCase::setUp()` — no provider, no schema. Audit tables only exist for the entities set in `configureEntities()`.

### Databases
- Without `DATABASE_URL`, tests run on in-memory SQLite; with it (`mysql://`, `pgsql://`, `sqlite://`), the database is dropped and recreated per connection.
- Some tests only run on one platform (e.g. `AuditTableJsonColumnsTest` on PostgreSQL): platform bugs show up through `make tests db=…` or CI, not a local `composer test`.
- `phpunit.xml` fails on deprecations triggered by `src/`.

### Performance guards
- `StatementCountTest` asserts the exact number of statements prepared and executed on the audit tables (and every read) per scenario and `batch_size`, through `Fixtures/StatementLog` (`PDO::ATTR_STATEMENT_CLASS` on the native connection: attach it before anything is prepared, a statement keeps its class; `exec()` is not seen). A change that adds a statement fails it: update the expected values only for a change that saves one, or that is meant.
- `AuditInsertBuffer` (one per `AuditorDriver`, so it outlives a provider in the tests) keeps the single-row statement of each connection and table across transactions, checked against the native connection (at most 100, least recently used dropped first; those of a closed or reconnected connection dropped at the next write); `DoctrineProvider::reset()` forgets them.
- `.github/workflows/bench.yml` compares the benchmarks of a pull request with its base (`benchmarks/report.php`, not blocking); dispatched by hand against the previous tag before a release.

### `LifecycleEvent` payload and `Entry`
Payload keys: `entity`, `table`, `schema_version`, `type` (string operation, no `action` key), `object_id`, `discriminator`, `transaction_id`, `diffs` (JSON string), `extra_data`, `blame_id`, `blame` (JSON string), `created_at`. On an `Entry`, `$entry->type` is a plain string, `$entry->extraData` is already decoded, `$entry->blame` is the decoded array with the `username`, `userFqdn`, `userFirewall`, `ip`, `impersonator` and `via` shortcuts. See the core `CLAUDE.md` for details.

## Tooling details

- **php-cs-fixer**, **phpstan**, and **rector** each have their own isolated Composer project under `tools/`. Never run them directly via `vendor/bin/` — use the `composer` scripts or the `tools/` paths (`php tools/phpstan/vendor/bin/phpstan …`).
- PHPStan runs at level max on `src/` with 100% type coverage; current suppressions are tracked in `phpstan.neon`.
- `rector.php` covers `src/` and `tests/` (PHP 8.4 set, PHPUnit/Doctrine/Symfony code quality sets).
- `composer.lock` and `symfony.lock` are git-ignored; the Docker targets delete `composer.lock` before installing.
