---
description: "Reference of the audit query filters: SimpleFilter, DateRangeFilter, RangeFilter, NullFilter, JsonFilter, ChangedFieldFilter, BlameOriginFilter and RootFilter."
---

# Filters Reference

> **Fine-grained control over audit queries**

Filters allow you to restrict the results returned by a `Query`. They can be added via `createQuery()` options or directly on the `Query` object.

## 📋 Available Filters

| Filter             | Class             | Description                                    |
|--------------------|-------------------|------------------------------------------------|
| `SimpleFilter`     | `SimpleFilter`    | Equality or `IN` match on a column             |
| `DateRangeFilter`  | `DateRangeFilter` | Filter by a date range on a datetime column    |
| `RangeFilter`      | `RangeFilter`     | Filter by a numeric range                      |
| `NullFilter`       | `NullFilter`      | Filter for NULL / NOT NULL values              |
| `JsonFilter`       | `JsonFilter`      | Filter by a value inside a JSON column, typically `extra_data` |
| `ChangedFieldFilter` | `ChangedFieldFilter` | Entries whose diff touches a given field (or one of several) |
| `FieldValueFilter` | `FieldValueFilter` | Entries that changed a field from or to a value |
| `BlameOriginFilter` | `BlameOriginFilter` | Entries made from some origins: web request, console, worker, system |
| `ImpersonatorFilter` | `ImpersonatorFilter` | Entries made while a user impersonated another one, optionally by a given impersonator |
| `RootFilter`       | `RootFilter`      | Entries indexed under an audit root (see [Histories](history.md)) |

All filter classes live under:

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\{FilterClass};
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;
```

## 🔵 SimpleFilter

Matches a single value or a list of values (generates `= ?` or `IN (?,?)` SQL).

### Usage

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

// Match a single value
$query->addFilter(new SimpleFilter(Query::TYPE, 'update'));

// Match multiple values (IN clause)
$query->addFilter(new SimpleFilter(Query::TYPE, ['insert', 'update']));

// Filter by user ID
$query->addFilter(new SimpleFilter(Query::USER_ID, 'user-42'));

// Filter by entity ID
$query->addFilter(new SimpleFilter(Query::OBJECT_ID, '100'));
```

