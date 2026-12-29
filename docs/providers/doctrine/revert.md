---
description: "Revert a whole action with the Doctrine provider: the Reverter service and the audit:revert command, entities deleted in cascade, soft deletion, many-to-many links, and the limits."
---

# Reverting an action

> **Put back everything that one transaction changed**

`Reverter` reverts a transaction from its audit entries: the entities it created are deleted, the ones it deleted are
created again with their identifier, the fields and the many-to-many links it changed are put back, all of it or
nothing. The plan, the conflicts and the obstacles are described in
[Reverting an action](https://damienharper.github.io/auditor-docs/auditor/concepts/revert); this page covers what is
specific to Doctrine.

## ⚡ Usage

From a terminal, with the [`audit:revert`](../../commands.md#-auditrevert) command:

```bash
php bin/console audit:revert 01JGM3Q4T8Z7V5N2K6X9B1C0DE --dry-run
```

From the code:

```php
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Provider\Doctrine\Persistence\Revert\Reverter;
use DH\Auditor\Revert\ConflictStrategy;

$reverter = new Reverter($provider);        // the DoctrineProvider

try {
    $reverter->revert($transactionId, ConflictStrategy::Refuse);    // and the fingerprint() of the plan, if it was shown
} catch (RevertException $exception) {
    foreach ($exception->plan->obstacles as $obstacle) {
        $logger->warning($obstacle->message);
    }
}

$entityManager->clear();                    // what was loaded before is out of date
```

`findAgentRun($run)` returns the transactions written by a run of an AI agent, to give to `plan()` or `revert()`.
`getEntries($transactionIds)` returns all their entries: compare them with what the current user can read before
offering them the revert, which ignores the roles and the read scope.

## ⚙️ How it works

- The reverter works on **an entity manager of its own**, with the connection, the configuration and the event manager
  of yours: your listeners run, and what your entity manager holds is neither flushed nor refreshed. Clear it
  afterwards.
- The rows are all locked (`SELECT … FOR UPDATE`) before anything is read and compared with the audit entries.
- The values are written in the properties, as Doctrine does when it reads a row: the setters and the constructor are not
  called.
- `plan()` flushes nothing, but it schedules the changes to see their effects: the `prePersist` and `preRemove`
  listeners run. Keep side effects (an e-mail, a file) in the `post*` events.
- A listener that throws an exception prevents the whole revert: its message is the reason of a `Rejected` obstacle. When it
  is thrown by the flush, or by the database, nothing tells which entity was refused: the obstacle names none.
  Exceptions of Doctrine and errors of PHP are thrown as they are.
- A generated identifier is written as it was. The sequence or the auto-increment does not move.

## 🗑️ Deleted entities

With [`full_snapshot_on_remove`](configuration.md), the `remove` entry holds every audited value of the entity: this is
what the reverter reads. Without it, the values are rebuilt from the entries of the entity since its creation, or since
its [snapshot](../../commands.md#-auditsnapshot); an entity older than its audit entries cannot be created again.

An entity deleted **by Doctrine** in cascade (`cascade: ['remove']`, `orphanRemoval`) has its own entry in the
transaction: it comes back with the others, linked to them.

With the `SoftDeleteable` extension of Gedmo, a soft deleted entity is restored, and reverting the creation of an entity
soft deletes it.

## 🚧 Limits

They add to the [limits that do not depend on the provider](https://damienharper.github.io/auditor-docs/auditor/concepts/revert#-limits).

- Rows deleted **by the database** (`ON DELETE CASCADE`) or by a DQL or SQL query are not audited: they do not come
  back.
- The many-to-many links that an entity loses when it is deleted are not audited: they are not put back (the plan tells
  it).
- [Masked](attributes.md), binary and ignored fields are not put back: in an entity created again, they are empty or have
  the default value of the class; a mandatory one without default prevents the entity from being created again, unless a
  `prePersist` listener fills it.
- A nullable field that no audit entry mentions was empty when the entity was created: it comes back `null`, not with the
  default value of its class. The plan tells it (`UnknownState`), as the field may also have been added to the class since.
- The `prePersist` listeners run on an entity created again, and may fill what the plan does not hold, but they do not
  replace the values of the plan. On the update of an existing entity, the `preUpdate` listeners have the last word.
- An entity whose audit is disabled is an obstacle (`Unsupported`): the revert would leave no trace. So is one that is
  not audited any more, when its entries are read with the ones of another entity of the same table (single table
  inheritance). When its audit table is not read any more, nothing tells
  that it was part of the action.
- A JSON field with a [`#[DiffLabel]`](attributes.md) resolver is not put back (`UnreadableValue`): its entries mix the
  document and its label.
- A field whose type never writes a value twice in the same way (an encryption with a nonce) is not put back: nothing
  tells whether it changed since. The type must be deterministic to be compared.
- The `ignored_columns_resolver` is not asked about a deleted entity: a field that it ignores today comes back with the
  value of the audit entries, when they hold one.
- The fields that the `Timestampable`, `Blameable` and `IpTraceable` extensions of Gedmo write at each update are left to
  them. Those written on the change of another field (`on: 'change'`) are put back like the others.
- A JSON document that provider 2.3 or before recorded as replaced by `null` is rebuilt from the previous entries of the
  entity; without its creation or its snapshot, it is not put back.
- An entity that several flushes of one transaction changed, then deleted, has no identifier in the entries that provider
  2.3 or before wrote for these changes: the revert does not know them.
- An entity cannot be deleted while another one, which the action did not create, refers to it or is linked to it, nor
  when that takes another one along (`cascade: ['remove']`, `orphanRemoval`).
- A soft deleted entity keeps its row: when the action created it with an entity that is really deleted, its reference to
  that one is emptied first (an `update` in the plan). When the reference cannot be empty, or is not audited, the action is not reverted
  (`Referenced`). Such a plan is checked, then written by two flushes: the `prePersist` and `preRemove` listeners run for
  the check and for the writing, `onFlush` once for each flush, `postFlush` at the end.
- When entities that refer to each other are deleted, a reference is emptied first (an `update` in the plan too), by a
  query that neither the listeners nor the audit are told about: the entry of the deletion follows.
- Doctrine inserts before it deletes: an action that replaced an entity by another one with the same unique value (in
  two flushes) is refused by the database, as is one that exchanged unique values.
- Call `revert()` outside of a transaction that already read something, on MySQL and MariaDB: with their default
  isolation level (`REPEATABLE READ`), it would not see what was committed since that first read.
- The transactions reverted together must belong to one entity manager.
- Entries in the format of auditor 4 (schema v1) are refused, even in a migrated table, unless their diffs were
  converted (`audit:schema:migrate --convert-diffs`).
- On SQL Server, an entity with an `IDENTITY` column cannot be created again with its identifier.