Several `SimpleFilter`s on the same column are merged into one `IN` clause (either value matches), except those of the
read scope, which are ANDed with them (see [Read scope](history.md#-read-scope)).

### Supported Columns

| Constant                    | Column           |
|-----------------------------|------------------|
| `Query::ID`                 | `id`             |
| `Query::TYPE`               | `type`           |
| `Query::OBJECT_ID`          | `object_id`      |
| `Query::DISCRIMINATOR`      | `discriminator`  |
| `Query::TRANSACTION_ID`     | `transaction_id` |
| `Query::USER_ID`            | `blame_id`       |

> [!NOTE]
> `Query::TRANSACTION_HASH` is kept for backward compatibility and maps to `transaction_id`
> (same as `Query::TRANSACTION_ID`). Use `Query::TRANSACTION_ID` in new code.

## 📅 DateRangeFilter

Filters entries by a date range on `created_at`.

### Usage

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

// Entries created in January 2024
$query->addFilter(new DateRangeFilter(
    Query::CREATED_AT,
    new \DateTimeImmutable('2024-01-01'),
    new \DateTimeImmutable('2024-01-31')
));

// Entries created after a given date (open end)
$query->addFilter(new DateRangeFilter(
    Query::CREATED_AT,
    new \DateTimeImmutable('2024-06-01'),
    null
));

// Entries created before a given date (open start)
$query->addFilter(new DateRangeFilter(
    Query::CREATED_AT,
    null,
    new \DateTimeImmutable('2024-06-01')
));
```

Both bounds are inclusive and compared as they are, without conversion: give them in the timezone of the auditor.
The bounds are compared to the microsecond: `2024-01-31` alone stops at midnight, so end the range at
`23:59:59.999999` (`->setTime(23, 59, 59, 999_999)`) to include a whole day. SQLite keeps the microseconds of
`created_at`; MySQL, MariaDB and PostgreSQL store whole seconds.

## 🔢 RangeFilter

Filters entries by a numeric range (e.g., `id` between two values).

### Usage

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

// Entries with ID between 100 and 200
$query->addFilter(new RangeFilter(Query::ID, 100, 200));

// IDs greater than 500 (open end)
$query->addFilter(new RangeFilter(Query::ID, 500, null));
```

## ❌ NullFilter

Filters entries where a column is `NULL` or `NOT NULL`.

### Usage

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

// Entries where blame_id IS NULL (anonymous changes)
$query->addFilter(new NullFilter(Query::USER_ID));
```

`NullFilter` only tests `IS NULL`. To keep the entries whose column is not null, use a `RangeFilter` or a
`SimpleFilter` with the values you expect, or a `JsonFilter` with `IS NOT NULL` on a JSON column.

> [!WARNING]
> `NullFilter` works on indexed columns such as `blame_id`, `object_id`, `type`, etc. Do not use `Query::JSON` with `NullFilter` — there is no `json` column in the audit table. To find entries where `extra_data IS NULL`, query without a filter and check `$entry->extraData === null`.

## 🔍 JsonFilter

Filters entries by a scalar value inside a JSON column, typically `extra_data`:
`new JsonFilter($column, $path, $value = null, $operator = '=', $strict = false)`.

### Usage

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\JsonFilter;

// Entries whose extra data has "department": "IT"
$query->addFilter(new JsonFilter('extra_data', 'department', 'IT'));

// Nested key: {"user": {"role": "admin"}}
$query->addFilter(new JsonFilter('extra_data', 'user.role', 'admin'));

// One of several values
$query->addFilter(new JsonFilter('extra_data', 'status', ['active', 'pending'], 'IN'));

// Entries whose extra data has a non-null 'route'
$query->addFilter(new JsonFilter('extra_data', 'route', operator: 'IS NOT NULL'));
```

### Parameters

| Parameter  | Description                                                                                       |
|------------|---------------------------------------------------------------------------------------------------|
| `column`   | JSON column of the audit table, optionally qualified by the alias of its table (`at.extra_data`) |
| `path`     | Key of the value, nested keys separated by dots (`user.role`), without double quotes, backslashes nor brackets |
| `value`    | Scalar (or `Stringable`) to compare with; a non-empty array for `IN` and `NOT IN`; ignored by `IS NULL` and `IS NOT NULL` |
| `operator` | `=` (default), `!=`, `<>`, `LIKE`, `NOT LIKE`, `IN`, `NOT IN`, `IS NULL`, `IS NOT NULL`          |
| `strict`   | `true` to throw when the database has no JSON support, instead of falling back to `LIKE` patterns |

The column and the path are checked when the filter is built (an `InvalidArgumentException` otherwise), and the path
is bound as a parameter. The value at the path is read as text with the JSON functions of the database
(`JSON_EXTRACT()` on MySQL and MariaDB, `#>>` on PostgreSQL, `json_extract()` on SQLite), then compared with the value
as JSON writes it: a number as its JSON text, a boolean as `true` or `false`. So `3` and `'3'` both match the number `3`
and the string `"3"`. A missing key, a JSON `null` and a `NULL` column only match `IS NULL`: they never match `!=`,
`NOT IN` nor `NOT LIKE`. `LIKE` follows the database (case-insensitive on SQLite for ASCII letters). Only
scalar values can be compared: a key holding an object or an array is read as its JSON text. Floats are compared as
text too: one that JSON writes with an exponent (`1.0e+20`) may not match. The keys of the path address the members of
objects: a key made of digits (`tags.0`) reads an element of an array on PostgreSQL only (counted from the end when
negative); the `items[0]` syntax is refused.

> [!WARNING]
> A `null` value (or a `null` item of `IN` and `NOT IN`) and an empty list are deprecated since 2.1 and will throw an
> exception in 3.0. Until then they match as in SQL: nothing, a `null` item of `IN` is ignored, and a `null` item of
> `NOT IN` leaves no match. Use `IS NULL` or `IS NOT NULL` to look for null values.

> [!NOTE]
> Native JSON support is needed: MySQL 5.7, MariaDB 10.2.3, PostgreSQL 9.4 or SQLite 3.38. Otherwise the filter
> triggers a warning (`E_USER_WARNING`) and falls back to `LIKE` patterns on the raw JSON text: they look for the last
> key of the path anywhere in the document (a `null` under the same key elsewhere leaves the row out of `!=`, `NOT IN`
> and `NOT LIKE`), compare typed values (`3` matches the number `3` only, not `"3"`), and `LIKE` only matches string
> values. Pass `strict: true` to throw an `InvalidArgumentException` instead. See
> [Extra Data](../extra-data.md#filtering-by-extra-data) for the platforms and indexing.

> [!TIP]
> To find the entries that changed a field, use [`ChangedFieldFilter`](#-changedfieldfilter) rather than a
> `JsonFilter` on `diffs`.

## ✏️ ChangedFieldFilter

Restricts the results to the entries whose diff touches a given field, whatever the operation:

- inserts and updates that changed the field;
- removes recorded with `full_snapshot_on_remove` enabled (removes without a snapshot carry no field);
- associations and dissociations recorded on the field, so that filtering on a collection returns the items added to or removed from it.

Both diff formats are read: the schema v2 envelope (including the rows converted by `audit:schema:migrate --convert-diffs`) and the legacy rows (`schema_version = 1`) that were not converted yet.

### Usage

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\ChangedFieldFilter;

// Through the createQuery() option
$query = $reader->createQuery(Post::class, ['changed_field' => 'title']);

// Or directly on the query
$query->addFilter(new ChangedFieldFilter('tags'));

// Fields of embeddables use their dotted name
$query->addFilter(new ChangedFieldFilter('address.street'));

// Entries that changed any of several fields
$query = $reader->createQuery(Post::class, ['changed_field' => ['title', 'body']]);
```

The field name must be a Doctrine field name (letters, digits and underscores, dotted for embeddables), otherwise an `InvalidArgumentException` is thrown. It is always passed to the database as a bound parameter.

> [!NOTE]
> `ChangedFieldFilter` requires native JSON support (MySQL 5.7+, MariaDB 10.2.3+, PostgreSQL 9.4+, SQLite 3.38+) and an audit table with the schema v2 structure: run `audit:schema:migrate` on legacy tables first. It throws an `InvalidArgumentException` otherwise; check `JsonPlatformHelper::isJsonSearchSupported()` beforehand to offer the filter only where it works.

> [!TIP]
> The predicate cannot use an index: the database reads the `diffs` of every row left by the other filters. Combine it with `object_id` or a date range on large audit tables.

## 🔎 FieldValueFilter

Keeps the entries (schema v2) that changed a field from or to a value: the old or new value of the field in the
`changes` of the diff, read as text, is compared with the value as JSON writes it (`42` and `"42"` match the number
and the string, `true` the boolean and `1`, the raw value of a boolean column). The raw value of a `#[DiffLabel]` field and the id of a to-one association are
compared too; a `#[Mask]` field only matches its masked value. It needs native JSON support.

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\FieldValueFilter;
use DH\Auditor\Reader\ValueSide;

$query->addFilter(new FieldValueFilter('status', 'cancelled'));            // changed to "cancelled"
$query->addFilter(new FieldValueFilter('total', 0, ValueSide::Old));       // changed from 0
$query->addFilter(new FieldValueFilter('author', 12));                     // associated with author #12
$query->addFilter(new FieldValueFilter('address.street', 'Main street'));  // a field of an embeddable
```

It is what the `fieldValues` criterion of `Reader::find()` uses. Several filters must all match.

## 🧭 BlameOriginFilter

Keeps the entries made from some origins (`DH\Auditor\History\BlameOrigin`): `http` (a web request with a
firewall), `console`, `messenger`, `agent` (blame context types) or `system` (anything else). Several
origins are combined with `OR`. It reads the `blame` JSON column, so it needs native JSON support and a schema v2
table.

```php
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\BlameOriginFilter;

$query->addFilter(new BlameOriginFilter([BlameOrigin::Console, BlameOrigin::Messenger]));

// Or through the createQuery() option
$query = $reader->createQuery(Post::class, ['blame_origin' => 'http']);
```

## 🎭 ImpersonatorFilter

Keeps the entries made while a user impersonated another one (switch user): those whose `blame` JSON has an
`impersonator` key, written when the user provider returns a user with an impersonator. Given an identifier, it
keeps those of that impersonator only. It reads the `blame` JSON column, so it needs native JSON support and a
schema v2 table.

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\ImpersonatorFilter;

$query->addFilter(new ImpersonatorFilter());     // made by impersonating someone
$query->addFilter(new ImpersonatorFilter('1'));  // made by impersonator #1
```

Entries written before the `impersonator` key existed are not found: auditor-bundle before 8.0 appended the
impersonator to the username instead (`alice[impersonator admin]`).

## 🌳 RootFilter

Keeps the entries indexed under an audit root, optionally through some paths only. It reads the `audit_root` index
table: use it through `Reader::createRootQuery()`, which sets the index table and merges the tables of every entity
(see [Histories](history.md)).

## 🔗 Combining Filters

Multiple filters are combined with `AND`:

```php
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Filter\{DateRangeFilter, SimpleFilter};
use DH\Auditor\Provider\Doctrine\Persistence\Reader\Query;

$query = $reader->createQuery(Post::class);

// All updates by user '42' in the last 30 days
$query->addFilter(new SimpleFilter(Query::TYPE, 'update'));
$query->addFilter(new SimpleFilter(Query::USER_ID, '42'));
$query->addFilter(new DateRangeFilter(
    Query::CREATED_AT,
    new \DateTimeImmutable('-30 days'),
    null
));

$entries = $query->execute();
```

## 📐 Ordering Results

```php
// Default order: created_at DESC, id DESC
// Override:
$query->addOrderBy(Query::CREATED_AT, 'ASC');
$query->addOrderBy(Query::ID, 'ASC');
```

## 📄 Manual Pagination

```php
// 20 results starting at offset 40 (page 3 of 20 per page)
$query->limit(20, 40);
$entries = $query->execute();
```

---

## Related

- 🔍 [Querying Audits](index.md)
- 📦 [Entry Reference](entry.md)
